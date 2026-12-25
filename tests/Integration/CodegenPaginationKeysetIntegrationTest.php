<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Pagination\ExampleKeyset\UserKeyset;
use Archetype\Codegen\Pagination\Mixed\PostOrder;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenPaginationKeysetIntegrationTest extends TestCase
{
    private function page(): UserKeyset
    {
        $mapping = (new MappingCompiler())->compileFile(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-pagination-keyset.xml'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return new UserKeyset();
    }

    /** @return list<int> */
    private function ids(UserKeyset $page, string $sql, array $bind = []): array
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, created_at INTEGER NOT NULL)');
        $db->update('INSERT INTO posts VALUES (1, 10), (2, 20), (3, 20), (4, 30)');
        $query = $page->apply($sql, $bind);
        return array_column($db->select($query['sql'], $query['bind']), 'id');
    }

    public function testCursorAllowsAnOffsetColumnInTheOuterQuery(): void
    {
        self::assertSame([3, 2], $this->ids(
            $this->page()->afterCreatedAt(30)->afterId(4)->limit(2),
            'SELECT s.offset AS id FROM (SELECT id, id AS "offset", created_at FROM posts) s',
        ));
    }

    public function testCursorReservesExistingPdoNamesIncludingSuffixes(): void
    {
        self::assertSame([3], $this->ids(
            $this->page()->afterCreatedAt(30)->afterId(4),
            'SELECT id FROM posts WHERE id > :__page0 AND id <= :__page0_1',
            [':__page0' => 2, ':__page0_1' => 4]
        ));
    }

    public function testMixedOrderFactorsThePrefixAndPagesAcrossTies(): void
    {
        GeneratedClasses::loadXml(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-pagination-mixed.xml'));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, author_id INTEGER, status TEXT, title TEXT)');
        $db->update(<<<'SQL'
            INSERT INTO posts VALUES
              (1, 0, 'published', 'a'), (2, 0, 'published', 'a'), (3, 0, 'published', 'a'),
              (4, 0, 'published', 'b'), (5, 0, 'draft', 'c'), (6, 1, 'draft', 'd'),
              (7, 1, 'published', 'd'), (8, 2, 'draft', 'e'), (9, 0, 'draft', 'b')
            SQL);
        $sql = 'SELECT author_id AS author, status, title, id FROM posts WHERE id <= :__page0 OR id = :__page0_1';
        $bind = [':__page0' => 7, '__page0_1' => 9];
        $order = ' ORDER BY author_id ASC, status DESC, title ASC, id DESC';
        $expected = $db->select($sql . $order, $bind);
        $page = (new PostOrder())->limit(2);
        $seen = [];
        foreach (array_chunk($expected, 2) as $i => $rows) {
            $query = $page->apply($sql, $bind);
            if ($i === 0) {
                self::assertSame(['sql' => $sql . $order . ' LIMIT 2', 'bind' => $bind], $query);
            } else {
                $last = end($seen);
                self::assertSame($bind + [
                    '__page0_2' => $last['author'], '__page1' => $last['author'],
                    '__page2' => $last['status'], '__page3' => $last['author'], '__page4' => $last['status'],
                    '__page5' => $last['title'], '__page6' => $last['title'], '__page7' => $last['id'],
                ], $query['bind']);
                self::assertSame(10, substr_count($query['sql'], ':__page'));
            }
            $actual = $db->select($query['sql'], $query['bind']);
            self::assertSame($rows, $actual);
            array_push($seen, ...$actual);
            $page->after(end($actual));
        }
        self::assertSame($expected, $seen);
        $query = $page->apply($sql, $bind);
        self::assertSame([], $db->select($query['sql'], $query['bind']));
    }

    public function testNextPageKeepsNamedWindowAfterThePredicate(): void
    {
        self::assertSame([2, 1], $this->ids(
            $this->page()->afterCreatedAt(20)->afterId(3),
            'SELECT id, row_number() OVER w AS rn FROM posts WHERE id = 1 OR id >= 2 WINDOW w AS (ORDER BY id)'
        ));
    }

    public function testTrailingCommentCannotSeparateTheSortAndLimitFromTheQuery(): void
    {
        self::assertSame([4, 3], $this->ids(
            $this->page()->limit(2),
            "SELECT id, ';' AS marker FROM posts; /* report; ORDER BY id */"
        ));
    }

    public function testCursorReplacementDoesNotInheritMissingValues(): void
    {
        $page = $this->page()->after(['createdAt' => '2026-01-01', 'id' => 42]);
        $page->after(['id' => 7]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing cursor value for keyset field: createdAt');
        $page->apply('SELECT id FROM posts');
    }

    public function testInvalidCursorDoesNotPartiallyReplaceValidOne(): void
    {
        $page = $this->page()->afterCreatedAt('2026-01-01')->afterId(42);
        $previous = $page->apply('SELECT id FROM posts');
        try {
            $page->after(['id' => 7, 'unknown' => 9]);
            self::fail('Expected unknown cursor field');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('unknown', $error->getMessage());
        }
        self::assertSame($previous, $page->apply('SELECT id FROM posts'));
        self::assertSame([
            'sql' => 'SELECT id FROM posts ORDER BY created_at DESC, id DESC',
            'bind' => [],
        ], $page->after([])->apply('SELECT id FROM posts'));
    }

    public function testNullCursorDoesNotProduceAnEmptyPageSilently(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('createdAt');
        $this->page()->afterCreatedAt(null)->afterId(7)->apply('SELECT id FROM posts');
    }

    public function testOrderingCannotPrecedeTheKeysetFields(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ORDER BY');
        $this->page()->apply('SELECT id FROM posts ORDER BY id ASC');
    }

    /** @dataProvider incompatibleClauses */
    public function testKeysetRejectsOuterPaginationOrSetOperations(string $clause, string $expected): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($expected);
        $this->page()->apply('SELECT id FROM posts ' . $clause);
    }

    public static function incompatibleClauses(): iterable
    {
        yield ['LIMIT 3', 'LIMIT'];
        yield ['OFFSET 2', 'OFFSET'];
        yield ['FETCH FIRST 1 ROW ONLY', 'FETCH'];
        yield ['UNION ALL SELECT id FROM notes', 'UNION'];
    }

    public function testKeysetAllowsInnerOrderingAndKeepsExistingBindings(): void
    {
        $sql = "SELECT * FROM (SELECT * FROM posts ORDER BY title LIMIT 10) p WHERE title <> 'ORDER BY' AND id > :__page0";
        $page = $this->page()->after(['id' => 5, 'createdAt' => '2026-01-01'])->limit(2);
        $result = $page->apply($sql, ['__page0' => 1]);
        self::assertSame($sql . ' AND ((created_at < :__page0_1) OR (created_at = :__page1 AND id < :__page2))'
            . ' ORDER BY created_at DESC, id DESC LIMIT 2', $result['sql']);
        self::assertSame(['__page0' => 1, '__page0_1' => '2026-01-01', '__page1' => '2026-01-01', '__page2' => 5], $result['bind']);
    }

    public function testNullCursorFieldDoesNotChangeExistingPosition(): void
    {
        $page = $this->page()->afterCreatedAt('2026-01-01')->afterId(7);
        $previous = $page->apply('SELECT id FROM posts');
        try {
            $page->after(['id' => 1, 'createdAt' => null]);
            self::fail('Expected null cursor field');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('createdAt', $error->getMessage());
        }
        self::assertSame($previous, $page->apply('SELECT id FROM posts'));
    }

    public static function duplicateFields(): iterable
    {
        yield 'repeat field name' => ['id', 'created_at', 'field name'];
        yield 'repeat sort column' => ['createdAt', ' id ', 'column'];
    }

    /** @dataProvider duplicateFields */
    public function testAmbiguousKeysetIsRejectedByTheXmlParser(string $name, string $column, string $problem): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("pagination 'Page' has duplicate {$problem}");
        (new MappingCompiler())->validateXml(<<<XML
<mapper namespace="Test\Ordering">
  <pagination id="Page" mode="keyset">
    <field name="id" column="id"/>
    <field name="$name" column="$column" dir="desc"/>
  </pagination>
</mapper>
XML);
    }

    public function testRejectConflictingOrderBeforeGeneratingCode(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('ORDER BY');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Ordering">
  <pagination id="Page" mode="keyset"><field name="id" column="id" dir="desc"/></pagination>
  <select id="find" resultType="array" pagination="Page">SELECT id FROM posts ORDER BY id ASC</select>
</mapper>
XML);
    }

    public function testKeysetPaginationGeneratesCursorMethods(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-pagination-keyset.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $paginationPath = 'Archetype/Codegen/Pagination/ExampleKeyset/UserKeyset.php';
        $this->assertArrayHasKey($paginationPath, $files);
        $paginationCode = $files[$paginationPath];
        $this->assertStringContainsString('final class UserKeyset', $paginationCode);
        $paginationClass = GeneratedNames::queryClass($mapping->mapper->getNamespace(), 'UserKeyset');
        $pagination = new GeneratedClassSource($paginationCode, $paginationClass);
        foreach (['after', 'afterCreatedAt', 'afterId', 'apply'] as $method) {
            self::assertTrue($pagination->hasMethod($method), $paginationClass . '::' . $method);
        }

        $dataAccessPath = 'Archetype/Codegen/Pagination/ExampleKeyset/ExampleKeysetDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        $methodBlock = $dataAccess->publicMethod('findUsers');
        $this->assertStringContainsString('->apply($sql,', $methodBlock);
    }
}
