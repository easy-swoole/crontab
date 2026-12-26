<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests\Jobs;

use EasySwoole\Crontab\PrivilegeJobInterface;

final class PrivilegedProcessIdJob implements PrivilegeJobInterface
{
    public function jobName(): string
    {
        return 'PrivilegedProcessIdJob';
    }

    public function crontabRule(): string
    {
        return '* * * * *';
    }

    public function run(): int
    {
        return getmypid();
    }

    public function onException(\Throwable $throwable): void
    {
        throw $throwable;
    }
}
