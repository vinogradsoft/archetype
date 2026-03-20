<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AbstractDbTransactionExecutor;
use Archetype\Database\NoopTransactionExecutor;
use PHPUnit\Framework\TestCase;

final class TransactionHookExecutorTest extends TestCase
{
    public function testAfterCommitCallbackRunsOnlyOnOutermostCommit(): void
    {
        $tx = new HookTx('main');
        $commits = 0;

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $tx->addAfterCommitCallback(static function () use (&$commits): void {
            $commits++;
        });

        $this->assertTrue($tx->commit());
        $this->assertSame(0, $commits);
        $this->assertTrue($tx->commit());
        $this->assertSame(1, $commits);
    }

    public function testAfterRollbackCallbackRunsOnFullRollbackAndClearsCommitCallbacks(): void
    {
        $tx = new HookTx('main');
        $commits = 0;
        $rollbacks = 0;

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $tx->addAfterCommitCallback(static function () use (&$commits): void {
            $commits++;
        });
        $tx->addAfterRollbackCallback(static function () use (&$rollbacks): void {
            $rollbacks++;
        });

        $this->assertTrue($tx->rollBack());
        $this->assertSame(0, $commits);
        $this->assertSame(1, $rollbacks);
    }

    public function testAfterRollbackCallbackIsNotTriggeredBySavepointRollback(): void
    {
        $tx = new HookSavepointTx('main');
        $rollbacks = 0;

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $tx->addAfterRollbackCallback(static function () use (&$rollbacks): void {
            $rollbacks++;
        });

        $this->assertTrue($tx->rollBack());
        $this->assertSame(0, $rollbacks);
        $this->assertSame(1, $tx->getLevel());
        $this->assertTrue($tx->commit());
        $this->assertSame(0, $rollbacks);
    }

    public function testAfterCommitCallbackRegisteredInsideRolledBackSavepointIsDiscarded(): void
    {
        $tx = new HookSavepointTx('main');
        $commits = 0;

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $tx->addAfterCommitCallback(static function () use (&$commits): void {
            $commits++;
        });

        $this->assertTrue($tx->rollBack());
        $this->assertSame(1, $tx->getLevel());
        $this->assertSame(0, $commits);

        $this->assertTrue($tx->commit());
        $this->assertSame(0, $commits);
    }

    public function testNoopExecutorDispatchesHooksWhenLevelReturnsToZero(): void
    {
        $tx = new NoopTransactionExecutor('noop');
        $commits = 0;
        $rollbacks = 0;

        $tx->addAfterCommitCallback(static function () use (&$commits): void {
            $commits++;
        });
        $tx->addAfterRollbackCallback(static function () use (&$rollbacks): void {
            $rollbacks++;
        });

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->commit());
        $this->assertSame(1, $commits);
        $this->assertSame(0, $rollbacks);

        $tx->addAfterRollbackCallback(static function () use (&$rollbacks): void {
            $rollbacks++;
        });
        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->rollBack());
        $this->assertSame(1, $rollbacks);
    }
}

final class HookTx extends AbstractDbTransactionExecutor
{
    protected function beginTransactionImpl(): bool
    {
        return true;
    }

    protected function rollBackImpl(): bool
    {
        return true;
    }

    protected function commitImpl(): bool
    {
        return true;
    }
}

final class HookSavepointTx extends AbstractDbTransactionExecutor
{
    protected function beginTransactionImpl(): bool
    {
        return true;
    }

    protected function rollBackImpl(): bool
    {
        return true;
    }

    protected function commitImpl(): bool
    {
        return true;
    }

    protected function supportsSavepoints(): bool
    {
        return true;
    }

    protected function createSavepoint(string $name): bool
    {
        return true;
    }

    protected function releaseSavepoint(string $name): bool
    {
        return true;
    }

    protected function rollbackToSavepoint(string $name): bool
    {
        return true;
    }
}
