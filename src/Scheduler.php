<?php

declare(strict_types=1);

namespace EasySwoole\Crontab;

use DateTimeImmutable;
use EasySwoole\CronExpression\CronExpression;
use EasySwoole\Crontab\Exception\SocketException;
use EasySwoole\Crontab\Internal\Dispatcher;
use EasySwoole\Crontab\Internal\JobTable;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Process\AbstractProcess;
use Swoole\Coroutine;
use Swoole\Timer;
use Throwable;

class Scheduler extends AbstractProcess
{
    private JobTable $table;
    private Dispatcher $dispatcher;
    private int $lastMinute;
    private ?int $timerId = null;

    protected function run(mixed $arg): void
    {
        $this->table = $arg['jobTable'];
        $this->dispatcher = $arg['dispatcher'];
        // 启动和换代都从下一整分钟开始，不追补已经开始的分钟。
        $now = new DateTimeImmutable();
        $this->lastMinute = intdiv($now->getTimestamp(), 60);
        $this->armTimer($now);
    }

    private function armTimer(DateTimeImmutable $now): void
    {
        // 与本轮调度使用同一个时刻，避免两次读时钟恰好跨过分钟边界。
        $delay = (60 - $now->getTimestamp() % 60) * 1000 - (int) $now->format('v');
        $id = Timer::after($delay, function (): void {
            $now = new DateTimeImmutable();
            $this->armTimer($now);
            $this->dispatchDueJobs($now);
        });
        if ($id === false) {
            throw new \RuntimeException('Failed to create the crontab minute timer.');
        }
        $this->timerId = $id;
    }

    private function dispatchDueJobs(DateTimeImmutable $now): void
    {
        $minute = intdiv($now->getTimestamp(), 60);
        if ($minute <= $this->lastMinute) {
            return;
        }
        $this->lastMinute = $minute;
        foreach ($this->table->activeRules() as $name => $rule) {
            $name = (string) $name;
            try {
                if (!(new CronExpression($rule))->isDue($now)) {
                    continue;
                }
                if (Coroutine::create($this->dispatch(...), $name, $rule) === false) {
                    throw new \RuntimeException("crontab: cannot create dispatch coroutine for {$name}");
                }
            } catch (Throwable $error) {
                $this->report($error);
            }
        }
    }

    private function dispatch(string $name, string $rule): void
    {
        try {
            if (!$this->table->isActive($name, $rule)) {
                return;
            }
            $ack = $this->dispatcher->dispatch($name);
            if (!$ack->isAccepted()) {
                $message = $ack->getMsg() ?? Response::getReasonPhrase($ack->getStatus());
                throw new SocketException("crontab: cannot dispatch {$name}: {$message}", $ack->getStatus());
            }
        } catch (Throwable $error) {
            $this->report($error);
        }
    }

    private function report(Throwable $error): void
    {
        // Timer 和投递协程在 Process::run() 返回后执行，需要显式转交未处理的异常。
        $callback = $this->getConfig()->getArg()['onException'];
        if ($callback === null) {
            $this->dispatchException($error);
            return;
        }
        try {
            $callback($error);
        } catch (Throwable $callbackError) {
            $this->dispatchException($callbackError);
        }
    }

    protected function onShutDown(): void
    {
        if ($this->timerId !== null) {
            Timer::clear($this->timerId);
        }
        parent::onShutDown();
    }
}
