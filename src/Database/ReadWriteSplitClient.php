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
    /** @var \WeakReference<\Closure>|null */
    private ?\WeakReference $pendingCommit = null;

    public function __construct(
        private readonly Client $primary,
        private readonly ?Client $replica = null,
        float $stickySeconds = 1.0,
        ?callable $clock = null
    ) {
        $this->stickyForNs = $replica === null ? 0 : max(0, (int)round($stickySeconds * 1_000_000_000));
        $this->clock = $clock instanceof \Closure ? $clock : \Closure::fromCallable($clock ?? static fn (): int => hrtime(true));
    }

    /** @internal A key lookup belongs to the write even outside a transaction or sticky window. */
    public static function primaryOf(Client $client): Client
    {
        while ($client instanceof self) {
            $client = $client->primary;
        }
        return $client;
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
     * @return ($firstColumn is true ? iterable<int, mixed> : iterable<int, DbRow>)
     */
    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null, bool $firstColumn = false): iterable
    {
        return $this->readClient()->selectStream($query, $bindValues, $firstColumn);
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbInsertResult
     */
    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        $tx = $this->writeTransaction();
        $result = $this->primary->insert($query, $bindValues);
        $this->markWrite($tx);
        return $result;
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        $tx = $this->writeTransaction();
        $result = $this->primary->update($query, $bindValues);
        $this->markWrite($tx);
        return $result;
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        $tx = $this->writeTransaction();
        $result = $this->primary->delete($query, $bindValues);
        $this->markWrite($tx);
        return $result;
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
        $primary = $this->primary instanceof ProviderCapabilitiesProvider
            ? $this->primary->providerCapabilities()
            : ProviderCapabilities::allEnabled();
        if (!$this->replica instanceof ProviderCapabilitiesProvider
            || !$primary->supports(ProviderCapabilities::FEATURE_STREAM)
            || $this->replica->providerCapabilities()->supports(ProviderCapabilities::FEATURE_STREAM)) {
            return $primary;
        }

        return new ProviderCapabilities(
            transactions: $primary->supports(ProviderCapabilities::FEATURE_TRANSACTIONS),
            locks: $primary->supports(ProviderCapabilities::FEATURE_LOCKS),
            upsert: $primary->supports(ProviderCapabilities::FEATURE_UPSERT),
            returning: $primary->supports(ProviderCapabilities::FEATURE_RETURNING),
            stream: false,
            bulk: $primary->supports(ProviderCapabilities::FEATURE_BULK),
            lastInsertId: $primary->supports(ProviderCapabilities::FEATURE_LAST_INSERT_ID),
            dialect: $primary->dialect,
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

        // An earlier after-commit listener can read before the timer callback starts.
        if ($this->primary->getTransactionManager()->getLevel() > 0 || $this->pendingCommit?->get() !== null) {
            return true;
        }

        if ($this->stickyUntilNs === null) {
            return false;
        }

        return ($this->clock)() < $this->stickyUntilNs;
    }

    private function writeTransaction(): ?TransactionHookExecutor
    {
        if ($this->stickyForNs === 0) {
            return null;
        }
        $tx = $this->primary->getTransactionManager();
        if ($tx->getLevel() === 0) {
            return null;
        }
        if (!$tx instanceof TransactionHookExecutor) {
            throw new \LogicException('Sticky reads in a transaction require TransactionHookExecutor.');
        }
        return $tx;
    }

    private function markWrite(?TransactionHookExecutor $tx): void
    {
        if ($this->stickyForNs === 0) {
            return;
        }
        if ($tx === null) {
            $this->startWindow();
            return;
        }

        // One live callback covers subsequent writes. Rolling back its savepoint
        // releases it, and releasing the savepoint transfers it to the parent.
        if ($this->pendingCommit?->get() === null) {
            $start = $this->startWindow(...);
            $tx->addAfterCommitCallback($start, synchronize: true);
            $this->pendingCommit = \WeakReference::create($start);
        }
    }

    private function startWindow(): void
    {
        $this->pendingCommit = null;
        $this->stickyUntilNs = ($this->clock)() + $this->stickyForNs;
    }
}
