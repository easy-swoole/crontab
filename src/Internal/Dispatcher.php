<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Internal;

use EasySwoole\Crontab\Protocol\Response;

/** @internal 路由在挂载时确定，所有投递入口共用。 */
final readonly class Dispatcher
{
    /** @param array<array-key, string> $routes */
    public function __construct(private array $routes)
    {
    }

    public function rightNow(string $name, float $timeout): Response
    {
        return UnixClient::request($this->routes[$name], Protocol::COMMAND_EXEC_JOB, $name, $timeout);
    }

    public function dispatch(string $name, float $timeout = 1.0): Response
    {
        return UnixClient::request($this->routes[$name], Protocol::COMMAND_DISPATCH_JOB, $name, $timeout);
    }
}
