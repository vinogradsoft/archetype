<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AbstractDbTransactionExecutor;
use Archetype\Database\AfterCommitException;
use Archetype\Database\AfterRollbackException;
use Archetype\Database\CompositeTransactionManager;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

final class TransactionHookExecutorTest extends TestCase
{
    public function testRollbackReportsFirstFailureAfterRunningAllHooks(): void
    {
        foreach ([new HookTx('db'), new NoopTransactionExecutor('noop')] as $tx) {
            $tx->beginTransaction();
            $hooks = [];
            $failure = new \LogicException('cleanup failed');
            $tx->addAfterRollbackCallback(static function () use (&$hooks): void {
                $hooks[] = 'last';
                throw new \LogicException('later failure');
            });
            $tx->addAfterRollbackCallback(static function () use (&$hooks, $failure): void {
                $hooks[] = 'first';
                throw $failure;
            });
            try {
                $tx->rollBack();
                self::fail('A rollback callback failed.');
            } catch (AfterRollbackException $error) {
                self::assertSame($failure, $error->getPrevious());
            }
            self::assertSame(['first', 'last'], $hooks);
            self::assertSame(0, $tx->getLevel());
            self::assertTrue($tx->beginTransaction());
            self::assertTrue($tx->rollBack());
            self::assertCount(2, $hooks);
        }
    }

    public function testCompositeUnwindsUnfinishedSavepointsAndRunsItsHooksAfterChildHookFails(): void
    {
        $first = new HookTx('first');
        $second = new HookSavepointTx('second');
        $second->beginTransaction();
        $tx = new CompositeTransactionManager('group', [$first, $second]);
        $tx->beginTransaction();
        $hooks = [];
        foreach ([$first, $second, $tx] as $participant) {
            $participant->addAfterRollbackCallback(static function () use (&$hooks, $participant): void {
                $hooks[] = $participant->getName();
            });
        }
        $second->beginTransaction();
        $failure = new \LogicException('restoration failed');
        $second->addAfterRollbackCallback(static fn() => throw $failure);
        try {
            $tx->rollBack();
            self::fail('The savepoint callback failed.');
        } catch (AfterRollbackException $error) {
            self::assertSame($failure, $error->getPrevious());
        }
        self::assertSame(['second', 'first', $tx->getName()], $hooks);
        self::assertSame([0, 1, 0], [$first->getLevel(), $second->getLevel(), $tx->getLevel()]);
        self::assertTrue($second->commit());
    }

    public function testCompositeEnlistsEachExecutorOnceEvenWhenNamesMatch(): void
    {
        $first = new HookTx('default');
        $second = new HookTx('default');
        $tx = new CompositeTransactionManager('db', [$first, $second, $first]);

        self::assertTrue($tx->beginTransaction());
        self::assertSame([1, 1], [$first->getLevel(), $second->getLevel()]);
        self::assertTrue($tx->commit());
        self::assertSame([0, 0], [$first->getLevel(), $second->getLevel()]);
    }

    public function testCompositeRejectsNonTransactionalParticipantBeforeOpeningConnections(): void
    {
        $first = $this->createMock(TransactionExecutor::class);
        $first->expects(self::never())->method('beginTransaction');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Transactions are not supported by reports');
        (new CompositeTransactionManager('db', [$first, new NoopTransactionExecutor('reports')]))->beginTransaction();
    }

    public function testCompositeCannotClaimAnEmptyTransaction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CompositeTransactionManager('db', []);
    }

    public function testCompositeFinishesCommitBeforeReportingAChildCallbackFailure(): void
    {
        $first = new HookTx('default');
        $second = new HookTx('default');
        $tx = new CompositeTransactionManager('db', [$first, $second]);
        $tx->beginTransaction();
        $failure = new \RuntimeException('hook failed', 40001);
        $first->addAfterCommitCallback(static fn() => throw $failure);
        $committed = false;
        $second->addAfterCommitCallback(static function () use (&$committed): void {
            $committed = true;
        });

        try {
            $tx->commit();
            self::fail('Expected an after-commit failure.');
        } catch (AfterCommitException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
        self::assertTrue($committed);
        self::assertSame([0, 0, 0], [$tx->getLevel(), $first->getLevel(), $second->getLevel()]);
    }

    public function testCompositeUnwindsStartedParticipantsWhenBeginThrows(): void
    {
        $first = new HookTx('default');
        $second = $this->createMock(TransactionExecutor::class);
        $second->method('beginTransaction')->willThrowException(new \RuntimeException('begin failed'));
        $tx = new CompositeTransactionManager('db', [$first, $second]);

        try {
            $tx->beginTransaction();
            self::fail('Expected begin to fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('begin failed', $e->getMessage());
        }
        self::assertSame(0, $first->getLevel());
        self::assertSame(0, $tx->getLevel());
    }

    public function testCompositeContinuesRollbackAfterAParticipantThrows(): void
    {
        $first = new HookTx('first');
        $second = $this->getMockBuilder(RecordingTransactionExecutor::class)
            ->setConstructorArgs([0, 'second'])->onlyMethods(['rollBack'])->getMock();
        $second->expects(self::once())->method('rollBack')->willThrowException(new \RuntimeException('rollback failed'));
        $tx = new CompositeTransactionManager('db', [$first, $second]);
        $tx->beginTransaction();
        try {
            $tx->rollBack();
            self::fail('An unconfirmed rollback must be reported.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('second', $error->getMessage());
        }
        self::assertSame(0, $first->getLevel());
        self::assertSame(0, $tx->getLevel());
    }

    public function testCompositeChecksAllLevelsBeforeTheFirstCommit(): void
    {
        $first = new HookTx('first');
        $second = new HookSavepointTx('second');
        $second->beginTransaction();
        $tx = new CompositeTransactionManager('db', [$first, $second]);
        $tx->beginTransaction();
        $outcome = [];
        $first->addAfterCommitCallback(static function () use (&$outcome): void {
            $outcome[] = 'commit';
        });
        $first->addAfterRollbackCallback(static function () use (&$outcome): void {
            $outcome[] = 'rollback';
        });
        $second->beginTransaction();
        try {
            $tx->commit();
            self::fail('The second participant left a savepoint open.');
        } catch (\RuntimeException $error) {
            self::assertInstanceOf(\LogicException::class, $error->getPrevious());
            self::assertStringContainsString('second', $error->getMessage());
        }
        self::assertSame(['rollback'], $outcome);
        self::assertSame([0, 0, 1], [$tx->getLevel(), $first->getLevel(), $second->getLevel()]);
        $second->rollBack();
    }

    public function testCompositeRejectsAReplacedParticipantBeforeTheFirstCommit(): void
    {
        $first = new HookTx('first');
        $second = new HookTx('second');
        $tx = new CompositeTransactionManager('db', [$first, $second]);
        $tx->beginTransaction();
        $rolledBack = false;
        $first->addAfterRollbackCallback(static function () use (&$rolledBack): void {
            $rolledBack = true;
        });
        $second->rollBack();
        $second->beginTransaction();
        try {
            $tx->commit();
            self::fail('The second participant replaced its transaction.');
        } catch (\RuntimeException $error) {
            self::assertInstanceOf(\LogicException::class, $error->getPrevious());
            self::assertStringContainsString('second', $error->getMessage());
        }
        self::assertTrue($rolledBack);
        self::assertSame([0, 0, 1], [$tx->getLevel(), $first->getLevel(), $second->getLevel()]);
        $second->rollBack();
    }

    public function testCommitFailureStopsRemainingCommitsAndKeepsReleasedParentOpen(): void
    {
        $first = new HookSavepointTx('first');
        $first->beginTransaction();
        $second = $this->getMockBuilder(RecordingTransactionExecutor::class)
            ->setConstructorArgs([0, 'second'])->onlyMethods(['commit'])->getMock();
        $second->expects(self::once())->method('commit')->willReturn(false);
        $third = new HookTx('third');
        $tx = new CompositeTransactionManager('db', [$first, $second, $third]);
        $tx->beginTransaction();
        $actions = [];
        $third->addAfterRollbackCallback(static function () use (&$actions): void {
            $actions[] = 'rollback';
        });
        $third->addAfterCommitCallback(static function () use (&$actions): void {
            $actions[] = 'commit';
        });
        try {
            $tx->commit();
            self::fail('A failed participant commit must be reported.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('second', $error->getMessage());
        }
        self::assertSame(['rollback'], $actions);
        self::assertSame(['begin', 'rollback'], $second->events);
        self::assertSame([0, 1, 0], [$tx->getLevel(), $first->getLevel(), $third->getLevel()]);
        unset($tx);
        self::assertSame(1, $first->getLevel());
        self::assertTrue($first->rollBack());
    }

    public function testSynchronizationOrderAcrossSavepointsAndReentrantObservers(): void
    {
        $tx = new HookSavepointTx('db');
        $events = [];
        $event = static function (string $id) use (&$events): \Closure {
            return static function () use (&$events, $id): void {
                $events[] = $id;
            };
        };
        $tx->beginTransaction();
        $tx->addAfterCommitCallback(static function () use ($tx, $event): void {
            $event('observer 1')();
            $tx->beginTransaction();
            $tx->addAfterCommitCallback($event('next observer'));
            $tx->addAfterCommitCallback($event('next sync'), synchronize: true);
        });
        $tx->addAfterCommitCallback($event('sync 1'), synchronize: true);
        $tx->beginTransaction();
        $tx->addAfterCommitCallback($event('discarded sync'), synchronize: true);
        $tx->rollBack();
        $tx->beginTransaction();
        $tx->addAfterCommitCallback($event('observer 2'));
        $tx->addAfterCommitCallback($event('sync 2'), synchronize: true);
        $tx->commit();
        self::assertSame([], $events);
        $tx->addAfterCommitCallback($event('sync 3'), synchronize: true);
        $tx->commit();
        self::assertSame(['sync 1', 'sync 2', 'sync 3', 'observer 1', 'observer 2'], $events);
        self::assertSame(1, $tx->getLevel());
        $tx->commit();
        self::assertSame(['next sync', 'next observer'], array_slice($events, 5));
    }

    public function testFailureDuringSynchronizationDoesNotSkipLaterHandlers(): void
    {
        $tx = new HookTx('db');
        $tx->beginTransaction();
        $failure = new \RuntimeException('sync failed');
        $events = [];
        $tx->addAfterCommitCallback(static function () use (&$events): never {
            $events[] = 'observed';
            throw new \RuntimeException('observer failed');
        });
        $tx->addAfterCommitCallback(static fn() => throw $failure, synchronize: true);
        $tx->addAfterCommitCallback(static function () use (&$events): void {
            $events[] = 'synced';
        }, synchronize: true);
        try {
            $tx->commit();
            self::fail('Synchronization failure should have been reported');
        } catch (AfterCommitException $error) {
            self::assertSame($failure, $error->getPrevious());
        }
        self::assertSame(['synced', 'observed'], $events);
        self::assertSame(0, $tx->getLevel());
    }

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

    public function testSavepointRollbackUnwindsOnlyItsOwnCallbacksInReverseOrder(): void
    {
        $tx = new HookSavepointTx('main');
        $rollbacks = [];
        $tx->beginTransaction();
        $tx->addAfterRollbackCallback(static function () use (&$rollbacks): void {
            $rollbacks[] = 'outer';
        });
        $tx->beginTransaction();
        $tx->addAfterRollbackCallback(static function () use (&$rollbacks): void {
            $rollbacks[] = 'first';
        });
        $tx->addAfterRollbackCallback(static function () use (&$rollbacks): void {
            $rollbacks[] = 'second';
        });

        self::assertTrue($tx->rollBack());
        self::assertSame(['second', 'first'], $rollbacks);
        self::assertSame(1, $tx->getLevel());
        self::assertTrue($tx->rollBack());
        self::assertSame(['second', 'first', 'outer'], $rollbacks);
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
        self::assertFalse($tx->commit());
        self::assertFalse($tx->rollBack());
        $commits = 0;
        $rollbacks = 0;

        $tx->addAfterCommitCallback(static function () use (&$commits): void {
            $commits++;
        });
        $tx->addAfterRollbackCallback(static function () use (&$rollbacks): void {
            $rollbacks++;
        });

        $this->assertTrue($tx->beginTransaction());
        self::assertFalse($tx->isTransactionActive());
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
