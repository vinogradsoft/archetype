<?php
declare(strict_types=1);

namespace Test\Support;

/** Loaded only in an isolated PHPUnit child, before any publisher is used. */
final class PublicationFaults
{
    public static ?\Closure $mkdir = null;
    public static ?\Closure $rmdir = null;
    public static ?\Closure $write = null;
    public static ?\Closure $closed = null;
    public static ?\Closure $move = null;
    public static ?\Closure $remove = null;
}

namespace Archetype\Codegen\Output;

use Test\Support\PublicationFaults;

function mkdir(string $path, int $mode, bool $recursive = false): bool
{
    return (PublicationFaults::$mkdir ?? \mkdir(...))($path, $mode, $recursive);
}

function rmdir(string $path): bool
{
    return (PublicationFaults::$rmdir ?? \rmdir(...))($path);
}

function fwrite($stream, string $contents): int|false
{
    return (PublicationFaults::$write ?? \fwrite(...))($stream, $contents);
}

function fclose($stream): bool
{
    $path = stream_get_meta_data($stream)['uri'];
    $closed = \fclose($stream);
    if ($closed && PublicationFaults::$closed !== null) {
        (PublicationFaults::$closed)($path);
    }
    return $closed;
}

function rename(string $from, string $to): bool
{
    return (PublicationFaults::$move ?? \rename(...))($from, $to);
}

function unlink(string $path): bool
{
    return (PublicationFaults::$remove ?? \unlink(...))($path);
}
