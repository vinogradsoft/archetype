<?php
declare(strict_types=1);

namespace Archetype\Database;

use Archetype\Sql\SqlDialect;

/**
 * @internal
 * Experimental internal contract. No BC guarantees until v2.
 */
final class ProviderCapabilities
{
    public const string FEATURE_TRANSACTIONS = 'transactions';
    public const string FEATURE_LOCKS = 'locks';
    public const string FEATURE_UPSERT = 'upsert';
    public const string FEATURE_RETURNING = 'returning';
    public const string FEATURE_LAST_INSERT_ID = 'lastInsertId';
    public const string FEATURE_STREAM = 'stream';
    public const string FEATURE_BULK = 'bulk';

    /** Derived once per client. Generated statements only read it when SQL variants differ. */
    public readonly string $lexerMode;

    public function __construct(
        private readonly bool $transactions,
        private readonly bool $locks,
        private readonly bool $upsert,
        private readonly bool $returning,
        private readonly bool $stream,
        private readonly bool $bulk,
        private readonly bool $lastInsertId,
        public readonly ?SqlDialect $dialect = null,
    ) {
        $this->lexerMode = $dialect?->lexerMode() ?? 'portable';
    }

    public static function allEnabled(): self
    {
        return new self(true, true, true, true, true, true, true);
    }

    public function supports(string $feature): bool
    {
        return match ($feature) {
            self::FEATURE_TRANSACTIONS => $this->transactions,
            self::FEATURE_LOCKS => $this->locks,
            self::FEATURE_UPSERT => $this->upsert,
            self::FEATURE_RETURNING => $this->returning,
            self::FEATURE_LAST_INSERT_ID => $this->lastInsertId,
            self::FEATURE_STREAM => $this->stream,
            self::FEATURE_BULK => $this->bulk,
            default => throw new \InvalidArgumentException("Unknown provider feature '{$feature}'"),
        };
    }

    public function assertFeature(string $feature, ?string $context = null): void
    {
        if ($this->supports($feature)) {
            return;
        }

        $suffix = ($context !== null && $context !== '') ? " ({$context})" : '';
        throw new \RuntimeException("Database client does not support feature '{$feature}'{$suffix}");
    }
}

