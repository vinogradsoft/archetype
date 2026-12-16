<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * @internal Adapts the client's optional query logger once, when it is configured.
 * @phpstan-import-type DbBindValues from Client
 */
final class QueryLogCallback
{
    private readonly \Closure $callback;
    private readonly bool $withDuration;
    private bool $notifying = false;

    public function __construct(callable $logger)
    {
        $this->callback = $logger(...);
        $signature = new \ReflectionFunction($this->callback);
        $this->withDuration = $signature->isVariadic() || $signature->getNumberOfParameters() >= 5;
    }

    public function start(): int
    {
        // A different logger may need the duration when an open cursor closes.
        return hrtime(true);
    }

    /**
     * @param DbBindValues|null $bindValues
     * @param TransactionExecutor|null $transaction Guard successful SQL only. A failed query owns its exception.
     */
    public function record(
        string $kind,
        string $query,
        ?array $bindValues,
        string $connection,
        ?int $startNs,
        ?TransactionExecutor $transaction = null,
    ): void {
        if ($this->notifying) {
            return;
        }

        $scope = $transaction === null ? null : new TransactionScope($transaction);
        $this->notifying = true;
        try {
            if ($this->withDuration) {
                $durationMs = $startNs === null ? null : (hrtime(true) - $startNs) / 1_000_000.0;
                ($this->callback)($kind, $query, $bindValues, $connection, $durationMs);
            } else {
                ($this->callback)($kind, $query, $bindValues, $connection);
            }
        } catch (\Throwable) {
            // Diagnostics must not turn a committed write into a failure or mask an SQL error.
        } finally {
            $this->notifying = false;
        }
        // A listener can close the transaction even when its own exception is suppressed.
        $scope?->assertCurrent();
    }
}
