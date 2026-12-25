<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class RegionKeySpace
{
    /** @internal Number of random bytes before hexadecimal encoding. */
    public const int VERSION_BYTES = 16;

    private string $token;

    public function __construct(string $kind, string $regionName, string $namespace)
    {
        $kind = trim($kind);
        if ($kind === '') {
            throw new \RuntimeException('Region kind must not be empty.');
        }

        $regionName = self::requireName($regionName);
        $namespace = self::requireNamespace($namespace);

        // Entity entries now carry their source projection and use disjoint scalar and tuple IDs.
        $version = $kind === 'entity' ? "v2\0" : '';
        $this->token = sha1($version . $namespace . "\0" . $kind . "\0" . $regionName);
    }

    /** @internal Use the same scope for entries, locks and query revisions. */
    public static function requireNamespace(string $namespace): string
    {
        $namespace = trim($namespace);
        if ($namespace === '') {
            throw new \InvalidArgumentException('An explicit non-empty cache namespace is required for shared storage.');
        }
        return $namespace;
    }

    /** @internal Empty entries in a mapper's list do not declare a region. */
    public static function declaredName(string $name): ?string
    {
        $name = trim($name);
        return $name === '' ? null : $name;
    }

    /** @internal Configuration, keys and individual events require a region. */
    public static function requireName(string $name): string
    {
        return self::declaredName($name) ?? throw new \RuntimeException('Region name must not be empty.');
    }

    /** A metadata eviction must never bring an older generation of entries back into use. */
    public static function newVersion(): string
    {
        return bin2hex(random_bytes(self::VERSION_BYTES));
    }

    public function versionKey(): string
    {
        return 'ar:l2:v2:' . $this->token;
    }

    public function entryPrefix(): string
    {
        return 'ar:l2:e:' . $this->token . ':';
    }

    public function entryKey(string $version, string $logicalKey): string
    {
        return $this->entryPrefix() . $version . ':' . sha1($logicalKey);
    }

    public function lockPrefix(): string
    {
        return 'ar:l2:l:' . $this->token . ':';
    }

    public function lockKey(string $version, string $logicalKey): string
    {
        return $this->lockPrefix() . $version . ':' . sha1($logicalKey);
    }
}
