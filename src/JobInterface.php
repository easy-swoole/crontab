<?php

declare(strict_types=1);

namespace EasySwoole\Crontab;

interface JobInterface
{
    public function jobName(): string;

    public function crontabRule(): string;

    public function run(): string|int|null;

    public function onException(\Throwable $throwable): void;
}
