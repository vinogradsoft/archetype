<?php
declare(strict_types=1);

namespace Test\Integration;

require_once __DIR__ . '/Support/L2CacheFailureDoubles.php';

use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\L2FailureFactory;
use Test\Integration\Support\L2FailureRegion;
use Test\Integration\Support\L2FailureTimestampRegion;

final class CodegenCollectionCacheInsertBatchRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'users.projects.insert.batch';
    private const RELATION_ID = 'Archetype\\Codegen\\Relations\\ExampleInsertBatchCache\\User::projects';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public static function batchInputs(): iterable
    {
        yield 'array' => [false];
        yield 'one-shot iterator' => [true];
    }

    /** @dataProvider batchInputs */
    public function testInsertBatchUsesCurrentItemOwnerKeyForCollectionEviction(bool $iterator): void
    {
        $client = new InsertBatchCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $mapper = $this->createMapper($client, $collectionRegion);

        $mapper->findUsers(7);
        $userSevenKey = self::collectionKey(['userId' => 7]);
        self::assertArrayHasKey($userSevenKey, $collectionRegion->items());

        $otherKey = self::collectionKey(['userId' => 99]);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $project = new \Archetype\Codegen\Relations\ExampleInsertBatchCache\Project();
        $project->id = 30;
        $project->userId = 7;
        $project->name = 'new';

        // Both eviction and SQL need the item. Preserve the caller's keys or iterator.
        $original = $iterator ? (static function () use ($project): \Generator {
            yield $project;
        })() : ['new' => $project];
        $items = $original;
        self::assertSame(0, $mapper->insertProjectsBatch($items));
        self::assertSame($original, $items);

        self::assertSame(1, $client->insertBatchCount());
        self::assertArrayNotHasKey($userSevenKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    private function createMapper(
        InsertBatchCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Relations\ExampleInsertBatchCache\ExampleInsertBatchCacheRegistry::create(
            $registry,
            new L2FailureFactory(
                new RegionsConfiguration(0, [
                    self::COLLECTION_REGION => 0,
                ]),
                [],
                [self::COLLECTION_REGION => $collectionRegion],
                [],
                new L2FailureTimestampRegion('timestamps')
            )
        );
    }

    private static function collectionKey(array $params): string
    {
        return md5(self::RELATION_ID . "\0" . serialize($params));
    }

    private static function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $outDir = self::rootPath('var/generated');
        $files = [];

        $mapping = $compiler->compileFile(
            self::rootPath('tests/fixtures/xml/codegen/codegen-relation-insert-batch-collection-cache.xml')
        );
        foreach ($generator->write($mapping, $outDir) as $file) {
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

final class InsertBatchCollectionCacheTestClient implements Client
{
    use \Test\Support\StreamsSelectedRows;

    /** @var array<int, list<array<string, mixed>>> */
    private array $usersById = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $projectsByUserId = [];

    private int $insertBatchCount = 0;

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    public function seed(): void
    {
        $this->usersById = [
            7 => [
                ['user_id' => 7],
            ],
        ];
        $this->projectsByUserId = [
            7 => [
                ['id' => 10, 'user_id' => 7, 'name' => 'a'],
            ],
        ];
        $this->insertBatchCount = 0;
    }

    public function insertBatchCount(): int
    {
        return $this->insertBatchCount;
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'FROM users u')) {
            $userId = $this->extractFirstScalar($bindValues);
            if (!is_int($userId) && !is_string($userId)) {
                return [];
            }

            return $this->usersById[(int) $userId] ?? [];
        }

        if (str_contains($query, 'FROM projects p')) {
            $userId = $this->extractFirstScalar($bindValues);
            if (!is_int($userId) && !is_string($userId)) {
                return [];
            }

            return $this->projectsByUserId[(int) $userId] ?? [];
        }

        return [];
    }

    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'INSERT INTO projects')) {
            $this->insertBatchCount++;
        }

        return ['lastInsertId' => '0', 'rowCount' => 1, 'rows' => []];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        return ['lastInsertId' => '0', 'rowCount' => 0, 'rows' => []];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        return ['lastInsertId' => '0', 'rowCount' => 0, 'rows' => []];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transaction;
    }

    private function extractFirstScalar(?array $bindValues): int|string|null
    {
        if (!is_array($bindValues) || $bindValues === []) {
            return null;
        }

        $value = reset($bindValues);
        return is_int($value) || is_string($value) ? $value : null;
    }
}
