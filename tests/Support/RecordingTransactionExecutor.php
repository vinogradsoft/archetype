<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;

/** Records calls through the basic executor contract, without exposing hooks or capabilities. */
class RecordingTransactionExecutor implements TransactionExecutor
{
    /** @var list<string> */
    public array $events = [];
    private readonly NoopTransactionExecutor $inner;

    public function __construct(int $initialLevel = 0, string $name = 'test')
    {
        $this->inner = new NoopTransactionExecutor($name);
        for ($i = 0; $i < $initialLevel; $i++) {
            $this->inner->beginTransaction();
        }
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        $this->events[] = 'begin';
        return $this->inner->beginTransaction();
    }

    #[\Override]
    public function commit(): bool
    {
        $this->events[] = 'commit';
        return $this->inner->commit();
    }

    #[\Override]
    public function rollBack(): bool
    {
        $this->events[] = 'rollback';
        return $this->inner->rollBack();
    }

    #[\Override]
    public function getName(): string
    {
        return $this->inner->getName();
    }

    #[\Override]
    public function getLevel(): int
    {
        return $this->inner->getLevel();
    }

    #[\Override]
    public function getScopeId(?int $level = null): ?int
    {
        return $this->inner->getScopeId($level);
    }
}
