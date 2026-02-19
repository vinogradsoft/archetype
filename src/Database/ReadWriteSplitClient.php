<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * @phpstan-import-type DbBindValues from Client
 * @phpstan-import-type DbRows from Client
 * @phpstan-import-type DbRow from Client
 * @phpstan-import-type DbInsertResult from Client
 * @phpstan-import-type DbAffectResult from Client
 */
final class ReadWriteSplitClient implements Client, ReturningCapabilityProvider, ProviderCapabilitiesProvider
{
    /** @var \Closure():int */
    private \Closure $clock;
    private int $stickyForNs;
    private ?int $stickyUntilNs = null;

    public function __construct(
        private readonly Client $primary,
        private readonly ?Client $replica = null,
        float $stickySeconds = 1.0,
        ?callable $clock = null
    ) {
        $this->stickyForNs = max(0, (int)round($stickySeconds * 1_000_000_000));
        $this->clock = $clock instanceof \Closure ? $clock : \Closure::fromCallable($clock ?? static fn (): int => hrtime(true));
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbRows
     */
    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        return $this->readClient()->select($query, $bindValues);
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return iterable<int, DbRow>
     */
    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null): iterable
    {
        return $this->readClient()->selectStream($query, $bindValues);
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbInsertResult
     */
    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        try {
            return $this->primary->insert($query, $bindValues);
        } finally {
            $this->markWrite();
        }
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        try {
            return $this->primary->update($query, $bindValues);
        } finally {
            $this->markWrite();
        }
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        try {
            return $this->primary->delete($query, $bindValues);
        } finally {
            $this->markWrite();
        }
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->primary->getTransactionManager();
    }

    /**
     * @return array{
     *   status:string,
     *   mode:string,
     *   strict:bool,
     *   driver:?string,
     *   detail?:string
     * }
     */
    #[\Override]
    public function returningCapability(): array
    {
        if ($this->primary instanceof ReturningCapabilityProvider) {
            return $this->primary->returningCapability();
        }

        return [
            'status' => 'unknown',
            'mode' => 'auto',
            'strict' => false,
            'driver' => null,
            'detail' => 'primary client does not expose returning capability',
        ];
    }

    #[\Override]
    public function providerCapabilities(): ProviderCapabilities
    {
        if (!$this->primary instanceof ProviderCapabilitiesProvider) {
            return ProviderCapabilities::allEnabled();
        }

        $primary = $this->primary->providerCapabilities();
        $stream = $primary->supports(ProviderCapabilities::FEATURE_STREAM);
        if ($this->replica instanceof ProviderCapabilitiesProvider) {
            $stream = $stream && $this->replica->providerCapabilities()->supports(ProviderCapabilities::FEATURE_STREAM);
        }

        return new ProviderCapabilities(
            transactions: $primary->supports(ProviderCapabilities::FEATURE_TRANSACTIONS),
            locks: $primary->supports(ProviderCapabilities::FEATURE_LOCKS),
            upsert: $primary->supports(ProviderCapabilities::FEATURE_UPSERT),
            returning: $primary->supports(ProviderCapabilities::FEATURE_RETURNING),
            stream: $stream,
            bulk: $primary->supports(ProviderCapabilities::FEATURE_BULK)
        );
    }

    private function readClient(): Client
    {
        if ($this->shouldReadFromPrimary()) {
            return $this->primary;
        }

        return $this->replica ?? $this->primary;
    }

    private function shouldReadFromPrimary(): bool
    {
        if ($this->replica === null) {
            return true;
        }

        if ($this->primary->getTransactionManager()->getLevel() > 0) {
            return true;
        }

        if ($this->stickyUntilNs === null) {
            return false;
        }

        return ($this->clock)() < $this->stickyUntilNs;
    }

    private function markWrite(): void
    {
        if ($this->stickyForNs <= 0) {
            return;
        }
        $this->stickyUntilNs = ($this->clock)() + $this->stickyForNs;
    }
}
