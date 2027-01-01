<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Internal;

use EasySwoole\Crontab\Protocol\Response;
use Swoole\Coroutine\Socket;

/** @internal 每次请求使用独立连接，所有 I/O 共用单调时钟截止时间。 */
final class UnixClient
{
    public static function request(string $path, int $command, string $name, float $timeout): Response
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('timeout must be finite and positive');
        }
        $deadline = hrtime(true) / 1e9 + $timeout;
        $packet = Protocol::request($command, $name);
        $socket = new Socket(AF_UNIX, SOCK_STREAM);
        $sent = false;
        try {
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0 || !$socket->connect($path, 0, $remaining)) {
                return new Response(Response::STATUS_DISPATCH_FAILED, msg: 'cannot connect to crontab worker');
            }
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0 || $socket->sendAll($packet, $remaining) !== strlen($packet)) {
                return new Response(Response::STATUS_DISPATCH_FAILED, msg: 'incomplete crontab request');
            }
            $sent = true;
            $header = self::read($socket, 4, $deadline);
            if ($header === null) {
                return self::readFailure($socket, $deadline);
            }
            $length = Protocol::bodyLength($header);
            if ($length === null) {
                return new Response(Response::STATUS_RESULT_UNKNOWN, msg: 'invalid worker response length');
            }
            $body = self::read($socket, $length, $deadline);
            if ($body === null) {
                return self::readFailure($socket, $deadline);
            }
            $response = Protocol::decodeResponse($body, $command);
            if (hrtime(true) / 1e9 >= $deadline) {
                return new Response(Response::STATUS_PACKAGE_READ_TIMEOUT);
            }
            return $response ?? new Response(Response::STATUS_RESULT_UNKNOWN, msg: 'invalid worker response');
        } catch (\Swoole\Exception $e) {
            return new Response($sent ? Response::STATUS_RESULT_UNKNOWN : Response::STATUS_DISPATCH_FAILED, msg: $e->getMessage());
        } finally {
            $socket->close();
        }
    }

    private static function read(Socket $socket, int $length, float $deadline): ?string
    {
        $data = '';
        while (strlen($data) < $length) {
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0) {
                return null;
            }
            $part = $socket->recv(min(65536, $length - strlen($data)), $remaining);
            if ($part === false || $part === '') {
                return null;
            }
            $data .= $part;
        }
        return $data;
    }

    private static function readFailure(Socket $socket, float $deadline): Response
    {
        $timeout = hrtime(true) / 1e9 >= $deadline || $socket->errCode === SOCKET_ETIMEDOUT;
        return new Response($timeout ? Response::STATUS_PACKAGE_READ_TIMEOUT : Response::STATUS_RESULT_UNKNOWN);
    }
}
