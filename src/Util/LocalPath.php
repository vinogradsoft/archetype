<?php
declare(strict_types=1);

namespace Archetype\Util;

/** @internal Check caller-supplied names before PHP can dispatch to a stream wrapper. */
final class LocalPath
{
    private const string DRIVE_ROOT = '~^[A-Za-z]:[/\\\\](?![/\\\\])~';

    public static function isLocal(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || strspn($path, '/\\') >= 2) {
            return false;
        }
        // Allow drive-absolute paths, but neither network shares nor drive-relative paths.
        if (preg_match(self::DRIVE_ROOT, $path) === 1) {
            return true;
        }
        return preg_match('~^[A-Za-z0-9+.-]+:~', $path) === 0;
    }

    public static function resolve(string $path): string|false
    {
        if (!self::isLocal($path)) {
            return false;
        }
        $real = realpath($path);
        return $real !== false && self::isLocal($real) ? $real : false;
    }

    /** Keep the final directory entry visible to lstat/is_link without resolving links. */
    public static function directoryEntry(string $directory): string
    {
        $root = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $directory), DIRECTORY_SEPARATOR);
        while (str_ends_with($root, DIRECTORY_SEPARATOR . '.')) {
            $root = rtrim(dirname($root), DIRECTORY_SEPARATOR);
        }
        return $root;
    }

    public static function isRelative(string $path): bool
    {
        return self::isLocal($path) && !str_contains('/\\', $path[0]) && ($path[1] ?? null) !== ':';
    }

    /** Independent of the working directory and current drive on this host. */
    public static function isAbsolute(string $path): bool
    {
        return self::isLocal($path) && (DIRECTORY_SEPARATOR === '/'
            ? $path[0] === '/'
            : preg_match(self::DRIVE_ROOT, $path) === 1);
    }

    /** Both paths must have been canonicalized by the caller. */
    public static function contains(string $root, string $path): bool
    {
        // Do not fold case. A filesystem can distinguish sibling directories by case alone.
        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($path . DIRECTORY_SEPARATOR, $prefix);
    }

    /** @param int<0, max>|null $length */
    public static function read(string $path, ?int $length = null): string|false
    {
        $file = self::resolve($path);
        if ($file === false || !is_file($file)) {
            return false;
        }
        return @file_get_contents($file, length: $length);
    }
}
