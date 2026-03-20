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

final class CodegenCollectionCacheDeleteBatchRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'users.projects.delete.batch';
    private const RELATION_ID = 'Archetype\\Codegen\\Relations\\ExampleDeleteBatchCache\\User::projects';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testDeleteBatchUsesLookupToEvictEachOwnerCollectionKey(): void
    {
        $client = new DeleteBatchCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $mapper = $this->createMapper($client, $collectionRegion);

        $mapper->findUsers(7, 8);
        $userSevenKey = self::collectionKey(['userId' => 7]);
        $userEightKey = self::collectionKey(['userId' => 8]);
        self::assertArrayHasKey($userSevenKey, $collectionRegion->items());
        self::assertArrayHasKey($userEightKey, $collectionRegion->items());

        $otherKey = self::collectionKey(['userId' => 99]);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $projectTen = new \Archetype\Codegen\Relations\ExampleDeleteBatchCache\Project();
        $projectTen->id = 10;
        $projectTwenty = new \Archetype\Codegen\Relations\ExampleDeleteBatchCache\Project();
        $projectTwenty->id = 20;

        self::assertSame(0, $client->projectByIdSelectCount());
        $mapper->deleteProjectsBatch([$projectTen, $projectTwenty]);

        self::assertSame(2, $client->projectByIdSelectCount());
        self::assertSame(1, $client->deleteBatchCount());
        self::assertArrayNotHasKey($userSevenKey, $collectionRegion->items());
        self::assertArrayNotHasKey($userEightKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    private function createMapper(
        DeleteBatchCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Relations\ExampleDeleteBatchCache\ExampleDeleteBatchCacheRegistry::create(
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

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $outDir = self::rootPath('var/generated');
        $files = [];

        $mapper = $parser->parseFile(
            self::rootPath('tests/fixtures/xml/codegen/codegen-relation-delete-batch-collection-cache.xml')
        );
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

final class DeleteBatchCollectionCacheTestClient implements Client
{
    /** @var array<int, list<array<string, mixed>>> */
    private array $usersById = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $projectsByUserId = [];

    /** @var array<int, array<string, mixed>> */
    private array $projectsById = [];

    private int $projectByIdSelectCount = 0;
    private int $deleteBatchCount = 0;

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
            8 => [
                ['user_id' => 8],
            ],
        ];
        $this->projectsByUserId = [
            7 => [
                ['id' => 10],
                ['id' => 11],
            ],
            8 => [
                ['id' => 20],
                ['id' => 21],
            ],
        ];
        $this->projectsById = [
            10 => ['id' => 10, 'user_id' => 7],
            11 => ['id' => 11, 'user_id' => 7],
            20 => ['id' => 20, 'user_id' => 8],
            21 => ['id' => 21, 'user_id' => 8],
        ];
        $this->projectByIdSelectCount = 0;
        $this->deleteBatchCount = 0;
    }

    public function projectByIdSelectCount(): int
    {
        return $this->projectByIdSelectCount;
    }

    public function deleteBatchCount(): int
    {
        return $this->deleteBatchCount;
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'FROM users u')) {
            $rows = [];
            foreach ($this->extractScalars($bindValues) as $userId) {
                foreach ($this->usersById[(int) $userId] ?? [] as $row) {
                    $rows[] = $row;
                }
            }
            usort(
                $rows,
                static fn(array $left, array $right): int => ((int) ($left['user_id'] ?? 0)) <=> ((int) ($right['user_id'] ?? 0))
            );
            return $rows;
        }

        if (str_contains($query, 'FROM projects p') && str_contains($query, 'WHERE p.user_id =')) {
            $userId = $this->extractFirstScalar($bindValues);
            if (!is_int($userId) && !is_string($userId)) {
                return [];
            }

            return $this->projectsByUserId[(int) $userId] ?? [];
        }

        if (str_contains($query, 'FROM projects p') && str_contains($query, 'WHERE p.id =')) {
            $this->projectByIdSelectCount++;
            $projectId = $this->extractFirstScalar($bindValues);
            if (!is_int($projectId) && !is_string($projectId)) {
                return [];
            }

            $row = $this->projectsById[(int) $projectId] ?? null;
            return $row !== null ? [$row] : [];
        }

        return [];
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
        return ['lastInsertId' => '0', 'rowCount' => 0, 'rows' => []];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        return ['lastInsertId' => '0', 'rowCount' => 0, 'rows' => []];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'DELETE FROM projects')) {
            $this->deleteBatchCount++;
            foreach ($this->extractScalars($bindValues) as $projectId) {
                $row = $this->projectsById[(int) $projectId] ?? null;
                if ($row === null) {
                    continue;
                }

                unset($this->projectsById[(int) $projectId]);
                $userId = (int) ($row['user_id'] ?? 0);
                if ($userId !== 0 && isset($this->projectsByUserId[$userId])) {
                    $this->projectsByUserId[$userId] = array_values(array_filter(
                        $this->projectsByUserId[$userId],
                        static fn(array $project): bool => (int) ($project['id'] ?? 0) !== (int) $projectId
                    ));
                }
            }
        }

        return ['lastInsertId' => '0', 'rowCount' => 1, 'rows' => []];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transaction;
    }

    private function extractFirstScalar(?array $bindValues): int|string|null
    {
        $values = $this->extractScalars($bindValues);
        return $values[0] ?? null;
    }

    /**
     * @return list<int|string>
     */
    private function extractScalars(?array $bindValues): array
    {
        if (!is_array($bindValues) || $bindValues === []) {
            return [];
        }

        $values = [];
        foreach ($bindValues as $value) {
            if (is_int($value) || is_string($value)) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
