<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\ClientRegistry;
use Archetype\Database\TransactionExecutor;
use Archetype\E2E\User\User;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

final class DbE2eFlushModesTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_users';
    private const int N = 120;
    private const int BATCH_SIZE = 30;

    private static ?string $registryClass = null;

    public function testFlushModesWithPostgres(): void
    {
        $this->runScenario(ServerDatabase::registry('pgsql'), 'pg');
    }

    public function testFlushModesWithMySql(): void
    {
        $this->runScenario(ServerDatabase::registry('mysql'), 'mysql');
    }

    private function runScenario(ClientRegistry $registry, string $label): void
    {
        $perFlush = $this->runPerFlush($registry);
        $batched = $this->runBatchedFlush($registry);

        $this->assertSame(self::N, $perFlush['rows']);
        $this->assertSame(self::N, $batched['rows']);

        $this->assertSame(self::N, $perFlush['tx']['begin']);
        $this->assertSame(self::N, $perFlush['tx']['commit']);
        $this->assertSame(0, $perFlush['tx']['rollback']);

        $this->assertSame(1, $batched['tx']['begin']);
        $this->assertSame(1, $batched['tx']['commit']);
        $this->assertSame(0, $batched['tx']['rollback']);

        $this->assertGreaterThan($batched['tx']['begin'], $perFlush['tx']['begin']);

        if ((string)(getenv('ARCHETYPE_TEST_FLUSH_BENCH_LOG') ?: '') === '1') {
            fwrite(
                STDERR,
                sprintf(
                    '[flush-modes:%s] per_flush=%0.3fms batched=%0.3fms tx(per=%d, batched=%d)%s',
                    $label,
                    $perFlush['ms'],
                    $batched['ms'],
                    $perFlush['tx']['begin'],
                    $batched['tx']['begin'],
                    PHP_EOL
                )
            );
        }
    }

    /**
     * @return array{rows:int,ms:float,tx:array{begin:int,commit:int,rollback:int}}
     */
    private function runPerFlush(ClientRegistry $registry): array
    {
        $this->resetTable($registry);
        $counter = new CountingTransactionExecutor($registry->get('default')->getTransactionManager());
        $uow = $this->createUnitOfWork($registry, $counter);

        $start = microtime(true);
        for ($i = 1; $i <= self::N; $i++) {
            $uow->add($this->makeUser($i, 'per' . $i));
            $uow->flush();
        }
        $ms = (microtime(true) - $start) * 1000.0;

        return [
            'rows' => $this->rowCount($registry),
            'ms' => $ms,
            'tx' => $counter->stats(),
        ];
    }

    /**
     * @return array{rows:int,ms:float,tx:array{begin:int,commit:int,rollback:int}}
     */
    private function runBatchedFlush(ClientRegistry $registry): array
    {
        $this->resetTable($registry);
        $counter = new CountingTransactionExecutor($registry->get('default')->getTransactionManager());
        $uow = $this->createUnitOfWork($registry, $counter);

        $start = microtime(true);
        $uow->transactional(function (UnitOfWork $inner): void {
            for ($i = 1; $i <= self::N; $i++) {
                $inner->add($this->makeUser($i, 'batched' . $i));
                $inner->flushEvery(self::BATCH_SIZE, FlushOptions::joinExisting());
            }
            $inner->flushPending(FlushOptions::joinExisting());
        });
        $ms = (microtime(true) - $start) * 1000.0;

        return [
            'rows' => $this->rowCount($registry),
            'ms' => $ms,
            'tx' => $counter->stats(),
        ];
    }

    private function rowCount(ClientRegistry $registry): int
    {
        $rows = $registry->get('default')->select('SELECT COUNT(*) AS c FROM ' . self::TABLE);
        return (int)($rows[0]['c'] ?? 0);
    }

    private function resetTable(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::TABLE);
        $client->update(
            'CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY, email VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL)'
        );
    }

    private function createMapper(ClientRegistry $registry, SessionContext $context): object
    {
        $registryClass = self::$registryClass ??= GeneratedClasses::loadXml(
            ProjectRoot::path('tests/fixtures/xml/e2e/e2e-user.xml')
        );
        return $registryClass::create($registry, $context);
    }

    private function createUnitOfWork(ClientRegistry $registry, TransactionExecutor $tx): UnitOfWork
    {
        $mapperRegistry = new MapperRegistry([
            User::class => fn(SessionContext $context) => $this->createMapper($registry, $context),
        ]);

        return new UnitOfWork($mapperRegistry, $tx);
    }

    private function makeUser(int $id, string $prefix): User
    {
        $user = new User();
        $user->id = $id;
        $user->email = $prefix . '@example.com';
        $user->name = $prefix;
        return $user;
    }
}

final class CountingTransactionExecutor implements TransactionExecutor
{
    private int $begin = 0;
    private int $commit = 0;
    private int $rollback = 0;

    public function __construct(private readonly TransactionExecutor $inner)
    {
    }

    public function beginTransaction(): bool
    {
        $this->begin++;
        return $this->inner->beginTransaction();
    }

    public function commit(): bool
    {
        $this->commit++;
        return $this->inner->commit();
    }

    public function rollBack(): bool
    {
        $this->rollback++;
        return $this->inner->rollBack();
    }

    public function getName(): string
    {
        return $this->inner->getName();
    }

    public function getLevel(): int
    {
        return $this->inner->getLevel();
    }

    #[\Override]
    public function getScopeId(?int $level = null): ?int
    {
        return $this->inner->getScopeId($level);
    }

    /**
     * @return array{begin:int,commit:int,rollback:int}
     */
    public function stats(): array
    {
        return [
            'begin' => $this->begin,
            'commit' => $this->commit,
            'rollback' => $this->rollback,
        ];
    }
}
