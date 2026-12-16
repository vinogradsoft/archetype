<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AbstractDbTransactionExecutor;
use PHPUnit\Framework\TestCase;

final class SavepointTransactionExecutorTest extends TestCase
{
    public function testNewScopesCannotReuseAnEarlierIdentityAtTheSameLevel(): void
    {
        $tx = new FakeSavepointTx('main');
        self::assertNull($tx->getScopeId());
        $tx->beginTransaction();
        $outer = $tx->getScopeId();
        self::assertIsInt($outer);
        self::assertNull($tx->getScopeId(0));
        self::assertNull($tx->getScopeId(2));
        $tx->beginTransaction();
        $inner = $tx->getScopeId();
        self::assertIsInt($inner);
        self::assertNotSame($outer, $inner);
        self::assertSame($outer, $tx->getScopeId(1));
        self::assertSame($inner, $tx->getScopeId(2));
        $tx->commit();
        self::assertNull($tx->getScopeId(2));
        self::assertSame($outer, $tx->getScopeId());
        $tx->beginTransaction();
        self::assertNotSame($inner, $tx->getScopeId());
        $tx->rollBack();
        self::assertSame($outer, $tx->getScopeId());
        $tx->rollBack();
        self::assertNull($tx->getScopeId());
        $tx->beginTransaction();
        self::assertNotSame($outer, $tx->getScopeId());
        $tx->commit();
    }

    public function testNestedCommitUsesSavepoints(): void
    {
        $tx = new FakeSavepointTx('main');

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $this->assertSame(['begin', 'savepoint:sp_main_2'], $tx->events);

        $this->assertTrue($tx->commit());
        $this->assertSame(['begin', 'savepoint:sp_main_2', 'release:sp_main_2'], $tx->events);

        $this->assertTrue($tx->commit());
        $this->assertSame(['begin', 'savepoint:sp_main_2', 'release:sp_main_2', 'commit'], $tx->events);
        $this->assertSame(0, $tx->getLevel());
    }

    public function testNestedRollbackUsesSavepoint(): void
    {
        $tx = new FakeSavepointTx('main');

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->rollBack());

        $this->assertSame(['begin', 'savepoint:sp_main_2', 'rollback:sp_main_2', 'release:sp_main_2'], $tx->events);
        $this->assertSame(1, $tx->getLevel());
    }

    public function testRollbackFallsBackWhenSavepointFails(): void
    {
        $tx = new FakeSavepointTx('main', rollbackToOk: false);

        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->beginTransaction());
        $this->assertTrue($tx->rollBack());

        $this->assertSame(['begin', 'savepoint:sp_main_2', 'rollback:sp_main_2', 'rollback'], $tx->events);
        $this->assertSame(0, $tx->getLevel());
    }

    public function testFailedReleaseAfterRollbackCannotLeaveAnUnknownParentScope(): void
    {
        $tx = new FakeSavepointTx('main', releaseOk: false);
        $tx->beginTransaction();
        $tx->beginTransaction();
        self::assertTrue($tx->rollBack());
        self::assertSame(['begin', 'savepoint:sp_main_2', 'rollback:sp_main_2', 'release:sp_main_2', 'rollback'], $tx->events);
        self::assertSame(0, $tx->getLevel());
    }
}

final class FakeSavepointTx extends AbstractDbTransactionExecutor
{
    /** @var string[] */
    public array $events = [];
    private bool $savepointOk;
    private bool $releaseOk;
    private bool $rollbackToOk;

    public function __construct(
        string $name,
        bool $savepointOk = true,
        bool $releaseOk = true,
        bool $rollbackToOk = true
    ) {
        parent::__construct($name);
        $this->savepointOk = $savepointOk;
        $this->releaseOk = $releaseOk;
        $this->rollbackToOk = $rollbackToOk;
    }

    protected function beginTransactionImpl(): bool
    {
        $this->events[] = 'begin';
        return true;
    }

    protected function rollBackImpl(): bool
    {
        $this->events[] = 'rollback';
        return true;
    }

    protected function commitImpl(): bool
    {
        $this->events[] = 'commit';
        return true;
    }

    protected function supportsSavepoints(): bool
    {
        return true;
    }

    protected function createSavepoint(string $name): bool
    {
        $this->events[] = 'savepoint:' . $name;
        return $this->savepointOk;
    }

    protected function releaseSavepoint(string $name): bool
    {
        $this->events[] = 'release:' . $name;
        return $this->releaseOk;
    }

    protected function rollbackToSavepoint(string $name): bool
    {
        $this->events[] = 'rollback:' . $name;
        return $this->rollbackToOk;
    }
}
