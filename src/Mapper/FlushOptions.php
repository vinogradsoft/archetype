<?php
declare(strict_types=1);

namespace Archetype\Mapper;

final class FlushOptions
{
    public const TRANSACTION_PER_FLUSH = 'per_flush';
    public const TRANSACTION_JOIN_EXISTING = 'join_existing';
    public const TRANSACTION_NONE = 'no_transaction';

    private string $transactionScope;
    private bool $fastSingleStatement;

    private function __construct(string $transactionScope, bool $fastSingleStatement = false)
    {
        if (!in_array($transactionScope, [
            self::TRANSACTION_PER_FLUSH,
            self::TRANSACTION_JOIN_EXISTING,
            self::TRANSACTION_NONE,
        ], true)) {
            throw new \InvalidArgumentException("Invalid transaction scope: {$transactionScope}");
        }
        $this->transactionScope = $transactionScope;
        $this->fastSingleStatement = $fastSingleStatement;
    }

    public static function perFlush(): self
    {
        return new self(self::TRANSACTION_PER_FLUSH);
    }

    public static function joinExisting(): self
    {
        return new self(self::TRANSACTION_JOIN_EXISTING);
    }

    public static function withoutTransaction(): self
    {
        return new self(self::TRANSACTION_NONE);
    }

    /**
     */
    public static function fastSingleStatement(): self
    {
        return new self(self::TRANSACTION_PER_FLUSH, true);
    }

    public function transactionScope(): string
    {
        return $this->transactionScope;
    }

    public function fastSingleStatementEnabled(): bool
    {
        return $this->fastSingleStatement;
    }
}
