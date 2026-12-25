<?php
declare(strict_types=1);

namespace Test\Support;

/** Loaded in an isolated test process. The hook, path and signature are real. */
final class HookMetadata
{
    public static ?int $effectiveUid;
    public static int|false|null $owner;
    public static int|false|null $permissions;
}

namespace Archetype\Tool;

use Test\Support\HookMetadata;

function function_exists(string $name): bool
{
    return match ($name) {
        'posix_geteuid' => HookMetadata::$effectiveUid !== null,
        'fileowner' => HookMetadata::$owner !== null,
        'fileperms' => HookMetadata::$permissions !== null,
        default => \function_exists($name),
    };
}

function posix_geteuid(): int
{
    return HookMetadata::$effectiveUid;
}

function fileowner(string $path): int|false
{
    return HookMetadata::$owner;
}

function fileperms(string $path): int|false
{
    return HookMetadata::$permissions;
}
