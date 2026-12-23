<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\ConsoleText;
use Archetype\Util\SingleLine;
use PHPUnit\Framework\TestCase;

/** @group security */
final class ConsoleTextTest extends TestCase
{
    public function testControlsNeverStartAnotherReportField(): void
    {
        $prefix = 'Прогноз 🍃 <info> App\Weather';
        $value = $prefix . "\r\n\0\t\x0B\x1B\x7F\u{0085}\u{061C}\u{200F}\u{2029}\u{2068}\u{2069}";
        $suffix = '\0\t\x0B\x1B\x7F\u0085\u061c\u200f\u2029\u2068\u2069';
        self::assertSame($prefix . '\r\n' . $suffix, ConsoleText::line($value));
        self::assertSame($prefix . "\n    " . $suffix, ConsoleText::sql($value, '    '));
        self::assertSame("a\\rb\n  c\n  d", ConsoleText::sql("a\rb\nc\r\nd", '  '));
        self::assertSame('a\nb', ConsoleText::message("  a\nb  "));
    }

    public function testLocalFileNamesCanContainInvalidUtf8(): void
    {
        $display = ConsoleText::line("file-\xff\n\x1b\x80.xml");
        self::assertSame('file-\377\n\033\200.xml', $display);
    }

    public function testTruncationPreservesUtf8BoundariesAndTheByteBudgetAfterEscaping(): void
    {
        self::assertSame('...', SingleLine::truncate('🌦', 0));
        self::assertSame('...', SingleLine::truncate('🌦', 3));
        self::assertSame('🌦', SingleLine::truncate('🌦', 4));
        self::assertSame('🌦...', SingleLine::truncate('🌦Ӂ', 5));
        self::assertSame('晴...', SingleLine::truncate('晴', 3, true));
        self::assertSame("\x80...", SingleLine::truncate("\x80\x80", 1));
        self::assertSame('a\t' . str_repeat('x', 4093) . '...', ConsoleText::message("a\t" . str_repeat('x', 4094)));
    }
}
