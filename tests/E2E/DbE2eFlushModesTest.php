<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\TransactionExecutor;
use Archetype\E2E\User\User;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;

final class DbE2eFlushModesTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_users';
    private const int N = 120;
    private const int BATCH_SIZE = 30;

    private static bool $generated = false;
    private static ?string $registryClass = null;

    public function testFlushModesWithPostgres(): void
    {
        $params = $this->pgParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_PG_HOST, ARCHETYPE_TEST_PG_DB, ARCHETYPE_TEST_PG_USER to run Postgres e2e test.');
        }

        $registry = new ClientRegistry();
        $logger = $this->sqlLogger();
        if ($logger !== null) {
            $params['logger'] = $logger;
        }
        $registry->registerPdoPg('default', $params);

        $this->runScenario($registry, 'pg');
    }

    public function testFlushModesWithMySql(): void
    {
        $params = $this->mysqlParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_MYSQL_HOST (or _SOCKET), ARCHETYPE_TEST_MYSQL_DB, ARCHETYPE_TEST_MYSQL_USER to run MySQL e2e test.');
        }

        $registry = new ClientRegistry();
        $logger = $this->sqlLogger();
        if ($logger !== null) {
            $params['logger'] = $logger;
        }
        $registry->registerPdoMy('default', $params);

        $this->runScenario($registry, 'mysql');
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

    private function createMapper(ClientRegistry $registry): object
    {
        $this->ensureGenerated();

        $registryClass = self::$registryClass;
        if ($registryClass === null) {
            throw new \RuntimeException('Generated registry class was not resolved.');
        }

        return $registryClass::create($registry);
    }

    private function createUnitOfWork(ClientRegistry $registry, TransactionExecutor $tx): UnitOfWork
    {
        $mapperRegistry = new MapperRegistry([
            User::class => fn() => $this->createMapper($registry),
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

    private function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/e2e/e2e-user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $written = $generator->write($mapping, $this->rootPath('var/generated'));
        foreach ($written as $file) {
            require_once $file;
        }

        $context = new GeneratorContext();
        $baseName = $mapping->mapper->getClassPrefix() ?? $context->baseNameFromNamespace($mapping->mapper->getNamespace());
        self::$registryClass = $mapping->mapper->getNamespace() . '\\' . $baseName . 'Registry';
        self::$generated = true;
    }

    private function pgParams(): ?array
    {
        $host = getenv('ARCHETYPE_TEST_PG_HOST');
        $db = getenv('ARCHETYPE_TEST_PG_DB');
        $user = getenv('ARCHETYPE_TEST_PG_USER');
        if ($host === false || $db === false || $user === false) {
            return null;
        }

        $params = [
            'host' => $host,
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_PG_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        $port = getenv('ARCHETYPE_TEST_PG_PORT');
        if ($port !== false && $port !== '') {
            $params['port'] = (int)$port;
        }

        $sslmode = getenv('ARCHETYPE_TEST_PG_SSLMODE');
        if ($sslmode !== false && $sslmode !== '') {
            $params['sslmode'] = $sslmode;
        }

        return $params;
    }

    private function mysqlParams(): ?array
    {
        $db = getenv('ARCHETYPE_TEST_MYSQL_DB');
        $user = getenv('ARCHETYPE_TEST_MYSQL_USER');
        $host = getenv('ARCHETYPE_TEST_MYSQL_HOST');
        $socket = getenv('ARCHETYPE_TEST_MYSQL_SOCKET');
        if ($db === false || $user === false || ($host === false && $socket === false)) {
            return null;
        }

        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_MYSQL_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        if ($socket !== false && $socket !== '') {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = getenv('ARCHETYPE_TEST_MYSQL_PORT');
            if ($port !== false && $port !== '') {
                $params['port'] = (int)$port;
            }
        }

        $charset = getenv('ARCHETYPE_TEST_MYSQL_CHARSET');
        if ($charset !== false && $charset !== '') {
            $params['charset'] = $charset;
        }

        return $params;
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }

    private function sqlLogger(): ?callable
    {
        $enabled = getenv('ARCHETYPE_TEST_SQL_LOG');
        if ($enabled === false || $enabled === '' || $enabled === '0') {
            return null;
        }
        return static function (
            string $kind,
            string $sql,
            ?array $bind,
            string $conn,
            ?float $durationMs
        ): void {
            $time = $durationMs !== null ? sprintf('%.3fms', $durationMs) : 'n/a';
            fwrite(STDERR, "[{$conn}] {$kind} {$time} {$sql} " . json_encode($bind) . PHP_EOL);
        };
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
