<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\E2E\PolicyScopeKeyset\AuthorKeyset;
use Archetype\E2E\PolicyScopeKeyset\PolicyScopeKeysetRegistry;
use Archetype\E2E\PolicyScopeKeyset\PolicyScopeKeysetRepository;
use Archetype\E2E\PolicyScopeKeyset\PostKeyset;
use Archetype\E2E\PolicyScopeKeyset\PostScope;
use Archetype\E2E\PolicyScopeKeyset\PostSummary;
use Archetype\E2E\PolicyScopeKeyset\Repository;
use Archetype\Mapper\SessionContext;
use Archetype\Query\Query;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;

final class DbE2ePolicyScopeKeysetTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_policy_posts';

    private ClientRegistry $registry;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        $mapping = (new MappingCompiler())->compileFile($root . '/tests/fixtures/xml/e2e/e2e-policy-scope-keyset.xml');
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    protected function tearDown(): void
    {
        unset($this->registry);
    }

    public static function engines(): iterable
    {
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MySQL' => ['mysql'];
    }

    private function repository(string $driver): Repository
    {
        $this->registry = new ClientRegistry();
        if ($driver === 'pgsql') {
            $this->registry->registerPdoPg('default', $this->pgParams() ?? self::markTestSkipped('PostgreSQL connection required'));
        } else {
            $this->registry->registerPdoMy('default', $this->mysqlParams() ?? self::markTestSkipped('MySQL connection required'));
        }
        $this->resetTable($this->registry);
        $this->seedRows($this->registry);

        return new PolicyScopeKeysetRepository(PolicyScopeKeysetRegistry::create($this->registry, new SessionContext()));
    }

    /** @dataProvider engines */
    public function testLastRepositoryReferenceReleasesItsDatabaseClient(string $driver): void
    {
        $posts = $this->repository($driver);
        $client = \WeakReference::create($this->registry->get('default'));
        unset($this->registry);

        $page = (new PostKeyset())->limit(1);
        self::assertSame([6], $this->extractIds($posts->findVisiblePosts(new PostScope(10), $page)));
        self::assertNotNull($client->get());
        unset($posts);
        self::assertNull($client->get(), 'A registry factory must not keep the connection alive');
    }

    /** @dataProvider engines */
    public function testPolicyScopeKeyset(string $driver): void
    {
        $posts = $this->repository($driver);
        $scope = new PostScope(10);
        $page = (new PostKeyset())->limit(2);
        self::assertSame([6, 4], $this->extractIds($posts->findVisiblePosts($scope, $page)));
        self::assertSame([2], $this->extractIds($posts->findVisiblePosts($scope, $page->afterId(4))));
    }

    /** @dataProvider engines */
    public function testGroupedProjectionPreservesAliasesAndCountsOnlyVisibleRows(string $driver): void
    {
        $posts = $this->repository($driver);
        $summary = (new PostSummary())->selectAuthorId()->groupByAuthorId()->selectPostCount();
        foreach ([10 => 3, 11 => 1] as $owner => $count) {
            $rows = $posts->summary($owner, $summary);
            self::assertCount(1, $rows);
            self::assertSame(['authorId', 'postCount', 'marker'], array_keys($rows[0]));
            self::assertSame($owner, (int)$rows[0]['authorId']);
            self::assertSame($count, (int)$rows[0]['postCount']);
            self::assertSame('/*projection*/', $rows[0]['marker']);
        }
    }

    /** @dataProvider engines */
    public function testWindowedPagesWithOptionalPredicateAndPolicies(string $driver): void
    {
        $posts = $this->repository($driver);
        $page = (new PostKeyset())->limit(2);
        self::assertSame([6, 4], $this->extractIds($posts->windowed(10, null, $page)));
        self::assertSame([2], $this->extractIds($posts->windowed(10, null, $page->afterId(4))));
        self::assertSame([2], $this->extractIds($posts->windowed(10, 2, $page)));
        self::assertSame([], $posts->windowed(10, 1, $page));
        self::assertSame([3], $this->extractIds($posts->windowed(11, 2, $page)));
    }

    /** @dataProvider engines */
    public function testCursorKeepsExistingColonPrefixedBindings(string $driver): void
    {
        $this->repository($driver);
        $page = (new AuthorKeyset())->after(['authorId' => 10, 'id' => 6])->limit(2);
        $query = $page->apply(
            'SELECT id FROM ' . self::TABLE . ' WHERE id > :__page0 AND id < :__page0_1',
            [':__page0' => 1, '__page0_1' => 6]
        );
        $rows = $this->registry->get('default')->select($query['sql'], $query['bind']);
        self::assertSame([5, 4], array_map('intval', array_column($rows, 'id')));
    }

    /** @dataProvider engines */
    public function testAllCursorBranchesRespectTheGlobalFilter(string $driver): void
    {
        $posts = $this->repository($driver);
        $page = (new AuthorKeyset())->after(['authorId' => 10, 'id' => 6]);
        self::assertSame([4, 2, 3], $this->extractIds($posts->findPublished($page)));
        self::assertSame([6, 4, 2, 3], $this->extractIds($posts->findPublished($page->after([]))));
    }

    /** @dataProvider engines */
    public function testBothFiltersApplyToEveryBranchOfASelect(string $driver): void
    {
        $posts = $this->repository($driver);
        self::assertSame([2], $this->extractIds($posts->findEither(10, 3, 2)));
        self::assertSame([2], $this->extractIds($posts->findEither(10, 1, 2)));
    }

    /** @dataProvider engines */
    public function testTenantPolicySeesTheSubstitutedPredicate(string $driver): void
    {
        $posts = $this->repository($driver);
        self::assertSame(1, $posts->renameMatching(10, 'mine', Query::raw('id = ? OR id = ?', [3, 2])));
        $titles = $this->registry->get('default')->select('SELECT title FROM ' . self::TABLE . ' WHERE id IN (2, 3) ORDER BY id');
        self::assertSame(['mine', 'pub-b'], array_column($titles, 'title'));
    }

    /** @dataProvider engines */
    public function testPolicyColumnsCannotBeOverriddenBySubstitution(string $driver): void
    {
        $posts = $this->repository($driver);
        $posts->insertColumn(12, 21, 7, 'title', 'seven');
        foreach (['author_id', 'created_by'] as $column) {
            try {
                $posts->insertColumn(12, 21, 8, $column, '10');
                self::fail("Duplicate {$column} was accepted");
            } catch (\RuntimeException $e) {
                self::assertSame("INSERT already specifies policy column '{$column}'", $e->getMessage());
            }
        }
        $this->assertInsertedRows(['seven']);
    }

    /** @dataProvider engines */
    public function testSubqueriesAndUnionKeepTheirOwnBindings(string $driver): void
    {
        $posts = $this->repository($driver);
        $first = Query::select('id')->from(self::TABLE)
            ->where('id = ? OR id = ?', [2, 3])
            ->where('author_id = ?', [10]);
        $second = Query::select('id')->from(self::TABLE)
            ->where("title = ? AND '?' = '?'", ['pub-c']);
        self::assertSame([2, 4], $this->extractIds($posts->findFromQueries(10, $first, $second)));
        self::assertSame([], $posts->findFromQueries(11, $first, $second));
        $rows = Query::unionAll($first->limit(1), $second->limit(1))->orderBy('id')
            ->fetchAll($this->registry->get('default'));
        self::assertSame([2, 4], array_map('intval', array_column($rows, 'id')));
    }

    /** @dataProvider engines */
    public function testBulkWritesReadBothObjectAndArrayRows(string $driver): void
    {
        $this->repository($driver)->insertBatch(12, 21, (static function (): iterable {
            yield ['id' => 7, 'title' => 'seven'];
            yield (object)['id' => 8, 'title' => 'eight'];
        })());
        $this->assertInsertedRows(['seven', 'eight']);
    }

    /** @dataProvider engines */
    public function testStaticUpdateStaysInScope(string $driver): void
    {
        $posts = $this->repository($driver);
        self::assertSame(1, $posts->renameEither(10, 3, 2, 'edited'));
        $rows = $this->registry->get('default')->select('SELECT title FROM ' . self::TABLE . ' WHERE id IN (2,3) ORDER BY id');
        self::assertSame(['edited', 'pub-b'], array_column($rows, 'title'));
    }

    /** @dataProvider engines */
    public function testDynamicDeleteStaysInScope(string $driver): void
    {
        $posts = $this->repository($driver);
        self::assertSame(1, $posts->deleteEither(10, 3, 2));
        self::assertSame(0, $posts->deleteEither(10, 3, null));
        $rows = $this->registry->get('default')->select('SELECT title FROM ' . self::TABLE . ' WHERE id IN (2,3)');
        self::assertSame(['pub-b'], array_column($rows, 'title'));
    }

    /** @dataProvider engines */
    public function testTrimmedConditionCanAppearOrDisappearBeforePolicies(string $driver): void
    {
        $posts = $this->repository($driver);
        self::assertSame([2], $this->extractIds($posts->findByTitle(10, 'pub-a')));
        self::assertSame([2, 4, 6], $this->extractIds($posts->findByTitle(10, null)));
    }

    /** @dataProvider engines */
    public function testEveryStaticRowGetsItsOwnerAndAuditValues(string $driver): void
    {
        $this->repository($driver)->insertPair(12, 21, 7, 8);
        $this->assertInsertedRows(['one,)', 'two']);
    }

    /** @dataProvider engines */
    public function testEveryForeachRowGetsItsOwnerAndAuditValues(string $driver): void
    {
        $this->repository($driver)->insertTitles(12, 21, [7 => 'seven', 8 => 'eight', 9 => 'nine']);
        $this->assertInsertedRows(['seven', 'eight', 'nine']);
    }

    private function assertInsertedRows(array $titles): void
    {
        $rows = $this->registry->get('default')->select(
            'SELECT title, author_id, created_by, created_at FROM ' . self::TABLE . ' WHERE id > 6 ORDER BY id'
        );
        self::assertSame($titles, array_column($rows, 'title'));
        foreach ($rows as $row) {
            self::assertSame(12, (int)$row['author_id']);
            self::assertSame(21, (int)$row['created_by']);
            self::assertNotNull($row['created_at']);
        }
    }

    private function resetTable(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::TABLE);
        $client->update(
            'CREATE TABLE ' . self::TABLE . ' (' .
            'id INTEGER PRIMARY KEY, ' .
            'author_id INTEGER NOT NULL, ' .
            'created_by INTEGER NULL, ' .
            'created_at TIMESTAMP NULL, ' .
            'status VARCHAR(32) NOT NULL, ' .
            'title VARCHAR(255) NOT NULL' .
            ')'
        );
    }

    private function seedRows(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update(
            "INSERT INTO " . self::TABLE . " (id, author_id, status, title) VALUES " .
            "(1, 10, 'draft', 'draft-a'), " .
            "(2, 10, 'published', 'pub-a'), " .
            "(3, 11, 'published', 'pub-b'), " .
            "(4, 10, 'published', 'pub-c'), " .
            "(5, 10, 'archived', 'arch-a'), " .
            "(6, 10, 'published', 'pub-d')"
        );
    }

    /**
     * @param list<object> $rows
     * @return list<int>
     */
    private function extractIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row->id;
        }
        return $ids;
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
}
