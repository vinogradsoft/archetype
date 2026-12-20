<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Pagination\ExampleKeyset\UserKeyset;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class CodegenPaginationKeysetIntegrationTest extends TestCase
{
    private function page(): UserKeyset
    {
        $mapping = (new MappingCompiler())->compileFile($this->rootPath('tests/fixtures/xml/codegen/codegen-pagination-keyset.xml'));
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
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
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-pagination-keyset.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $paginationPath = 'Archetype/Codegen/Pagination/ExampleKeyset/UserKeyset.php';
        $this->assertArrayHasKey($paginationPath, $files);
        $paginationCode = $files[$paginationPath];
        $this->assertStringContainsString('final class UserKeyset', $paginationCode);
        $this->assertStringContainsString('function after', $paginationCode);
        $this->assertStringContainsString('function afterCreatedAt', $paginationCode);
        $this->assertStringContainsString('function afterId', $paginationCode);
        $this->assertStringContainsString('function apply', $paginationCode);

        $dataAccessPath = 'Archetype/Codegen/Pagination/ExampleKeyset/ExampleKeysetDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $methodBlock = $this->extractMethodBlock($dataAccessCode, 'findUsers');
        $this->assertStringContainsString('->apply($sql,', $methodBlock);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
