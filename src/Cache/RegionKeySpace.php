<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class RegionKeySpace
{
    private string $token;

    public function __construct(
        private readonly string $kind,
        private readonly string $regionName,
        private readonly string $namespace = 'archetype:l2'
    ) {
        $kind = trim($this->kind);
        if ($kind === '') {
            throw new \RuntimeException('Region kind must not be empty.');
        }

        $regionName = trim($this->regionName);
        if ($regionName === '') {
            throw new \RuntimeException('Region name must not be empty.');
        }

        $namespace = trim($this->namespace);
        if ($namespace === '') {
            throw new \RuntimeException('Region namespace must not be empty.');
        }

        $this->token = sha1($namespace . "\0" . $kind . "\0" . $regionName);
    }

    /** A metadata eviction must never bring an older generation of entries back into use. */
    public static function newVersion(): string
    {
        return bin2hex(random_bytes(16));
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
