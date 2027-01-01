<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests;

use DateTimeImmutable;
use EasySwoole\Crontab\Internal\JobTable;
use PHPUnit\Framework\TestCase;

final class SchedulerTest extends TestCase
{
    public function testRuleSnapshotOnlyContainsActiveJobsAndCanBeRechecked(): void
    {
        $table = new JobTable();
        $table->register('demo', '* * * * *');
        $table->register('other', '1 2 * * *');
        $table->setStopped('other', true);
        $rules = $table->activeRules();
        self::assertSame(['demo' => '* * * * *'], $rules);
        $table->setStopped('demo', true);
        self::assertFalse($table->isActive('demo', $rules['demo']));
        self::assertNull($table->get('demo')['nextRunTime']);
        $table->setStopped('demo', false);
        self::assertTrue($table->isActive('demo', $rules['demo']));
        $table->resetRule('demo', '5 * * * *');
        self::assertFalse($table->isActive('demo', $rules['demo']));
        $next = new DateTimeImmutable('@' . $table->get('demo')['nextRunTime']);
        self::assertSame('05', $next->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('i'));
    }
}
