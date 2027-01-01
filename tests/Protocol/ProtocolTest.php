<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests\Protocol;

use EasySwoole\Crontab\Internal\Protocol;
use EasySwoole\Crontab\Protocol\Response;
use PHPUnit\Framework\TestCase;

final class ProtocolTest extends TestCase
{
    public function testFramesCarryJsonAndPreserveResultTypes(): void
    {
        $packet = Protocol::request(Protocol::COMMAND_EXEC_JOB, '任务');
        self::assertSame(strlen($packet) - 4, Protocol::bodyLength(substr($packet, 0, 4)));
        self::assertSame(['command' => 1, 'jobName' => '任务'], Protocol::decodeRequest(substr($packet, 4)));
        foreach ([0, '', '0', null, PHP_INT_MAX, '中文', "a\0b"] as $value) {
            $response = $this->roundTrip($value);
            self::assertTrue($response->isSuccess());
            self::assertSame($value, $response->getResult());
        }
    }

    public function testInvalidJsonAndUnexpectedResponseTypesAreRejected(): void
    {
        foreach (['null', '[]', '{', '{"command":1,"jobName":[]}', '{"command":"1","jobName":"x"}'] as $body) {
            self::assertNull(Protocol::decodeRequest($body));
        }
        foreach (['{}', 'false', 'broken', '{"status":0}', '{"status":0,"result":false,"msg":null}',
            '{"status":1,"result":null,"msg":null}', '{"status":555,"result":null,"msg":null}'] as $body) {
            self::assertNull(Protocol::decodeResponse($body, Protocol::COMMAND_EXEC_JOB));
        }
        self::assertNull(Protocol::decodeResponse('{"status":0,"result":null,"msg":null}', Protocol::COMMAND_DISPATCH_JOB));
    }

    public function testLimitIncludesHeaderAndEscapedJson(): void
    {
        self::assertSame(2097152, Protocol::MAX_PACKAGE_SIZE);
        self::assertNull(Protocol::bodyLength('a'));
        self::assertNull(Protocol::bodyLength(pack('N', 0)));
        self::assertNull(Protocol::bodyLength(pack('N', Protocol::MAX_PACKAGE_SIZE - 3)));
        $overhead = strlen(Protocol::response(new Response(0, '')));
        $max = str_repeat('x', Protocol::MAX_PACKAGE_SIZE - $overhead);
        self::assertSame($max, $this->roundTrip($max)->getResult());
        self::assertSame(Response::STATUS_RESULT_TOO_LARGE, $this->roundTrip($max . 'x')->getStatus());
        self::assertSame(Response::STATUS_RESULT_TOO_LARGE, $this->roundTrip(str_repeat("\0", 400000))->getStatus());
        self::assertSame(Response::STATUS_RESULT_ENCODE_ERROR, $this->roundTrip("\xff")->getStatus());
        $this->expectException(\LengthException::class);
        Protocol::request(1, str_repeat('a', Protocol::MAX_PACKAGE_SIZE));
    }

    private function roundTrip(string|int|null $value): Response
    {
        $packet = Protocol::response(new Response(Response::STATUS_OK, $value));
        self::assertSame(strlen($packet) - 4, Protocol::bodyLength(substr($packet, 0, 4)));
        return Protocol::decodeResponse(substr($packet, 4), Protocol::COMMAND_EXEC_JOB);
    }
}
