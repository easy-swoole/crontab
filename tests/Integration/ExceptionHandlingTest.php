<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests\Integration;

use EasySwoole\Crontab\Config;
use EasySwoole\Crontab\Crontab;
use EasySwoole\Crontab\Exception\SocketException;
use EasySwoole\Crontab\Internal\JobTable;
use EasySwoole\Crontab\Internal\Protocol;
use EasySwoole\Crontab\JobInterface;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Crontab\Tests\Jobs\ProcessIdJob;
use EasySwoole\Crontab\Worker;
use EasySwoole\Process\Exception\ProcessException;
use EasySwoole\Process\ProcessRegistry;
use EasySwoole\Process\Socket\UnixProcessConfig;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Throwable;

final class ExceptionHandlingTest extends TestCase
{
    public function testJobFailureIsRecordedAndRepliedBeforeCallbacks(): void
    {
        $failure = new \RuntimeException('job failed');
        $job = $this->createStub(JobInterface::class);
        $job->method('run')->willThrowException($failure);
        $events = [];
        [$worker, $table] = $this->worker($job, static function (Throwable $error) use (&$events): void {
            $events[] = $error;
        });
        Coroutine\run(function () use ($worker, $job, $table, &$events): void {
            [$client, $peer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
            $job->method('onException')->willReturnCallback(static function (Throwable $error) use ($client, $table, &$events): void {
                $events[] = $table->get('demo')['lastError'];
                // 在回调中读取，确保无需等待回调返回就能拿到 302。
                $header = $client->recvAll(4, 0.2);
                if (is_string($header) && strlen($header) === 4) {
                    $body = $client->recvAll(Protocol::bodyLength($header), 0.2);
                    $events[] = Protocol::decodeResponse($body, Protocol::COMMAND_EXEC_JOB)->getStatus();
                }
                throw $error;
            });
            $client->sendAll(Protocol::request(Protocol::COMMAND_EXEC_JOB, 'demo'));
            $worker->onAccept($peer);
            $client->close();
        });
        self::assertSame(['job failed', Response::STATUS_JOB_EXEC_ERROR, $failure], $events);
    }

    public function testPartialReplyDoesNotBecomeAJobError(): void
    {
        $job = $this->createMock(JobInterface::class);
        $job->method('run')->willReturn(str_repeat('x', 1024 * 1024));
        $job->expects(self::never())->method('onException');
        $errors = [];
        [$worker, $table] = $this->worker($job, static function (Throwable $error) use (&$errors): void {
            $errors[] = $error;
        });
        Coroutine\run(static function () use ($worker): void {
            [$client, $peer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
            $peer->setOption(SOL_SOCKET, SO_SNDBUF, 8192);
            $client->sendAll(Protocol::request(Protocol::COMMAND_EXEC_JOB, 'demo'));
            $worker->onAccept($peer);
            $client->close();
        });
        self::assertCount(1, $errors);
        self::assertInstanceOf(SocketException::class, $errors[0]);
        self::assertMatchesRegularExpression('~demo .*sent [1-9][0-9]*/[0-9]+ bytes~', $errors[0]->getMessage());
        self::assertNull($table->get('demo')['lastError']);
        self::assertSame(1, $table->get('demo')['runTimes']);
    }

    public function testFailedAckCannotCancelJobOrHideItsFailure(): void
    {
        $events = [];
        $failure = new \RuntimeException('job failed');
        $job = $this->createStub(JobInterface::class);
        $job->method('run')->willReturnCallback(static function () use (&$events, $failure): never {
            $events[] = 'run';
            throw $failure;
        });
        $job->method('onException')->willReturnCallback(static function (Throwable $error) use (&$events): void {
            $events[] = $error;
            throw $error;
        });
        [$worker, $table] = $this->worker($job, static function (Throwable $error) use (&$events): never {
            $events[] = $error;
            throw $error;
        });
        $escaped = null;
        Coroutine\run(static function () use ($worker, &$escaped): void {
            [$client, $peer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
            $peer->setOption(SOL_SOCKET, SO_SNDBUF, 8192);
            // 预先填满回复方向的缓冲区，让 ACK 超时。
            $peer->sendAll(str_repeat('x', 1024 * 1024), 0.02);
            $client->sendAll(Protocol::request(Protocol::COMMAND_DISPATCH_JOB, 'demo'));
            try {
                $worker->onAccept($peer);
            } catch (Throwable $error) {
                $escaped = $error;
            }
            $client->close();
        });
        self::assertSame('run', $events[0]);
        self::assertInstanceOf(SocketException::class, $events[1]);
        self::assertSame([$failure, $failure], array_slice($events, 2));
        self::assertSame($failure, $escaped);
        self::assertSame('job failed', $table->get('demo')['lastError']);
    }

    public function testSchedulerReportsMissingWorkerAndPropagatesUnhandledErrors(): void
    {
        $errors = [];
        $handler = static function (Throwable $error) use (&$errors): void {
            $errors[] = $error;
        };
        foreach ([$handler, null] as $callback) {
            $config = new Config(['tempDir' => '/tmp', 'serverName' => bin2hex(random_bytes(8)), 'onException' => $callback]);
            $registry = new ProcessRegistry();
            (new Crontab($config))->register(new ProcessIdJob('demo'))->attachRegistry($registry);
            $scheduler = array_values($registry->getProcessList())[0];
            $args = $scheduler->getConfig()->getArg();
            (new \ReflectionProperty($scheduler, 'table'))->setValue($scheduler, $args['jobTable']);
            (new \ReflectionProperty($scheduler, 'dispatcher'))->setValue($scheduler, $args['dispatcher']);
            $escaped = null;
            Coroutine\run(static function () use ($scheduler, &$escaped): void {
                try {
                    (new \ReflectionMethod($scheduler, 'dispatch'))->invoke($scheduler, 'demo', '* * * * *');
                } catch (Throwable $error) {
                    $escaped = $error;
                }
            });
            if ($callback === null) {
                self::assertInstanceOf(ProcessException::class, $escaped);
                self::assertInstanceOf(SocketException::class, $escaped->getPrevious());
            } else {
                self::assertNull($escaped);
                self::assertCount(1, $errors);
                self::assertInstanceOf(SocketException::class, $errors[0]);
                self::assertSame(Response::STATUS_DISPATCH_FAILED, $errors[0]->getCode());
                self::assertStringContainsString('demo', $errors[0]->getMessage());
            }
        }
    }

    /** @return array{Worker, JobTable} */
    private function worker(JobInterface $job, callable $handler): array
    {
        $worker = new Worker(new UnixProcessConfig('unused'));
        $table = new JobTable();
        $table->register('demo', '* * * * *');
        foreach (['jobs' => ['demo' => $job], 'table' => $table, 'onException' => $handler] as $key => $value) {
            (new \ReflectionProperty($worker, $key))->setValue($worker, $value);
        }
        return [$worker, $table];
    }
}
