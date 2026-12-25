<?php
declare(strict_types=1);

namespace Test\Support;

/** Loaded only in the XML input tests, in a separate PHP process. */
final class XmlReadFaults
{
    public static ?\Closure $open = null;
    public static ?array $statCache = null;
    public static ?\Closure $pathStat = null;
    public static ?\Closure $stat = null;
    public static ?\Closure $read = null;
    public static ?\Closure $hash = null;
}

namespace Archetype\Codegen\Parser;

use Test\Support\XmlReadFaults;

function fopen(string $path, string $mode)
{
    return (XmlReadFaults::$open ?? \fopen(...))($path, $mode);
}

function fstat($stream): array|false
{
    return (XmlReadFaults::$stat ?? \fstat(...))($stream);
}

function stat(string $path): array|false
{
    if (XmlReadFaults::$statCache !== null) {
        return XmlReadFaults::$statCache[$path] ??= \stat($path);
    }
    return (XmlReadFaults::$pathStat ?? \stat(...))($path);
}

function clearstatcache(bool $clearRealpathCache, string $filename): void
{
    unset(XmlReadFaults::$statCache[$filename]);
    \clearstatcache($clearRealpathCache, $filename);
}

function stream_get_contents($stream, int $length): string|false
{
    return (XmlReadFaults::$read ?? \stream_get_contents(...))($stream, $length);
}

function hash_update_stream(\HashContext $hash, $stream, int $length): int
{
    return (XmlReadFaults::$hash ?? \hash_update_stream(...))($hash, $stream, $length);
}
