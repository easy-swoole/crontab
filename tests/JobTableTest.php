<?php

declare(strict_types=1);

namespace EasySwoole\Crontab\Tests;

use EasySwoole\Crontab\Internal\JobTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JobTableTest extends TestCase
{
    public static function messages(): iterable
    {
        yield 'short' => ['报错', '报错'];
        yield 'ASCII overflow' => [str_repeat('a', 1025), str_repeat('a', 1024)];
        yield 'invalid bytes' => ["bad\xffdata", "bad\u{FFFD}data"];
        yield 'three bytes left' => [str_repeat('a', 1021) . '😀', str_repeat('a', 1021)];
        yield 'cut four-byte character' => [str_repeat('a', 1022) . '😀', str_repeat('a', 1022)];
        $exact = str_repeat('错', 340) . '😀';
        yield 'exact boundary' => [$exact, $exact];
        yield 'replacement expands' => [str_repeat("\xff", 1024), str_repeat("\u{FFFD}", 341)];
    }

    #[DataProvider('messages')]
    public function testErrorSummaryIsJsonSafe(string $message, string $expected): void
    {
        $table = new JobTable();
        $table->register('demo', '* * * * *');
        $table->recordError('demo', $message);
        $summary = $table->get('demo')['lastError'];
        self::assertSame($expected, $summary);
        self::assertLessThanOrEqual(1024, strlen($summary));
        self::assertIsString(json_encode($summary, JSON_THROW_ON_ERROR));
    }
}
