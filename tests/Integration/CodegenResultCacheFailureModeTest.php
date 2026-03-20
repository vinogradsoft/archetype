<?php
declare(strict_types=1);

namespace Test\Integration;

require_once __DIR__ . '/Support/L2CacheFailureDoubles.php';

use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\L2FailureFactory;
use Test\Integration\Support\L2FailureRegion;
use Test\Integration\Support\L2FailureTimestampRegion;

final class CodegenResultCacheFailureModeTest extends TestCase
{
    private const DEFAULT_REGION = 'Archetype\\Codegen\\User\\ExampleUser';
    private const LIST_REGION = 'users.list';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testReadPathFallsBackToDbWhenQueryRegionGetThrows(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new ResultCacheFailureTestClient($tx);
        $client->setUser(1, 'seed', 'uuid-1');

        $defaultRegion = new L2FailureRegion(self::DEFAULT_REGION);
        $defaultRegion->setFail('get');

        $mapper = $this->createMapper(
            $client,
            $defaultRegion,
            new L2FailureRegion(self::LIST_REGION),
            new L2FailureTimestampRegion('timestamps')
        );

        $rows = $mapper->getUserCached(1);

        self::assertSame([['id' => 1, 'username' => 'seed', 'uuid' => 'uuid-1']], $rows);
        self::assertSame(1, $client->selectCount());
        self::assertSame(1, $defaultRegion->getCalls);
        self::assertSame(1, $defaultRegion->putCalls);
    }

    public function testReadPathStillReturnsRowsWhenCacheStoreThrows(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new ResultCacheFailureTestClient($tx);
        $client->setUser(1, 'seed', 'uuid-1');

        $defaultRegion = new L2FailureRegion(self::DEFAULT_REGION);
        $defaultRegion->setFail('put');

        $mapper = $this->createMapper(
            $client,
            $defaultRegion,
            new L2FailureRegion(self::LIST_REGION),
            new L2FailureTimestampRegion('timestamps')
        );

        $rows = $mapper->getUserCached(1);

        self::assertSame([['id' => 1, 'username' => 'seed', 'uuid' => 'uuid-1']], $rows);
        self::assertSame(1, $client->selectCount());
        self::assertSame(1, $defaultRegion->putCalls);
        self::assertTrue($defaultRegion->isEmpty());

        $secondMapper = $this->createMapper(
            $client,
            $defaultRegion,
            new L2FailureRegion(self::LIST_REGION),
            new L2FailureTimestampRegion('timestamps')
        );
        $secondMapper->getUserCached(1);

        self::assertSame(2, $client->selectCount());
    }

    public function testReadPathFallsBackToDbWhenTimestampReadThrows(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new ResultCacheFailureTestClient($tx);
        $client->setUser(1, 'seed', 'uuid-1');

        $defaultRegion = new L2FailureRegion(self::DEFAULT_REGION);
        $timestampRegion = new L2FailureTimestampRegion('timestamps');

        $mapper = $this->createMapper(
            $client,
            $defaultRegion,
            new L2FailureRegion(self::LIST_REGION),
            $timestampRegion
        );
        $mapper->getUserCached(1);

        $client->setUser(1, 'db-new', 'uuid-1');
        $timestampRegion->setFail('getTimestamp');

        $rows = $this->createMapper(
            $client,
            $defaultRegion,
            new L2FailureRegion(self::LIST_REGION),
            $timestampRegion
        )->getUserCached(1);

        self::assertSame('db-new', $rows[0]['username'] ?? null);
        self::assertSame(2, $client->selectCount());
        self::assertSame(1, $defaultRegion->putCalls);
        self::assertSame(3, $timestampRegion->getTimestampCalls);
    }

    public function testWritePathStillCommitsWhenTimestampUpdateThrows(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new ResultCacheFailureTestClient($tx);
        $client->setUser(1, 'seed', 'uuid-1');

        $defaultRegion = new L2FailureRegion(self::DEFAULT_REGION);
        $listRegion = new L2FailureRegion(self::LIST_REGION);
        $timestampRegion = new L2FailureTimestampRegion('timestamps');
        $mapper = $this->createMapper($client, $defaultRegion, $listRegion, $timestampRegion);

        $mapper->getUserCached(1);
        $mapper->findUsersCached('seed');
        self::assertFalse($defaultRegion->isEmpty());
        self::assertFalse($listRegion->isEmpty());

        $timestampRegion->setFail('update');

        self::assertTrue($tx->beginTransaction());
        $mapper->renameUser(1, 'app-new');
        self::assertTrue($tx->commit());

        self::assertSame(1, $client->updateCount());
        self::assertSame(1, $defaultRegion->evictAllCalls);
        self::assertSame(1, $listRegion->evictAllCalls);
        self::assertTrue($defaultRegion->isEmpty());
        self::assertTrue($listRegion->isEmpty());

        $rows = $mapper->getUserCached(1);
        self::assertSame('app-new', $rows[0]['username'] ?? null);
        self::assertSame(3, $client->selectCount());
    }

    private function createMapper(
        ResultCacheFailureTestClient $client,
        L2FailureRegion $defaultRegion,
        L2FailureRegion $listRegion,
        L2FailureTimestampRegion $timestampRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\User\ExampleUser\ExampleUserRegistry::create(
            $registry,
            new L2FailureFactory(
                new RegionsConfiguration(0, [self::DEFAULT_REGION => 0, self::LIST_REGION => 0]),
                [],
                [],
                [
                    self::DEFAULT_REGION => $defaultRegion,
                    self::LIST_REGION => $listRegion,
                ],
                $timestampRegion
            )
        );
    }

    private static function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $outDir = self::rootPath('var/generated');
        $files = [];

        $mapper = $parser->parseFile(self::rootPath('tests/fixtures/xml/codegen/codegen-user-cache.xml'));
        foreach ($generator->write($mapper, $outDir) as $file) {
            $files[$file] = true;
        }

        foreach (array_keys($files) as $file) {
            require_once $file;
        }

        self::$generated = true;
    }

    private static function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

final class ResultCacheFailureTestClient implements Client
{
    /** @var array<int, array<string, mixed>> */
    private array $rowsById = [];

    private int $selectCount = 0;
    private int $updateCount = 0;

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    public function setUser(int $id, string $username, string $uuid): void
    {
        $this->rowsById[$id] = [
            'id' => $id,
            'username' => $username,
            'uuid' => $uuid,
        ];
    }

    public function selectCount(): int
    {
        return $this->selectCount;
    }

    public function updateCount(): int
    {
        return $this->updateCount;
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        $this->selectCount++;

        if (str_contains($query, 'WHERE id =')) {
            $id = $this->extractScalars($bindValues)[0] ?? null;
            if (!is_int($id) && !is_string($id)) {
                return [];
            }

            $row = $this->rowsById[(int)$id] ?? null;
            return is_array($row) ? [$row] : [];
        }

        if (str_contains($query, 'username =')) {
            $username = $this->extractScalars($bindValues)[0] ?? null;
            if (!is_string($username)) {
                return [];
            }

            return array_values(array_filter(
                $this->rowsById,
                static fn(array $row): bool => ($row['username'] ?? null) === $username
            ));
        }

        return array_values($this->rowsById);
    }

    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null): iterable
    {
        foreach ($this->select($query, $bindValues) as $row) {
            yield $row;
        }
    }

    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        return ['lastInsertId' => '1', 'rowCount' => 1, 'rows' => []];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        $this->updateCount++;
        $values = $this->extractScalars($bindValues);
        $username = $values[0] ?? null;
        $id = $values[1] ?? null;
        if (is_string($username) && (is_int($id) || is_string($id)) && isset($this->rowsById[(int)$id])) {
            $this->rowsById[(int)$id]['username'] = $username;
        }

        return ['rowCount' => 1];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        return ['rowCount' => 1];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transaction;
    }

    /**
     * @return list<int|string|float|bool|null>
     */
    private function extractScalars(?array $bindValues): array
    {
        if (!is_array($bindValues)) {
            return [];
        }

        $values = [];
        foreach ($bindValues as $value) {
            if (is_scalar($value) || $value === null) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
