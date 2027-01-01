<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests;

use EasySwoole\Crontab\Config;
use EasySwoole\Crontab\Crontab;
use EasySwoole\Crontab\Exception\Exception;
use EasySwoole\Crontab\JobInterface;
use EasySwoole\Crontab\PrivilegeJobInterface;
use EasySwoole\Crontab\Scheduler;
use EasySwoole\Crontab\Worker;
use EasySwoole\Crontab\Tests\Jobs\JobPerMin;
use EasySwoole\Crontab\Tests\Jobs\PrivilegedProcessIdJob;
use EasySwoole\Process\AbstractProcess;
use EasySwoole\Process\ProcessConfig;
use EasySwoole\Process\ProcessRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CrontabTest extends TestCase
{
    private function crontab(string $serverName = 'Demo'): Crontab
    {
        // 路径长度校验不应受源码检出目录长度影响。
        return new Crontab(new Config(['serverName' => $serverName, 'tempDir' => '/tmp']));
    }

    public static function invalidPrivilegedJobNames(): iterable
    {
        foreach (['', '../task', 'path/task', 'normal', 'Normal', 'NORMAL'] as $name) {
            yield [$name];
        }
    }

    #[DataProvider('invalidPrivilegedJobNames')]
    public function testInvalidPrivilegedJobNameIsRejected(string $name): void
    {
        $job = $this->createMock(PrivilegeJobInterface::class);
        $job->method('jobName')->willReturn($name);
        $job->method('crontabRule')->willReturn('* * * * *');

        $this->expectException(Exception::class);

        $this->crontab()->register($job);
    }

    public function testValidPrivilegedJobNameCanBeRegistered(): void
    {
        $job = $this->createMock(PrivilegeJobInterface::class);
        $job->method('jobName')->willReturn('Task_01-backup');
        $job->method('crontabRule')->willReturn('* * * * *');
        $crontab = $this->crontab();

        self::assertSame($crontab, $crontab->register($job));
    }

    public function testNormalJobNameIsNotRestrictedToSocketSafeCharacters(): void
    {
        $crontab = $this->crontab();

        self::assertSame($crontab, $crontab->register($this->createJob('App\\Jobs\\Backup', '* * * * *')));
    }

    public function testJobCanBeRegistered(): void
    {
        $crontab = $this->crontab();

        self::assertSame($crontab, $crontab->register(new JobPerMin()));
    }

    public function testDuplicateJobIsRejected(): void
    {
        $crontab = $this->crontab();
        $crontab->register(new JobPerMin());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab job JobPerMin is already registered');

        $crontab->register(new JobPerMin());
    }

    public function testInvalidCronRuleIsRejected(): void
    {
        $crontab = $this->crontab();
        $job = $this->createJob('InvalidJob', 'not a cron rule');

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab rule for InvalidJob is invalid');

        $crontab->register($job);
    }

    public static function maximumLengthJobNames(): iterable
    {
        yield 'ASCII normal' => [str_repeat('a', 63), false];
        yield 'Chinese normal' => [str_repeat('心', 21), false];
        yield 'ASCII privileged' => [str_repeat('a', 63), true];
    }

    #[DataProvider('maximumLengthJobNames')]
    public function testJobNameAtMaximumLengthCanBeRegistered(string $name, bool $privileged): void
    {
        $job = $this->createStub($privileged ? PrivilegeJobInterface::class : JobInterface::class);
        $job->method('jobName')->willReturn($name);
        $job->method('crontabRule')->willReturn('* * * * *');
        $crontab = $this->crontab();

        self::assertSame($crontab, $crontab->register($job));
    }

    public static function overlongJobNames(): iterable
    {
        yield '64 ASCII bytes' => [str_repeat('a', 64), false];
        yield '70 ASCII bytes' => [str_repeat('a', 70), false];
        yield '128 ASCII bytes' => [str_repeat('a', 128), false];
        yield '64 bytes including Chinese' => [str_repeat('心', 21) . 'a', false];
        yield '66 Chinese bytes' => [str_repeat('心', 22), false];
        yield '64 privileged ASCII bytes' => [str_repeat('a', 64), true];
    }

    #[DataProvider('overlongJobNames')]
    public function testJobNameExceedingMaximumLengthIsRejected(string $name, bool $privileged): void
    {
        $job = $this->createStub($privileged ? PrivilegeJobInterface::class : JobInterface::class);
        $job->method('jobName')->willReturn($name);
        $job->method('crontabRule')->willReturn('* * * * *');
        $crontab = $this->crontab();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab job name length cannot exceed 63 bytes');

        $crontab->register($job);
    }

    public function testJobCanBeStoppedResumedAndReset(): void
    {
        $crontab = $this->crontab();
        $crontab->register(new JobPerMin());

        self::assertTrue($crontab->stop('JobPerMin'));
        self::assertTrue($crontab->getJobInfo('JobPerMin')['isStop']);

        self::assertTrue($crontab->resume('JobPerMin'));
        self::assertFalse($crontab->getJobInfo('JobPerMin')['isStop']);

        self::assertTrue($crontab->resetJobRule('JobPerMin', '*/5 * * * *'));
        self::assertSame('*/5 * * * *', $crontab->getJobInfo('JobPerMin')['jobRule']);
        self::assertGreaterThan(time(), $crontab->getJobInfo('JobPerMin')['nextRunTime']);
    }

    public function testOperationsOnUnknownJobReturnFalse(): void
    {
        $crontab = $this->crontab();

        self::assertFalse($crontab->stop('missing'));
        self::assertFalse($crontab->resume('missing'));
        self::assertFalse($crontab->resetJobRule('missing', '* * * * *'));
    }

    public function testResetRejectsInvalidCronRule(): void
    {
        $crontab = $this->crontab();
        $crontab->register(new JobPerMin());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab rule for JobPerMin is invalid');

        $crontab->resetJobRule('JobPerMin', 'invalid');
    }

    public function testRightNowRejectsUnknownJobBeforeOpeningSocket(): void
    {
        $crontab = $this->crontab();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab job missing not found');

        $crontab->rightNow('missing');
    }

    public function testProcessesAreRegisteredInCallerRegistry(): void
    {
        $registry = new ProcessRegistry();
        $crontab = $this->crontab();
        $crontab->register(new JobPerMin());
        $crontab->register(new PrivilegedProcessIdJob());

        $crontab->attachRegistry($registry);

        $processes = array_values($registry->getProcessList());
        self::assertCount(3, $processes);
        self::assertInstanceOf(Scheduler::class, $processes[0]);
        self::assertInstanceOf(Worker::class, $processes[1]);
        self::assertInstanceOf(Worker::class, $processes[2]);
        self::assertSame('JobPerMin', $crontab->getJobInfo('JobPerMin')['jobName']);
        self::assertSame([], $crontab->getProcessInfoList());

        $config = (new ProcessConfig())
            ->setProcessName('Bridge')
            ->setProcessGroup('Application');
        $bridge = new class($config) extends AbstractProcess {
            protected function run(mixed $arg): void
            {
            }
        };
        $registry->addProcess($bridge);
        $processes = $registry->getProcessList();
        self::assertCount(4, $processes);
        self::assertSame($bridge, $registry->getProcess($config->getProcessId()));
    }

    public static function repeatedRegistryTargets(): iterable
    {
        yield 'same registry' => [true];
        yield 'different registry' => [false];
    }

    #[DataProvider('repeatedRegistryTargets')]
    public function testRepeatedRegistryAttachmentIsRejected(bool $sameRegistry): void
    {
        $registry = new ProcessRegistry();
        $crontab = $this->crontab();
        $crontab->register(new JobPerMin());
        $crontab->attachRegistry($registry);
        $target = $sameRegistry ? $registry : new ProcessRegistry();
        $processes = $target->getProcessList();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab instance has already been attached to a registry');

        try {
            $crontab->attachRegistry($target);
        } finally {
            self::assertSame($processes, $target->getProcessList());
        }
    }

    public function testFailedRegistryAttachmentCanBeRetried(): void
    {
        $registry = new ProcessRegistry();
        $registry->closeRegistration();
        $crontab = $this->crontab();
        $crontab->register(new JobPerMin());

        try {
            $crontab->attachRegistry($registry);
            self::fail('Attaching to a closed registry must fail.');
        } catch (\LogicException $exception) {
            self::assertSame('Process registration is closed.', $exception->getMessage());
        }

        $replacement = new ProcessRegistry();
        $crontab->attachRegistry($replacement);
        self::assertCount(2, $replacement->getProcessList());
    }

    public function testPartialRegistryFailureDoesNotMarkAttachmentComplete(): void
    {
        $registry = new class extends ProcessRegistry {
            private int $attempts = 0;

            public function addProcess(AbstractProcess $process): self
            {
                if (++$this->attempts === 3) {
                    throw new \RuntimeException('registration failed');
                }
                return parent::addProcess($process);
            }
        };
        $crontab = $this->crontab();
        $crontab->register(new JobPerMin());
        $crontab->register(new PrivilegedProcessIdJob());

        try {
            $crontab->attachRegistry($registry);
            self::fail('The third registration must fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('registration failed', $exception->getMessage());
        }
        self::assertCount(2, $registry->getProcessList());
        self::assertSame([], $crontab->getProcessInfoList());

        $replacement = new ProcessRegistry();
        $crontab->attachRegistry($replacement);
        self::assertCount(3, $replacement->getProcessList());
    }

    public function testEmptyCrontabDoesNotRegisterProcesses(): void
    {
        $registry = new ProcessRegistry();
        $crontab = $this->crontab();

        $crontab->attachRegistry($registry);
        self::assertSame([], $registry->getProcessList());
        self::assertSame([], $crontab->getProcessInfoList());

        $crontab->register(new JobPerMin());
        $crontab->attachRegistry($registry);
        self::assertCount(2, $registry->getProcessList());
    }

    public function testRegistrationInitializesStateAndFreezesDefinitionsAtAttachment(): void
    {
        $job = $this->createMock(PrivilegeJobInterface::class);
        $job->expects(self::once())->method('jobName')->willReturn('demo');
        $job->expects(self::once())->method('crontabRule')->willReturn('* * * * *');
        $c = $this->crontab()->register($job);
        self::assertNull($c->getJobInfo('missing'));
        $info = $c->getJobInfo('demo');
        self::assertGreaterThan(time(), $info['nextRunTime']);
        self::assertSame([
            'jobName' => 'demo',
            'jobRule' => '* * * * *',
            'isStop' => false,
            'runTimes' => 0,
            'lastRunTime' => null,
            'nextRunTime' => $info['nextRunTime'],
            'lastError' => null,
            'lastErrorTime' => null,
        ], $info);
        $info['isStop'] = true;
        self::assertFalse($c->getJobInfoList()['demo']['isStop']);
        $c->register(new JobPerMin());
        self::assertTrue($c->stopAll());
        self::assertTrue($c->resetJobRule('demo', '5 * * * *'));
        $c->attachRegistry(new ProcessRegistry());
        self::assertSame('5 * * * *', $c->getJobInfo('demo')['jobRule']);
        self::assertTrue($c->getJobInfo('demo')['isStop']);
        self::assertTrue($c->getJobInfo('JobPerMin')['isStop']);
        self::assertTrue($c->resumeAll());
        self::assertFalse($c->getJobInfo('demo')['isStop']);
        self::assertFalse($c->getJobInfo('JobPerMin')['isStop']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('cannot register jobs');
        $c->register($this->createJob('late', '* * * * *'));
    }

    public static function invalidNormalNames(): iterable
    {
        yield [''];
        yield ["a\0b"];
        yield ["bad\xff"];
    }

    #[DataProvider('invalidNormalNames')]
    public function testNormalNameMustBeUsableAsTableAndJsonKey(string $name): void
    {
        $this->expectException(Exception::class);
        $this->crontab()->register($this->createJob($name, '* * * * *'));
    }

    public function testLongRulesSurviveRegistrationAndUpdateByteForByte(): void
    {
        $rule = implode(',', range(1, 29)) . ' * * * *';
        $max = str_pad($rule, 512);
        $c = $this->crontab()->register($this->createJob('demo', $rule));
        self::assertSame($rule, $c->getJobInfo('demo')['jobRule']);
        self::assertTrue($c->resetJobRule('demo', $max));
        self::assertSame($max, $c->getJobInfo('demo')['jobRule']);
    }

    public function testNextRunTimeFollowsNamedWeekdaySteps(): void
    {
        $c = $this->crontab()->register($this->createJob('demo', '0 9 * * MON-FRI/2'));
        foreach ([$c->getJobInfo('demo'), $c->getJobInfoList()['demo']] as $info) {
            self::assertContains(date('N H:i', $info['nextRunTime']), ['1 09:00', '3 09:00', '5 09:00']);
        }
    }

    public static function rejectedRules(): iterable
    {
        yield '513 bytes' => [str_pad('* * * * *', 513)];
        yield 'no matching date' => ['0 0 31 2 *'];
        yield 'seconds not supported' => ['* * * * * *'];
        yield 'aliases not supported' => ['@daily'];
        yield 'negative step' => ['*/-5 * * * *'];
        yield 'multiple steps' => ['*/5/2 * * * *'];
        yield 'reversed minute range' => ['10-3 * * * *'];
        yield 'scientific notation' => ['1e1 * * * *'];
        yield 'malformed weekday' => ['0 0 * * MON#1#extra'];
        yield 'invalid expression' => ['bad'];
    }

    #[DataProvider('rejectedRules')]
    public function testRejectedRuleLeavesRegistrationAndStateIntact(string $rule): void
    {
        $c = $this->crontab();
        try {
            $c->register($this->createJob('demo', $rule));
            self::fail('Expected initial rule rejection');
        } catch (Exception $e) {
            self::assertNull($c->getJobInfo('demo'));
        }
        $c->register($this->createJob('demo', '*/10 * * * *'));
        $c->stop('demo');
        $before = $c->getJobInfo('demo');
        $this->expectException(Exception::class);
        try {
            $c->resetJobRule('demo', $rule);
        } finally {
            self::assertSame($before, $c->getJobInfo('demo'));
        }
    }

    public function testFailedWritesAreReportedAndBatchContinues(): void
    {
        $c = $this->crontab();
        $table = new class(512) extends \Swoole\Table {
            public bool $fail = true;
            public array $rows = [];

            public function set(string $key, array $value): bool
            {
                if ($this->fail && $key === 'first') {
                    return false;
                }
                $this->rows[$key] = $value + ($this->rows[$key] ?? []);
                return true;
            }
        };
        $jobs = (new \ReflectionProperty($c, 'table'))->getValue($c);
        (new \ReflectionProperty($jobs, 'table'))->setValue($jobs, $table);
        $job = $this->createJob('first', '* * * * *');
        try {
            $c->register($job);
            self::fail('Expected registration to fail');
        } catch (Exception $e) {
            self::assertFalse($c->stop('first'));
        }
        $table->fail = false;
        $c->register($job)->register(new JobPerMin());
        $table->fail = true;
        self::assertFalse($c->resetJobRule('first', '0 * * * *'));
        self::assertSame('* * * * *', $table->rows['first']['jobRule']);
        self::assertFalse($c->stopAll());
        self::assertSame(1, $table->rows['JobPerMin']['isStop']);
        self::assertFalse($c->resumeAll());
        self::assertSame(0, $table->rows['JobPerMin']['isStop']);
    }

    public function testSnapshotsOnlyQueryOwnedIdsAndFollowNewGenerations(): void
    {
        $registry = new class extends ProcessRegistry {
            public array $rows = [];

            public function getProcessInfo(string $processId): ?array
            {
                return $this->rows[$processId] ?? null;
            }

            public function getProcessInfoList(): array
            {
                throw new \LogicException('Unexpected registry scan');
            }
        };
        $first = $this->crontab()->register(new JobPerMin())->register(new PrivilegedProcessIdJob());
        $second = $this->crontab('Other')->register(new JobPerMin());
        self::assertSame([], $first->getProcessInfoList());
        $first->attachRegistry($registry);
        $firstIds = array_keys($registry->getProcessList());
        $second->attachRegistry($registry);
        $pid = 100;
        foreach ($registry->getProcessList() as $id => $process) {
            $registry->rows[$id] = [
                'processId' => $id, 'processName' => $process->getConfig()->getProcessName(),
                'generation' => 1, 'pid' => ++$pid,
            ];
        }
        self::assertSame($firstIds, array_keys($first->getProcessInfoList()));
        self::assertSame(array_slice($registry->rows, 3, null, true), $second->getProcessInfoList());
        $id = $firstIds[0];
        $registry->rows[$id]['generation'] = 2;
        $registry->rows[$id]['pid'] = 200;
        self::assertSame($registry->rows[$id], $first->getProcessInfoList()[$id]);
    }

    public function testWorkerGroupsContainOnlyOwnedJobsAndAreCreatedOnDemand(): void
    {
        $job = $this->createStub(PrivilegeJobInterface::class);
        $job->method('jobName')->willReturn('App\\备份');
        $job->method('crontabRule')->willReturn('* * * * *');
        $config = new Config(['serverName' => 'Only', 'tempDir' => '/tmp']);
        $only = (new Crontab($config))->register($job);
        $registry = new ProcessRegistry();
        $only->attachRegistry($registry);
        $processes = array_values($registry->getProcessList());
        self::assertCount(2, $processes);
        self::assertSame('/tmp/Only.CrontabWorker.App\\备份.sock', $processes[1]->getConfig()->getSocketFile());
        self::assertSame(['App\\备份' => $job], $processes[1]->getConfig()->getArg()['jobs']);

        $mixed = $this->crontab()->register($job)->register(new JobPerMin());
        $mixed->attachRegistry($registry);
        $processes = array_values($registry->getProcessList());
        self::assertCount(5, $processes);
        self::assertSame(['JobPerMin'], array_keys($processes[3]->getConfig()->getArg()['jobs']));
        self::assertSame(['App\\备份' => $job], $processes[4]->getConfig()->getArg()['jobs']);
    }

    public function testSocketConflictIsRejectedBeforePartialRegistration(): void
    {
        $registry = new ProcessRegistry();
        $this->crontab()->register(new JobPerMin())->attachRegistry($registry);
        $before = $registry->getProcessList();
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('socket path already registered');
        try {
            $this->crontab('DEMO')->register(new JobPerMin())->attachRegistry($registry);
        } finally {
            self::assertSame($before, $registry->getProcessList());
        }
    }

    public function testOnlySocketNamesIgnoreAsciiCase(): void
    {
        $normal = $this->crontab()
            ->register($this->createJob('Demo', '* * * * *'))
            ->register($this->createJob('demo', '* * * * *'));
        $normal->attachRegistry(new ProcessRegistry());
        self::assertCount(2, $normal->getJobInfoList());

        $privileged = $this->crontab();
        foreach (['Demo', 'demo'] as $name) {
            $job = $this->createStub(PrivilegeJobInterface::class);
            $job->method('jobName')->willReturn($name);
            $job->method('crontabRule')->willReturn('* * * * *');
            $privileged->register($job);
        }
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('socket path already registered');
        $privileged->attachRegistry(new ProcessRegistry());
    }

    public function testOverlongSocketPathFailsBeforeRegistration(): void
    {
        $registry = new ProcessRegistry();
        $c = new Crontab(new Config(['tempDir' => '/tmp/' . str_repeat('长', 40)]));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('socket path');
        try {
            $c->register(new JobPerMin())->attachRegistry($registry);
        } finally {
            self::assertSame([], $registry->getProcessList());
        }
    }

    public function testManualCallsRequireAttachmentAndPositiveFiniteTimeout(): void
    {
        $c = $this->crontab()->register(new JobPerMin());
        foreach (['dispatch', 'rightNow'] as $method) {
            try {
                $c->$method('JobPerMin');
                self::fail('Expected an attachment error');
            } catch (Exception $error) {
                self::assertStringContainsString('attachRegistry', $error->getMessage());
            }
        }
        $c->attachRegistry(new ProcessRegistry());
        foreach ([0.0, -1.0, INF, NAN] as $timeout) {
            try {
                $c->dispatch('JobPerMin', $timeout);
                self::fail('Expected an invalid timeout error');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('timeout', $error->getMessage());
            }
        }
    }

    private function createJob(string $name, string $rule): JobInterface
    {
        return new class ($name, $rule) implements JobInterface {
            public function __construct(
                private readonly string $name,
                private readonly string $rule
            ) {
            }

            public function jobName(): string
            {
                return $this->name;
            }

            public function crontabRule(): string
            {
                return $this->rule;
            }

            public function run(): string|int|null
            {
                return null;
            }

            public function onException(\Throwable $throwable): void
            {
                throw $throwable;
            }
        };
    }
}
