<?php
declare(strict_types=1);

namespace Archetype\Database;

/** @internal Build a PDO client from one provider's configuration on first resolution. */
final readonly class PdoClientFactory
{
    public const string PGSQL = 'pdo_pg';
    public const string MYSQL = 'pdo_my';
    private const int DEFAULT_STATEMENT_CACHE_SIZE = 128;

    /** @param class-string<AbstractPdoDatabaseAccess> $accessClass */
    public function __construct(private string $accessClass) {}

    /** @param array<string, mixed> $params */
    public function create(string $name, array $params): PdoClient
    {
        $logger = $params['logger'] ?? null;
        if ($logger !== null && !is_callable($logger)) {
            throw new \RuntimeException("Invalid PDO logger for '{$name}': expected callable.");
        }
        $cacheSize = $this->resolveStatementCacheSize($params);
        $returningMode = $this->resolveReturningMode($params);
        $strictCapabilities = $this->resolveStrictCapabilities($params);
        $access = new ($this->accessClass)($params);
        return new PdoClient($access, $logger, $cacheSize, $returningMode, $strictCapabilities);
    }

    /**
     * @param array<string,mixed> $params
     */
    private function resolveStatementCacheSize(array $params): int
    {
        $size = $params['statement_cache_size'] ?? null;
        if (is_int($size)) {
            return max(0, $size);
        }
        if (is_string($size) && $size !== '') {
            $raw = trim($size);
            if ($raw === '') {
                return self::DEFAULT_STATEMENT_CACHE_SIZE;
            }
            if (preg_match('/^-?\d+$/', $raw) !== 1) {
                throw new \RuntimeException("Invalid statement_cache_size '{$size}'. Expected integer >= 0.");
            }
            return max(0, (int)$raw);
        }
        $enabled = $params['statement_cache'] ?? null;
        if (is_bool($enabled)) {
            return $enabled ? self::DEFAULT_STATEMENT_CACHE_SIZE : 0;
        }
        if (is_string($enabled)) {
            $flag = strtolower(trim($enabled));
            if (in_array($flag, ['1', 'true', 'yes', 'on'], true)) {
                return self::DEFAULT_STATEMENT_CACHE_SIZE;
            }
            if (in_array($flag, ['0', 'false', 'no', 'off'], true)) {
                return 0;
            }
        }
        return self::DEFAULT_STATEMENT_CACHE_SIZE;
    }

    /**
     * @param array<string,mixed> $params
     */
    private function resolveReturningMode(array $params): string
    {
        $raw = $params['returning_mode'] ?? $params['returningMode'] ?? 'auto';
        if (!is_string($raw)) {
            return 'auto';
        }
        $mode = strtolower(trim($raw));
        if (in_array($mode, ['off', 'auto', 'on'], true)) {
            return $mode;
        }
        throw new \RuntimeException("Invalid returning_mode '{$raw}'. Allowed values: off, auto, on.");
    }

    /**
     * @param array<string,mixed> $params
     */
    private function resolveStrictCapabilities(array $params): bool
    {
        $raw = $params['strict_capabilities'] ?? $params['strictCapabilities'] ?? true;
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $flag = strtolower(trim($raw));
            if (in_array($flag, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($flag, ['0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }
        return (bool)$raw;
    }
}
