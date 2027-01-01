<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Internal;

use DateTimeImmutable;
use EasySwoole\CronExpression\CronExpression;
use EasySwoole\Crontab\Exception\Exception;
use Swoole\Table;
use Throwable;

/** @internal 在父进程中创建，Scheduler 和 Worker 共享。 */
final class JobTable
{
    private const RULE_BYTES = 512;
    private const ERROR_BYTES = 1024;

    private Table $table;

    public function __construct()
    {
        $this->table = new Table(512);
        if (!$this->table->column('jobRule', Table::TYPE_STRING, self::RULE_BYTES)
            || !$this->table->column('isStop', Table::TYPE_INT, 1)
            || !$this->table->column('runTimes', Table::TYPE_INT, 8)
            || !$this->table->column('lastRunTime', Table::TYPE_INT, 8)
            || !$this->table->column('lastError', Table::TYPE_STRING, self::ERROR_BYTES)
            || !$this->table->column('lastErrorTime', Table::TYPE_INT, 8)
            || !$this->table->create()) {
            throw new Exception('failed to create crontab job table');
        }
    }

    public function register(string $name, string $rule): void
    {
        $this->validateRule($name, $rule);
        if (!$this->table->set($name, [
            'jobRule' => $rule,
            'isStop' => 0,
            'runTimes' => 0,
            'lastRunTime' => 0,
            'lastError' => '',
            'lastErrorTime' => 0,
        ])) {
            throw new Exception("failed to register crontab job {$name} in job table");
        }
    }

    public function setStopped(string $name, bool $stopped): bool
    {
        return $this->table->set($name, ['isStop' => (int) $stopped]);
    }

    public function resetRule(string $name, string $rule): bool
    {
        $this->validateRule($name, $rule);
        return $this->table->set($name, ['jobRule' => $rule]);
    }

    private function validateRule(string $name, string $rule): void
    {
        if (strlen($rule) > self::RULE_BYTES) {
            throw new Exception("crontab rule for {$name} cannot exceed " . self::RULE_BYTES . ' bytes');
        }
        if (count(preg_split('/\s+/', $rule, -1, PREG_SPLIT_NO_EMPTY)) !== 5) {
            throw new Exception("crontab rule for {$name} is invalid");
        }
        try {
            // 同时排除 2 月 31 日等没有执行日期的规则。
            (new CronExpression($rule))->getNextRunDate();
        } catch (Throwable $e) {
            throw new Exception("crontab rule for {$name} is invalid", 0, $e);
        }
    }

    public function get(string $name): ?array
    {
        $row = $this->table->get($name);
        return $row === false ? null : $this->export($name, $row, new DateTimeImmutable());
    }

    public function all(): array
    {
        $now = new DateTimeImmutable();
        $list = [];
        foreach ($this->table as $name => $row) {
            $list[$name] = $this->export((string) $name, $row, $now);
        }
        return $list;
    }

    private function export(string $name, array $row, DateTimeImmutable $now): array
    {
        $stopped = (bool) $row['isStop'];
        return [
            'jobName' => $name,
            'jobRule' => $row['jobRule'],
            'isStop' => $stopped,
            'runTimes' => $row['runTimes'],
            'lastRunTime' => $row['lastRunTime'] ?: null,
            'nextRunTime' => $stopped ? null : (new CronExpression($row['jobRule']))->getNextRunDate($now)->getTimestamp(),
            'lastError' => $row['lastErrorTime'] ? $row['lastError'] : null,
            'lastErrorTime' => $row['lastErrorTime'] ?: null,
        ];
    }

    /** 在发起任何协程 I/O 前结束 Table 遍历。 */
    public function activeRules(): array
    {
        $rules = [];
        foreach ($this->table as $name => $row) {
            if (!$row['isStop']) {
                $rules[$name] = $row['jobRule'];
            }
        }
        return $rules;
    }

    public function isActive(string $name, string $rule): bool
    {
        $row = $this->table->get($name);
        return $row !== false && !$row['isStop'] && $row['jobRule'] === $rule;
    }

    public function recordStart(string $name): void
    {
        $this->table->incr($name, 'runTimes');
        if (!$this->table->set($name, ['lastRunTime' => time()])) {
            error_log("crontab: failed to record start time for {$name}");
        }
    }

    public function recordError(string $name, string $message): void
    {
        if (!$this->table->set($name, ['lastError' => self::errorSummary($message), 'lastErrorTime' => time()])) {
            error_log("crontab: failed to record error for {$name}");
        }
    }

    private static function errorSummary(string $message): string
    {
        $summary = substr($message, 0, self::ERROR_BYTES);
        if (preg_match('//u', $summary) === 1) {
            return $summary;
        }
        // 多读 3 字节，避免把跨过列宽的合法四字节字符误替换成 U+FFFD。
        $prefix = substr($message, 0, self::ERROR_BYTES + 3);
        $summary = json_decode(json_encode($prefix, JSON_INVALID_UTF8_SUBSTITUTE));
        $summary = substr($summary, 0, self::ERROR_BYTES);
        while (preg_match('//u', $summary) !== 1) {
            $summary = substr($summary, 0, -1);
        }
        return $summary;
    }
}
