<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests;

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
    public static function invalidPrivilegedJobNames(): iterable
    {
        foreach (['', '../task', 'path/task', 'path\\task', "task\0name", "task\n", 'task name', 'task.name', 'normal'] as $name) {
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
        $this->expectExceptionMessage('privileged job name');

        (new Crontab())->register($job);
    }

    public function testValidPrivilegedJobNameCanBeRegistered(): void
    {
        $job = $this->createMock(PrivilegeJobInterface::class);
        $job->method('jobName')->willReturn('Task_01-backup');
        $job->method('crontabRule')->willReturn('* * * * *');
        $crontab = new Crontab();

        self::assertSame($crontab, $crontab->register($job));
    }

    public function testNormalJobNameIsNotRestrictedToSocketSafeCharacters(): void
    {
        $crontab = new Crontab();

        self::assertSame($crontab, $crontab->register($this->createJob('App\\Jobs\\Backup', '* * * * *')));
    }

    public function testJobCanBeRegistered(): void
    {
        $crontab = new Crontab();

        self::assertSame($crontab, $crontab->register(new JobPerMin()));
    }

    public function testDuplicateJobIsRejected(): void
    {
        $crontab = new Crontab();
        $crontab->register(new JobPerMin());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('JobPerMin hash been register');

        $crontab->register(new JobPerMin());
    }

    public function testInvalidCronRuleIsRejected(): void
    {
        $crontab = new Crontab();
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
        $crontab = new Crontab();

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
        $crontab = new Crontab();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab job name length cannot exceed 63 bytes');

        $crontab->register($job);
    }

    public function testJobCanBeStoppedResumedAndReset(): void
    {
        $crontab = new Crontab();
        $crontab->register(new JobPerMin());

        self::assertTrue($crontab->stop('JobPerMin'));
        self::assertSame(1, $crontab->schedulerTable()->get('JobPerMin', 'isStop'));

        self::assertTrue($crontab->resume('JobPerMin'));
        self::assertSame(0, $crontab->schedulerTable()->get('JobPerMin', 'isStop'));

        self::assertTrue($crontab->resetJobRule('JobPerMin', '*/5 * * * *'));
        self::assertSame('*/5 * * * *', $crontab->schedulerTable()->get('JobPerMin', 'taskRule'));
        self::assertSame(1, $crontab->schedulerTable()->get('JobPerMin', 'needRestJobTimer'));
    }

    public function testOperationsOnUnknownJobReturnFalse(): void
    {
        $crontab = new Crontab();

        self::assertFalse($crontab->stop('missing'));
        self::assertFalse($crontab->resume('missing'));
        self::assertFalse($crontab->resetJobRule('missing', '* * * * *'));
    }

    public function testResetRejectsInvalidCronRule(): void
    {
        $crontab = new Crontab();
        $crontab->register(new JobPerMin());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab rule for JobPerMin is invalid');

        $crontab->resetJobRule('JobPerMin', 'invalid');
    }

    public function testRightNowRejectsUnknownJobBeforeOpeningSocket(): void
    {
        $crontab = new Crontab();

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('crontab job missing not exist');

        $crontab->rightNow('missing');
    }

    public function testProcessesAreRegisteredInCallerRegistry(): void
    {
        $registry = new ProcessRegistry();
        $crontab = new Crontab();
        $crontab->register(new JobPerMin());
        $crontab->register(new PrivilegedProcessIdJob());

        $crontab->attachRegistry($registry);

        $processes = array_values($registry->getProcessList());
        self::assertCount(3, $processes);
        self::assertInstanceOf(Scheduler::class, $processes[0]);
        self::assertInstanceOf(Worker::class, $processes[1]);
        self::assertInstanceOf(Worker::class, $processes[2]);
        self::assertFalse($crontab->schedulerTable()->get('JobPerMin'));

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
        $crontab = new Crontab();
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
        $crontab = new Crontab();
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
        $crontab = new Crontab();
        $crontab->register(new JobPerMin());
        $crontab->register(new PrivilegedProcessIdJob());

        try {
            $crontab->attachRegistry($registry);
            self::fail('The third registration must fail.');
        } catch (\RuntimeException $exception) {
            self::assertSame('registration failed', $exception->getMessage());
        }
        self::assertCount(2, $registry->getProcessList());

        $replacement = new ProcessRegistry();
        $crontab->attachRegistry($replacement);
        self::assertCount(3, $replacement->getProcessList());
    }

    public function testEmptyCrontabDoesNotRegisterProcesses(): void
    {
        $registry = new ProcessRegistry();
        $crontab = new Crontab();

        $crontab->attachRegistry($registry);
        self::assertSame([], $registry->getProcessList());

        $crontab->register(new JobPerMin());
        $crontab->attachRegistry($registry);
        self::assertCount(2, $registry->getProcessList());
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

            public function run(): mixed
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
