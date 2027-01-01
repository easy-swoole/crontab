<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests\Integration;

use EasySwoole\Crontab\Config;
use EasySwoole\Crontab\Crontab;
use EasySwoole\Crontab\Tests\Jobs\JobPerMin;
use EasySwoole\Process\ProcessRegistry;
use PHPUnit\Framework\TestCase;
use Swoole\Process;

final class SchedulerRestartTest extends TestCase
{
    public function testSchedulerReplacementPreservesJobStateAndUpdatesOnlyItsOwnPid(): void
    {
        $c = (new Crontab(new Config(['tempDir' => '/tmp'])))->register(new JobPerMin());
        $registry = new ProcessRegistry();
        $c->attachRegistry($registry);
        $scheduler = array_values($registry->getProcessList())[0];
        $id = $scheduler->getConfig()->getProcessId();
        $process = $scheduler->getSwooleProcess();
        self::assertSame([], $c->getProcessInfoList());

        $c->stopAll();
        $c->resetJobRule('JobPerMin', '15 3 * * *');
        $table = $scheduler->getConfig()->getArg()['jobTable'];
        $table->recordStart('JobPerMin');
        $table->recordError('JobPerMin', 'early failure');
        $before = $c->getJobInfo('JobPerMin');
        self::assertTrue($before['isStop']);
        self::assertNull($before['nextRunTime']);
        self::assertSame(1, $before['runTimes']);
        self::assertSame('early failure', $before['lastError']);
        foreach ([1, 2] as $generation) {
            $pid = $process->start();
            self::assertIsInt($pid);
            try {
                $deadline = microtime(true) + 3;
                do {
                    usleep(10000);
                    $snapshot = $c->getProcessInfoList();
                    $info = $snapshot[$id] ?? [];
                } while ((($info['pid'] ?? null) !== $pid || ($info['lastHeartbeatAt'] ?? 0) <= ($info['registeredAt'] ?? 0))
                    && microtime(true) < $deadline);
                self::assertSame([$id], array_keys($snapshot));
                self::assertSame($pid, $info['pid']);
                self::assertSame($generation, $info['generation']);
                self::assertNull($info['shutdownAt']);
                self::assertSame($before, $c->getJobInfo('JobPerMin'));
            } finally {
                Process::kill($pid, SIGTERM);
                Process::wait();
            }
            self::assertNotNull($c->getProcessInfoList()[$id]['shutdownAt']);
        }
        self::assertTrue($c->resumeAll());
        self::assertSame('15 3 * * *', $c->getJobInfo('JobPerMin')['jobRule']);
        self::assertGreaterThan(time(), $c->getJobInfo('JobPerMin')['nextRunTime']);
    }
}
