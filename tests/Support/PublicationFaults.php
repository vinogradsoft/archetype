<?php
declare(strict_types=1);

namespace Test\Support;

/** Loaded only in an isolated PHPUnit child, before any publisher is used. */
final class PublicationFaults
{
    public static ?\Closure $write = null;
    public static ?\Closure $move = null;
    public static ?\Closure $remove = null;
}

namespace Archetype\Codegen\Output;

use Test\Support\PublicationFaults;

function fwrite($stream, string $contents): int|false
{
    return (PublicationFaults::$write ?? \fwrite(...))($stream, $contents);
}

function rename(string $from, string $to): bool
{
    return (PublicationFaults::$move ?? \rename(...))($from, $to);
}

function unlink(string $path): bool
{
    return (PublicationFaults::$remove ?? \unlink(...))($path);
}
