<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests\Integration;

use EasySwoole\Crontab\Protocol\Response;
use PHPUnit\Framework\TestCase;

final class ServerSignalTest extends TestCase
{
    /** @var resource|null */
    private mixed $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private ?string $runtimeDir = null;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                proc_terminate($this->process, SIGKILL);
                $this->waitForProcessExit(3.0);
            }
            proc_close($this->process);
        }

        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if ($this->runtimeDir !== null) {
            $this->removeDirectory($this->runtimeDir);
        }
    }

    public function testBoundaryJobsAreScheduledAndServerExitsOnSigterm(): void
    {
        $this->requireRuntimeCapabilities();

        // Unix domain socket paths are limited to roughly 104 bytes on macOS.
        $this->runtimeDir = '/tmp/ct-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->runtimeDir, 0700));
        $port = $this->reserveTcpPort();

        $command = [
            PHP_BINARY,
            dirname(__DIR__) . '/Fixtures/server.php',
            $this->runtimeDir,
            (string) $port,
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $this->process = proc_open($command, $descriptors, $this->pipes, dirname(__DIR__, 2));
        self::assertIsResource($this->process);
        $serverPid = proc_get_status($this->process)['pid'];
        self::assertIsInt($serverPid);
        self::assertGreaterThan(0, $serverPid);
        fclose($this->pipes[0]);
        unset($this->pipes[0]);
        stream_set_blocking($this->pipes[1], false);
        stream_set_blocking($this->pipes[2], false);

        $readyFile = $this->runtimeDir . '/ready.json';
        $this->waitUntil(
            static fn (): bool => is_file($readyFile),
            10.0,
            'Swoole server did not create its readiness file.'
        );

        $ready = json_decode((string) file_get_contents($readyFile), true, flags: JSON_THROW_ON_ERROR);
        $masterPid = $ready['masterPid'];
        self::assertIsInt($masterPid);
        self::assertGreaterThan(0, $masterPid);

        $managerPidFile = $this->runtimeDir . '/manager.pid';
        $this->waitUntil(
            static fn (): bool => is_file($managerPidFile),
            10.0,
            'Swoole manager did not publish its PID.'
        );
        $managerPid = (int) file_get_contents($managerPidFile);
        self::assertGreaterThan(0, $managerPid);

        foreach (['normal', 'PrivilegedProcessIdJob'] as $workerName) {
            $workerSocket = $this->runtimeDir . '/Integration.CrontabWorker.' . $workerName . '.sock';
            $this->waitUntil(
                static fn (): bool => file_exists($workerSocket),
                10.0,
                'Crontab worker did not create its Unix socket.'
            );
        }

        $payload = $this->request($port, '/run');
        self::assertSame(Response::STATUS_OK, $payload['status']);
        self::assertIsInt($payload['result']);
        self::assertGreaterThan(0, $payload['result']);

        $normalWorkerPid = $payload['result'];
        $privilegedPayload = $this->request($port, '/run-privileged');
        self::assertSame(Response::STATUS_OK, $privilegedPayload['status']);
        self::assertIsInt($privilegedPayload['result']);
        self::assertGreaterThan(0, $privilegedPayload['result']);
        self::assertNotSame($normalWorkerPid, $privilegedPayload['result']);
        self::assertSame($normalWorkerPid, (int) file_get_contents($this->runtimeDir . '/worker-normal.pid'));
        self::assertSame(
            $privilegedPayload['result'],
            (int) file_get_contents($this->runtimeDir . '/worker-PrivilegedProcessIdJob.pid')
        );

        $failure = $this->request($port, '/run-failing');
        self::assertSame(Response::STATUS_JOB_EXEC_ERROR, $failure['status']);
        $this->waitUntil(
            fn (): bool => @file_get_contents($this->runtimeDir . '/exception.txt') === str_repeat('错', 342),
            2.0,
            'The job exception callback did not finish after the reply.'
        );
        self::assertSame(str_repeat('错', 342), file_get_contents($this->runtimeDir . '/exception.txt'));
        $status = $this->request($port, '/status');
        self::assertSame(str_repeat('错', 341), $status['tasks']['FailingJob']['lastError']);
        self::assertGreaterThan(0, $status['tasks']['FailingJob']['lastErrorTime']);
        self::assertTrue($status['tasks']['FailingJob']['isStop']);
        self::assertSame(1, $status['tasks']['FailingJob']['runTimes']);

        $processes = $status['processes'];
        self::assertCount(3, $processes);
        self::assertEqualsCanonicalizing([
            'Integration.CrontabScheduler',
            'Integration.CrontabWorker',
            'Integration.CrontabWorker.PrivilegedProcessIdJob',
        ], array_column($processes, 'processName'));
        $processIds = array_values(array_unique([
            ...$payload['processIds'],
            ...$privilegedPayload['processIds'],
            ...array_column($processes, 'pid'),
            $managerPid,
            $serverPid,
        ]));
        self::assertIsArray($processIds);
        self::assertContains($masterPid, $processIds);
        self::assertGreaterThanOrEqual(
            5,
            count($processIds),
            'Expected the Swoole server and all three Crontab custom processes: '
                . json_encode($processIds, JSON_THROW_ON_ERROR)
        );

        $boundaryNames = [str_repeat('a', 63), str_repeat('心', 21)];
        $this->waitUntil(
            function () use ($port, $boundaryNames): bool {
                $tasks = $this->request($port, '/status')['tasks'];
                foreach ($boundaryNames as $name) {
                    if (!isset($tasks[$name]) || $tasks[$name]['runTimes'] < 1) {
                        return false;
                    }
                }
                return true;
            },
            65.0,
            'Jobs with 63-byte names were not automatically scheduled.'
        );
        $tasks = $this->request($port, '/status')['tasks'];
        self::assertCount(5, $tasks);
        foreach ($boundaryNames as $name) {
            self::assertSame($name, $tasks[$name]['jobName']);
            self::assertGreaterThan(0, $tasks[$name]['runTimes']);
        }

        $stopped = $this->request($port, '/stop-all');
        self::assertTrue($stopped['result']);
        self::assertSame(array_keys($tasks), array_keys($stopped['tasks']));
        foreach ($stopped['tasks'] as $name => $task) {
            self::assertSame($name, $task['jobName']);
            self::assertTrue($task['isStop']);
            self::assertNull($task['nextRunTime']);
        }

        $resumed = $this->request($port, '/resume-all');
        self::assertTrue($resumed['result']);
        self::assertSame(array_keys($tasks), array_keys($resumed['tasks']));
        foreach ($resumed['tasks'] as $name => $task) {
            self::assertSame($name, $task['jobName']);
            self::assertFalse($task['isStop']);
        }

        self::assertTrue(posix_kill($serverPid, SIGTERM));
        $exitCode = $this->waitForProcessExit(10.0);

        self::assertNotNull($exitCode, $this->processOutput('Server did not exit after SIGTERM.'));
        self::assertContains($exitCode, [0, 143], 'Unexpected server exit code.');
        $this->waitUntil(
            fn (): bool => $this->runningProcessIds($processIds) === [],
            5.0,
            'One or more Swoole/Crontab child processes survived SIGTERM.'
        );
        self::assertFileExists($this->runtimeDir . '/shutdown');
    }

    private function requireRuntimeCapabilities(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('The Swoole extension is required.');
        }
        if (!extension_loaded('posix')) {
            self::markTestSkipped('The POSIX extension is required.');
        }
        if (!function_exists('proc_open') || !defined('SIGTERM')) {
            self::markTestSkipped('Process control functions and signals are required.');
        }
    }

    private function reserveTcpPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        self::assertIsResource($socket, $errorMessage);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        self::assertIsString($address);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        self::assertGreaterThan(0, $port);

        return $port;
    }

    /** @return array<string, mixed> */
    private function request(int $port, string $path): array
    {
        $socket = stream_socket_client("tcp://127.0.0.1:{$port}", $errorCode, $errorMessage, 3);
        self::assertIsResource($socket, $errorMessage);
        fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        stream_set_timeout($socket, 5);
        $rawResponse = stream_get_contents($socket);
        fclose($socket);

        self::assertIsString($rawResponse);
        self::assertStringContainsString('HTTP/1.1 200', $rawResponse, $this->processOutput('Request failed.'));
        [, $body] = explode("\r\n\r\n", $rawResponse, 2);

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<int> $processIds
     * @return list<int>
     */
    private function runningProcessIds(array $processIds): array
    {
        return array_values(array_filter(
            $processIds,
            static fn (int $pid): bool => posix_kill($pid, 0)
        ));
    }

    private function waitForProcessExit(float $timeout): ?int
    {
        $deadline = microtime(true) + $timeout;
        do {
            $status = proc_get_status($this->process);
            if (!$status['running']) {
                return $status['exitcode'];
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        return null;
    }

    private function waitUntil(callable $condition, float $timeout, string $failureMessage): void
    {
        $deadline = microtime(true) + $timeout;
        do {
            if ($condition()) {
                return;
            }
            if (is_resource($this->process) && !proc_get_status($this->process)['running']) {
                self::fail($this->processOutput($failureMessage));
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        self::fail($this->processOutput($failureMessage));
    }

    private function processOutput(string $message): string
    {
        $stdout = isset($this->pipes[1]) ? stream_get_contents($this->pipes[1]) : '';
        $stderr = isset($this->pipes[2]) ? stream_get_contents($this->pipes[2]) : '';

        return trim("{$message}\nSTDOUT:\n{$stdout}\nSTDERR:\n{$stderr}");
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \FilesystemIterator($directory);
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                $this->removeDirectory($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
