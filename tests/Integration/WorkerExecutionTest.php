<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests\Integration;

use EasySwoole\Crontab\Config;
use EasySwoole\Crontab\Crontab;
use EasySwoole\Crontab\Exception\SocketException;
use EasySwoole\Crontab\Internal\Protocol;
use EasySwoole\Crontab\Internal\UnixClient;
use EasySwoole\Crontab\JobInterface;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Crontab\Tests\Jobs\PrivilegedProcessIdJob;
use EasySwoole\Crontab\Tests\Jobs\ProcessIdJob;
use EasySwoole\Process\ProcessRegistry;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Process;

final class WorkerExecutionTest extends TestCase
{
    public function testAckPrecedesCompletionAndReplyErrorsLeaveWorkerAlive(): void
    {
        $dir = '/tmp/ct-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));
        $config = new Config(['tempDir' => $dir, 'serverName' => 'Test']);
        $config->setOnException(static function (\Throwable $error): void {
            // slow 的同步调用会主动超时断开。
            if (!$error instanceof SocketException || !str_contains($error->getMessage(), 'for slow ')) {
                throw $error;
            }
        });
        $c = (new Crontab($config))->register(new ProcessIdJob())->register(new PrivilegedProcessIdJob());
        foreach (['slow', 'invalid', 'large', 'max', 'zero'] as $name) {
            $c->register(new class($name, $dir) implements JobInterface {
                public function __construct(private string $name, private string $dir)
                {
                }

                public function jobName(): string
                {
                    return $this->name;
                }

                public function crontabRule(): string
                {
                    return '* * * * *';
                }

                public function run(): string|int|null
                {
                    if ($this->name === 'slow') {
                        Coroutine::sleep(0.25);
                        file_put_contents($this->dir . '/done', '1', FILE_APPEND);
                        return null;
                    }
                    return match ($this->name) {
                        'invalid' => "\xff",
                        'large' => str_repeat('x', Protocol::MAX_PACKAGE_SIZE),
                        'max' => str_repeat('x', Protocol::MAX_PACKAGE_SIZE - strlen(Protocol::response(new Response(0, '')))),
                        'zero' => 0,
                    };
                }

                public function onException(\Throwable $throwable): void
                {
                    throw $throwable;
                }
            });
        }
        foreach (['same', 'resume', 'changed', 'stopped', 'future', 'weekday'] as $name) {
            $c->register(new ProcessIdJob($name));
        }
        $c->stopAll();
        $registry = new ProcessRegistry();
        $c->attachRegistry($registry);
        $worker = array_values($registry->getProcessList())[1];
        $path = $worker->getConfig()->getSocketFile();
        $pid = $worker->getSwooleProcess()->start();
        self::assertIsInt($pid);
        try {
            $deadline = microtime(true) + 3;
            while (!file_exists($path) && microtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertFileExists($path);
            $this->checkMinuteDispatch($c, array_values($registry->getProcessList())[0]);
            $observed = [];
            Coroutine\run(function () use ($c, $dir, $path, &$observed): void {
                $observed['ack'] = $c->dispatch('slow');
                $observed['finishedAtAck'] = file_exists($dir . '/done');
                $observed['timeout'] = $c->rightNow('slow', 0.05);
                $observed['wrongWorker'] = UnixClient::request($path, Protocol::COMMAND_DISPATCH_JOB, 'PrivilegedProcessIdJob', 1);
                $observed['invalid'] = $c->rightNow('invalid');
                $observed['large'] = $c->rightNow('large');
                $observed['max'] = strlen($c->rightNow('max')->getResult() ?? '');
                $observed['asyncInvalid'] = $c->dispatch('invalid');
                $observed['zero'] = $c->rightNow('zero');
                $observed['pid'] = $c->rightNow('ProcessIdJob')->getResult();
                Coroutine::sleep(0.35);
            });
            self::assertTrue($observed['ack']->isAccepted());
            self::assertFalse($observed['finishedAtAck']);
            self::assertSame(Response::STATUS_PACKAGE_READ_TIMEOUT, $observed['timeout']->getStatus());
            self::assertSame('11', file_get_contents($dir . '/done'));
            self::assertSame(2, $c->getJobInfo('slow')['runTimes']);
            self::assertSame(Response::STATUS_JOB_NOT_EXIST, $observed['wrongWorker']->getStatus());
            self::assertSame(0, $c->getJobInfo('PrivilegedProcessIdJob')['runTimes']);
            self::assertSame(Response::STATUS_RESULT_ENCODE_ERROR, $observed['invalid']->getStatus());
            self::assertSame(Response::STATUS_RESULT_TOO_LARGE, $observed['large']->getStatus());
            self::assertSame(Protocol::MAX_PACKAGE_SIZE - strlen(Protocol::response(new Response(0, ''))), $observed['max']);
            self::assertTrue($observed['asyncInvalid']->isAccepted());
            self::assertNull($c->getJobInfo('invalid')['lastError']);
            self::assertSame(2, $c->getJobInfo('invalid')['runTimes']);
            self::assertTrue($observed['zero']->isSuccess());
            self::assertSame(0, $observed['zero']->getResult());
            self::assertSame($pid, $observed['pid']);
        } finally {
            Process::kill($pid, SIGTERM);
            Process::wait();
            foreach (glob($dir . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    private function checkMinuteDispatch(Crontab $c, \EasySwoole\Crontab\Scheduler $scheduler): void
    {
        $args = $scheduler->getConfig()->getArg();
        $now = new \DateTimeImmutable('2027-01-01 12:36:00');
        $minute = intdiv($now->getTimestamp(), 60);
        foreach (['table' => $args['jobTable'], 'dispatcher' => $args['dispatcher'], 'lastMinute' => $minute - 1] as $key => $value) {
            (new \ReflectionProperty($scheduler, $key))->setValue($scheduler, $value);
        }
        $fire = new \ReflectionMethod($scheduler, 'dispatchDueJobs');
        foreach (['same', 'resume', 'changed', 'stopped', 'future'] as $name) {
            $c->resume($name);
            $c->resetJobRule($name, '36 12 * * *');
        }
        $c->resetJobRule('same', '36 12 * * *');
        $c->stop('resume');
        $c->resume('resume');
        $c->resetJobRule('changed', '* * * * *');
        $c->stop('stopped');
        $c->resetJobRule('future', '37 12 * * *');
        // 2027-01-01 是周五，MON-FRI/2 应命中周一、三、五。
        $c->resetJobRule('weekday', '36 12 * * MON-FRI/2');
        $c->resume('weekday');
        Coroutine\run(function () use ($fire, $scheduler, $now): void {
            $fire->invoke($scheduler, $now);
            $fire->invoke($scheduler, $now->modify('+3 seconds'));
            $fire->invoke($scheduler, $now->modify('-1 minute'));
        });
        foreach (['same' => 1, 'resume' => 1, 'changed' => 1, 'stopped' => 0, 'future' => 0, 'weekday' => 1] as $name => $count) {
            self::assertSame($count, $c->getJobInfo($name)['runTimes'], $name);
        }
    }
}
