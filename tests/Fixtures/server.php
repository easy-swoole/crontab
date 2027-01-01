<?php

declare(strict_types=1);

use EasySwoole\Crontab\Config;
use EasySwoole\Crontab\Crontab;
use EasySwoole\Crontab\JobInterface;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Crontab\Tests\Jobs\ProcessIdJob;
use EasySwoole\Crontab\Tests\Jobs\PrivilegedProcessIdJob;
use EasySwoole\Crontab\Worker;
use EasySwoole\Process\ProcessRegistry;
use Swoole\Http\Request;
use Swoole\Http\Response as HttpResponse;
use Swoole\Http\Server;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php server.php <runtime-dir> <port>\n");
    exit(64);
}

$runtimeDir = $argv[1];
$port = (int) $argv[2];

$config = new Config();
$config->setServerName('Integration');
$config->setTempDir($runtimeDir);
$config->setOnWorkerStart(static function (Worker $worker) use ($runtimeDir): void {
    $name = $worker->getConfig()->getArg()['crontabWorkerName'];
    file_put_contents($runtimeDir . '/worker-' . $name . '.pid', (string) getmypid());
});

$crontab = new Crontab($config);
$crontab->register(new ProcessIdJob());
$crontab->register(new PrivilegedProcessIdJob());
foreach ([str_repeat('a', 63), str_repeat('心', 21)] as $jobName) {
    $crontab->register(new ProcessIdJob($jobName));
}

$crontab->register(new class($runtimeDir) implements JobInterface {
    public function __construct(private string $dir)
    {
    }

    public function jobName(): string
    {
        return 'FailingJob';
    }

    public function crontabRule(): string
    {
        return '0 0 1 1 *';
    }

    public function run(): never
    {
        throw new RuntimeException(str_repeat('错', 342));
    }

    public function onException(Throwable $throwable): void
    {
        file_put_contents($this->dir . '/exception.txt', $throwable->getMessage());
    }
});
$crontab->stop('FailingJob');

$registry = new ProcessRegistry();
$crontab->attachRegistry($registry);

$server = new Server('127.0.0.1', $port);
$server->set([
    'worker_num' => 1,
    'max_wait_time' => 3,
    'log_file' => $runtimeDir . '/swoole.log',
    'log_level' => SWOOLE_LOG_WARNING,
]);

$server->on('start', static function (Server $server) use ($runtimeDir): void {
    file_put_contents($runtimeDir . '/ready.json', json_encode([
        'masterPid' => $server->master_pid,
        'managerPid' => $server->manager_pid,
    ], JSON_THROW_ON_ERROR));
});

$server->on('managerStart', static function (Server $server) use ($runtimeDir): void {
    file_put_contents($runtimeDir . '/manager.pid', (string) $server->manager_pid);
});

$server->on('shutdown', static function () use ($runtimeDir): void {
    file_put_contents($runtimeDir . '/shutdown', 'ok');
});

$server->on('request', static function (Request $request, HttpResponse $response) use ($crontab, $server): void {
    $path = $request->server['request_uri'];
    if ($path === '/stop-all' || $path === '/resume-all') {
        $result = $path === '/stop-all' ? $crontab->stopAll() : $crontab->resumeAll();
        $response->header('Content-Type', 'application/json');
        $response->end(json_encode([
            'result' => $result,
            'tasks' => $crontab->getJobInfoList(),
        ], JSON_THROW_ON_ERROR));
        return;
    }

    if ($path === '/status') {
        $response->header('Content-Type', 'application/json');
        $response->end(json_encode([
            'processes' => $crontab->getProcessInfoList(),
            'tasks' => $crontab->getJobInfoList(),
        ], JSON_THROW_ON_ERROR));
        return;
    }

    if ($path === '/run-failing') {
        $response->end(json_encode(['status' => $crontab->rightNow('FailingJob')->getStatus()], JSON_THROW_ON_ERROR));
        return;
    }

    if ($path === '/run' || $path === '/run-privileged') {
        $jobName = $path === '/run' ? 'ProcessIdJob' : 'PrivilegedProcessIdJob';
        $jobResponse = $crontab->rightNow($jobName);
        $processIds = [$server->master_pid, $server->manager_pid];
        for ($workerId = 0; $workerId < 5; ++$workerId) {
            $workerPid = $server->getWorkerPid($workerId);
            if (is_int($workerPid) && $workerPid > 0) {
                $processIds[] = $workerPid;
            }
        }
        if (is_int($jobResponse->getResult())) {
            $processIds[] = $jobResponse->getResult();
        }
        $response->header('Content-Type', 'application/json');
        $response->end(json_encode([
            'status' => $jobResponse->getStatus(),
            'result' => $jobResponse->getResult(),
            'processIds' => array_values(array_unique($processIds)),
        ], JSON_THROW_ON_ERROR));
        return;
    }

    $response->status(404);
    $response->end((string) Response::STATUS_UNKNOWN_COMMAND);
});

$registry->attachToServer($server);
$server->start();
