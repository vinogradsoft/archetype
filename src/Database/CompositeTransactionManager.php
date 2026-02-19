<?php
declare(strict_types=1);

namespace Archetype\Database;

final class CompositeTransactionManager extends AbstractDbTransactionExecutor
{
    /** @var array<string, TransactionExecutor> */
    private array $transactions = [];

    /**
     * @param string $name
     * @param TransactionExecutor[] $transactions
     */
    public function __construct(string $name, array $transactions = [])
    {
        parent::__construct($name);

        foreach ($transactions as $tx) {
            $this->transactions[$tx->getName()] = $tx;
        }
    }

    /**
     */
    public function set(string $name, TransactionExecutor $transaction): void
    {
        $this->transactions[$name] = $transaction;
    }

    #[\Override]
    protected function beginTransactionImpl(): bool
    {
        if ($this->transactions === []) {
            return true; 
        }

        $started = [];
        foreach ($this->transactions as $name => $tx) {
            if (!$tx->beginTransaction()) {
                foreach (array_reverse($started, preserve_keys: true) as $sName => $sTx) {
                    $sTx->rollBack();
                }
                return false;
            }
            $started[$name] = $tx;
        }
        return true;
    }

    #[\Override]
    protected function commitImpl(): bool
    {
        if ($this->transactions === []) {
            return true;
        }

        $failed = [];
        foreach ($this->transactions as $name => $tx) {
            if (!$tx->commit()) {
                $failed[] = $name;
            }
        }

        if ($failed !== []) {
            throw new \RuntimeException(
                'Composite commit failed for: ' . implode(', ', $failed)
                . ' (partial commit may have occurred — no 2PC).'
            );
        }
        return true;
    }

    #[\Override]
    protected function rollBackImpl(): bool
    {
        if ($this->transactions === []) {
            return true;
        }

        $failed = [];
        foreach (array_reverse($this->transactions, preserve_keys: true) as $name => $tx) {
            if (!$tx->rollBack()) {
                $failed[] = $name;
            }
        }

        if ($failed !== []) {
            throw new \RuntimeException('Composite rollback failed for: ' . implode(', ', $failed));
        }
        return true;
    }

    #[\Override]
    public function getName(): string
    {
        $childNames = array_keys($this->transactions);
        sort($childNames, SORT_STRING);
        return $this->name . (empty($childNames) ? '' : '_' . implode('_', $childNames));
    }
}
