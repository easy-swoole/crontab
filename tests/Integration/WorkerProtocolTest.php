<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests\Integration;

use EasySwoole\Crontab\Internal\Protocol;
use EasySwoole\Crontab\Internal\UnixClient;
use EasySwoole\Crontab\Protocol\Response;
use EasySwoole\Crontab\Worker;
use EasySwoole\Process\Socket\UnixProcessConfig;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

final class WorkerProtocolTest extends TestCase
{
    public function testWorkerRejectsInvalidRequestsBeforeExecution(): void
    {
        $cases = [
            'partial' => pack('N', 20) . 'partial',
            'oversized' => pack('N', Protocol::MAX_PACKAGE_SIZE),
            'malformed' => pack('N', 3) . 'bad',
            'unsupported' => Protocol::request(999, 'demo'),
        ];
        $statuses = [];
        Coroutine\run(function () use ($cases, &$statuses): void {
            foreach ($cases as $case => $frame) {
                [$client, $peer] = swoole_coroutine_socketpair(AF_UNIX, SOCK_STREAM, 0);
                $client->sendAll($frame);
                $client->shutdown(STREAM_SHUT_WR);
                (new Worker(new UnixProcessConfig('unused')))->onAccept($peer);
                $length = Protocol::bodyLength($client->recvAll(4, 1));
                $statuses[$case] = Protocol::decodeResponse($client->recvAll($length, 1), 1)->getStatus();
                $client->close();
            }
        });
        self::assertSame([
            'partial' => Response::STATUS_DISPATCH_FAILED,
            'oversized' => Response::STATUS_ILLEGAL_PACKAGE,
            'malformed' => Response::STATUS_ILLEGAL_PACKAGE,
            'unsupported' => Response::STATUS_UNKNOWN_COMMAND,
        ], $statuses);
    }

    public function testDispatchFailureAndUncertainOutcomesAreDistinct(): void
    {
        $path = '/tmp/ct-' . bin2hex(random_bytes(8)) . '.sock';
        $statuses = [];
        $requests = [];
        Coroutine\run(function () use ($path, &$statuses, &$requests): void {
            $statuses['missing'] = UnixClient::request($path, 2, 'demo', 1.0)->getStatus();
            $server = new Socket(AF_UNIX, SOCK_STREAM);
            if (!$server->bind($path) || !$server->listen()) {
                throw new \RuntimeException($server->errMsg);
            }
            try {
                foreach (['closed', 'malformed', 'oversized', 'wrong-mode', 'timeout'] as $case) {
                    Coroutine::create(function () use ($server, $case, &$requests): void {
                        $peer = $server->accept(2);
                        $length = Protocol::bodyLength($peer->recvAll(4, 1));
                        $requests[] = $peer->recvAll($length, 1);
                        $reply = match ($case) {
                            'malformed' => pack('N', 3) . 'bad',
                            'oversized' => pack('N', Protocol::MAX_PACKAGE_SIZE),
                            'wrong-mode' => Protocol::response(new Response(Response::STATUS_OK)),
                            default => null,
                        };
                        if ($reply !== null) {
                            $peer->sendAll($reply);
                        }
                        if ($case === 'timeout') {
                            // 分段都低于 200ms，累计超过请求总预算。
                            $ack = Protocol::response(new Response(Response::STATUS_ACCEPTED));
                            Coroutine::sleep(0.13);
                            $peer->sendAll(substr($ack, 0, 4));
                            Coroutine::sleep(0.13);
                            $peer->sendAll(substr($ack, 4));
                        }
                        $peer->close();
                    });
                    $statuses[$case] = UnixClient::request($path, 2, 'demo', 0.2)->getStatus();
                }
            } finally {
                $server->close();
                unlink($path);
            }
        });
        self::assertSame(array_fill(0, 5, substr(Protocol::request(2, 'demo'), 4)), $requests);
        self::assertSame([
            'missing' => Response::STATUS_DISPATCH_FAILED,
            'closed' => Response::STATUS_RESULT_UNKNOWN,
            'malformed' => Response::STATUS_RESULT_UNKNOWN,
            'oversized' => Response::STATUS_RESULT_UNKNOWN,
            'wrong-mode' => Response::STATUS_RESULT_UNKNOWN,
            'timeout' => Response::STATUS_PACKAGE_READ_TIMEOUT,
        ], $statuses);
    }
}
