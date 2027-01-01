<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests\Protocol;

use EasySwoole\Crontab\Protocol\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testResponseIsImmutableAndHelpersDistinguishOutcomes(): void
    {
        $ok = new Response(Response::STATUS_OK, 0, 'done');
        self::assertTrue((new \ReflectionClass($ok))->isReadOnly());
        self::assertSame(0, $ok->getResult());
        self::assertSame('done', $ok->getMsg());
        self::assertTrue($ok->isSuccess());
        self::assertFalse($ok->isAccepted());
        $ack = new Response(Response::STATUS_ACCEPTED);
        self::assertTrue($ack->isAccepted());
        self::assertFalse($ack->isSuccess());
        self::assertFalse($ack->isUnknown());
        foreach ([0, 1, 101, 102, 103, 104, 201, 301, 302, 303, 304] as $code) {
            self::assertNotSame('', Response::getReasonPhrase($code));
            self::assertSame(in_array($code, [101, 104], true), (new Response($code))->isUnknown());
        }
        self::assertSame('', Response::getReasonPhrase(PHP_INT_MAX));
    }
}
