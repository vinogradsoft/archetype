<?php
declare(strict_types=1);

namespace Test\Integration\StatementPlan;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Planning\DmlResult;
use Archetype\Codegen\Planning\SelectResult;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Generated\ResultShapes\ResultShapesRegistry;
use Test\Generated\ResultShapes\ResultShapesRepository;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

interface Queries
{
    public function difference(int $right, int $left): int;
    public function label(int $id): ?string;
    public function labels(): array;
    public function rows(int $min): mixed;
    public function ids(): iterable;
    public function add(string $label, int $id): ?array;
    public function rename(int $id, string $label): void;
}

final class StatementPlanIntegrationTest extends TestCase
{
    private Queries $queries;
    private array $calls = [];

    public static function setUpBeforeClass(): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);
        try {
            $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\ResultShapes" interface="Test\Integration\StatementPlan\Queries">
  <select id="rows" resultType="array" cacheTtl="60" cacheRegion="tags">
    SELECT id, label FROM tags WHERE id >= #{min} ORDER BY id
  </select>
  <select id="label" resultType="string">SELECT label FROM tags WHERE id = #{id}</select>
  <select id="difference" resultType="int">SELECT #{left} - #{right}</select>
  <select id="labels" resultType="string">SELECT label FROM tags ORDER BY id</select>
  <select id="ids" resultType="int" stream="true">SELECT id FROM tags ORDER BY id</select>
  <insert id="add" returning="*">INSERT OR IGNORE INTO tags (id, label) VALUES (#{id}, #{label})</insert>
  <update id="rename">UPDATE tags SET label = #{label} WHERE id = #{id}</update>
</mapper>
XML);
        } finally {
            restore_error_handler();
        }
        self::assertSame(["Return type 'mixed' for select is allowed but not recommended: rows"], $warnings);
        self::assertSame(SelectResult::Rows, $mapping->select('rows')->result);
        self::assertSame(DmlResult::Row, $mapping->dml('add')->result);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    protected function setUp(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
        $db->insert("INSERT INTO tags VALUES (1, 'one'), (2, NULL)");
        $db->setLogger(function (string $kind, string $sql, ?array $params): void {
            $this->calls[] = [$kind, $sql, $params];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $factory = new ArrayL2CacheFactory(new RegionsConfiguration());
        $this->queries = new ResultShapesRepository(ResultShapesRegistry::create($clients, new SessionContext(), $factory));
    }

    public function testSignatureOrderAndSqlOrderAreIndependent(): void
    {
        self::assertSame(6, $this->queries->difference(3, 9));
        self::assertSame([['select', 'SELECT :left - :right', ['left' => 9, 'right' => 3]]], $this->calls);
    }

    public function testNullableValueEmptyResultAndStream(): void
    {
        self::assertSame('one', $this->queries->label(1));
        self::assertNull($this->queries->label(2));
        self::assertNull($this->queries->label(3));
        self::assertSame(['one', null], $this->queries->labels());
        self::assertSame([], $this->queries->rows(3));
        $ids = $this->queries->ids();
        self::assertCount(5, $this->calls);
        self::assertSame([1, 2], iterator_to_array($ids));
        self::assertCount(6, $this->calls);
    }

    public function testRawInsertReturnsOneRowAndMixedSelectReturnsAList(): void
    {
        $row = ['id' => 3, 'label' => 'three'];
        self::assertSame($row, $this->queries->add('three', 3));
        self::assertNull($this->queries->add('ignored', 3));
        self::assertSame([$row], $this->queries->rows(3));
        self::assertSame(['id' => 3, 'label' => 'three'], $this->calls[0][2]);
        self::assertCount(3, $this->calls);
    }

    public function testVoidWriteInvalidatesTheCachedList(): void
    {
        $rows = [['id' => 1, 'label' => 'one'], ['id' => 2, 'label' => null]];
        self::assertSame($rows, $this->queries->rows(1));
        self::assertSame($rows, $this->queries->rows(1));
        $this->queries->rename(2, 'two');
        $rows[1]['label'] = 'two';
        self::assertSame($rows, $this->queries->rows(1));
        self::assertSame(['select', 'update', 'select'], array_column($this->calls, 0));
        self::assertSame(['label' => 'two', 'id' => 2], $this->calls[1][2]);
    }
}
