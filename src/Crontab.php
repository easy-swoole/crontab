<?php

declare(strict_types=1);

namespace EasySwoole\Crontab;

use EasySwoole\Crontab\Exception\Exception;
use EasySwoole\Crontab\Internal\Dispatcher;
use EasySwoole\Crontab\Internal\JobTable;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\Socket\UnixProcessConfig;

class Crontab
{
    private const JOB_NAME_BYTES = 63;
    private const SOCKET_PATH_BYTES = PHP_OS_FAMILY === 'Linux' ? 107 : 103;

    private Config $config;
    private JobTable $table;
    /** @var array<array-key, JobInterface> */
    private array $jobs = [];
    private ?Dispatcher $dispatcher = null;
    private ?ProcessRegistry $registry = null;
    /** @var list<string> */
    private array $processIds = [];

    public function __construct(?Config $config = null)
    {
        $this->config = $config ?? new Config();
        $this->table = new JobTable();
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function register(JobInterface $job): static
    {
        if ($this->registry !== null) {
            throw new Exception('cannot register jobs after attaching crontab to a registry');
        }
        $name = $job->jobName();
        if (strlen($name) > self::JOB_NAME_BYTES) {
            throw new Exception('crontab job name length cannot exceed ' . self::JOB_NAME_BYTES . ' bytes');
        }
        if ($name === '' || str_contains($name, "\0") || preg_match('//u', $name) !== 1) {
            throw new Exception('crontab job name must be non-empty, valid UTF-8 and contain no NUL bytes');
        }
        if ($job instanceof PrivilegeJobInterface && (strcasecmp($name, 'normal') === 0 || str_contains($name, '/'))) {
            throw new Exception('privileged job name cannot be normal or contain /');
        }
        if (isset($this->jobs[$name])) {
            throw new Exception("crontab job {$name} is already registered");
        }
        $this->table->register($name, $job->crontabRule());
        $this->jobs[$name] = $job;
        return $this;
    }

    public function attachRegistry(ProcessRegistry $registry): void
    {
        if ($this->registry !== null) {
            throw new Exception('crontab instance has already been attached to a registry');
        }
        if (!$this->jobs) {
            return;
        }

        $server = $this->config->getServerName();
        $group = "{$server}.Crontab";
        $groups = ['normal' => []];
        foreach ($this->jobs as $name => $job) {
            $worker = $job instanceof PrivilegeJobInterface ? $name : 'normal';
            $groups[$worker][$name] = $job;
        }

        // 只在挂载时检查调用方已登记的 Unix 地址。运行中按本实例的 ID 查询进程。
        $used = [];
        foreach ($registry->getProcessList() as $process) {
            $config = $process->getConfig();
            if ($config instanceof UnixProcessConfig) {
                $used[$this->socketKey($config->getSocketFile())] = true;
            }
        }

        $routes = [];
        $workers = [];
        $dir = rtrim($this->config->getTempDir(), '/');
        foreach ($groups as $worker => $jobs) {
            if (!$jobs) {
                continue;
            }
            $path = "{$dir}/{$server}.CrontabWorker.{$worker}.sock";
            if (strlen($path) > self::SOCKET_PATH_BYTES || str_contains($path, "\0") || str_contains($server, '/')) {
                throw new Exception("invalid crontab socket path (max " . self::SOCKET_PATH_BYTES . " bytes): {$path}");
            }
            $key = $this->socketKey($path);
            if (isset($used[$key])) {
                throw new Exception("crontab socket path already registered: {$path}");
            }
            $used[$key] = true;
            foreach ($jobs as $name => $job) {
                $routes[$name] = $path;
            }
            $suffix = $worker === 'normal' ? '' : ".{$worker}";
            $config = (new UnixProcessConfig($path))
                ->setProcessName("{$server}.CrontabWorker{$suffix}")
                ->setProcessGroup($group)
                ->setArg([
                    'jobs' => $jobs,
                    'jobTable' => $this->table,
                    'onException' => $this->config->getOnException(),
                    'onWorkerStart' => $this->config->getOnWorkerStart(),
                    'crontabWorkerName' => (string) $worker,
                ]);
            $workers[] = new Worker($config);
        }

        $dispatcher = new Dispatcher($routes);
        $scheduler = (new ProcessConfig())
            ->setProcessName("{$server}.CrontabScheduler")
            ->setProcessGroup($group)
            ->setArg([
                'jobTable' => $this->table,
                'dispatcher' => $dispatcher,
                'onException' => $this->config->getOnException(),
            ]);

        $ids = [];
        foreach ([new Scheduler($scheduler), ...$workers] as $process) {
            $registry->addProcess($process);
            $ids[] = $process->getConfig()->getProcessId();
        }
        $this->processIds = $ids;
        $this->dispatcher = $dispatcher;
        $this->registry = $registry;
    }

    private function socketKey(string $path): string
    {
        $dir = dirname($path);
        return (realpath($dir) ?: $dir) . '/' . strtolower(basename($path));
    }

    public function getJobInfo(string $jobName): ?array
    {
        return isset($this->jobs[$jobName]) ? $this->table->get($jobName) : null;
    }

    public function getJobInfoList(): array
    {
        return $this->table->all();
    }

    /** @return array<string, array> 以 processId 索引的本实例最新登记记录。 */
    public function getProcessInfoList(): array
    {
        if ($this->registry === null) {
            return [];
        }
        $list = [];
        foreach ($this->processIds as $id) {
            $info = $this->registry->getProcessInfo($id);
            if ($info !== null) {
                $list[$id] = $info;
            }
        }
        return $list;
    }

    public function rightNow(string $jobName, float $timeout = 3.0): Response
    {
        return $this->dispatcherFor($jobName)->rightNow($jobName, $timeout);
    }

    public function dispatch(string $jobName, float $timeout = 1.0): Response
    {
        return $this->dispatcherFor($jobName)->dispatch($jobName, $timeout);
    }

    private function dispatcherFor(string $name): Dispatcher
    {
        if (!isset($this->jobs[$name])) {
            throw new Exception("crontab job {$name} not found");
        }
        return $this->dispatcher ?? throw new Exception('attachRegistry() is required before dispatching a job');
    }

    public function stop(string $jobName): bool
    {
        return isset($this->jobs[$jobName]) && $this->table->setStopped($jobName, true);
    }

    public function resume(string $jobName): bool
    {
        return isset($this->jobs[$jobName]) && $this->table->setStopped($jobName, false);
    }

    public function stopAll(): bool
    {
        return $this->changeAll(true);
    }

    public function resumeAll(): bool
    {
        return $this->changeAll(false);
    }

    private function changeAll(bool $stop): bool
    {
        $success = true;
        foreach ($this->jobs as $name => $job) {
            if (!$this->table->setStopped((string) $name, $stop)) {
                $success = false;
            }
        }
        return $success;
    }

    public function resetJobRule(string $jobName, string $jobRule): bool
    {
        return isset($this->jobs[$jobName]) && $this->table->resetRule($jobName, $jobRule);
    }
}
