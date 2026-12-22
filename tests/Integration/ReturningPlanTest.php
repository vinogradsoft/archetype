<?php
declare(strict_types=1);

namespace Test\Integration\Returning;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Diagnostics\StatementSql;
use Archetype\Mapper\SessionContext;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

interface Inserts
{
    public function fixed(int $id, int $owner): ?int;
    public function optional(int $id, int $owner, ?string $label): ?int;
    public function one(int $id, int $owner): ?array;
    public function row(int $id, int $owner, ?string $label): ?array;
    public function field(int $id, int $owner, string $column): int;
    public function put(int $id, int $owner): ?int;
}

final class ReturningPlanTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="Test\Generated\Inserts" interface="Test\Integration\Returning\Inserts"
        tenantColumn="tenant_id" tenantParam="owner">
  <insert id="fixed" returning="id">
    INSERT OR IGNORE INTO tags (id) VALUES (#{id});
  </insert>
  <insert id="optional" returning="id">
    INSERT OR IGNORE INTO tags (id<if test="label != null">, label</if>)
    VALUES (#{id}<if test="label != null">, #{label}</if>);
  </insert>
  <insert id="one" returning="*">
    INSERT OR IGNORE INTO tags (id) VALUES (#{id});
  </insert>
  <insert id="row" returning="*">
    INSERT OR IGNORE INTO tags (id<if test="label != null">, label</if>)
    VALUES (#{id}<if test="label != null">, #{label}</if>);
  </insert>
  <insert id="field" returning="id" textSubstitution="identifier">
    INSERT INTO tags (${column}) VALUES (#{id});
  </insert>
  <insert id="put" upsert="pg" upsertConflict="id" returning="id">
    INSERT INTO tags (id) VALUES (#{id});
  </insert>
</mapper>
XML;

    private ClientRegistry $clients;
    private array $calls = [];

    protected function setUp(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT, tenant_id INTEGER NOT NULL)');
        $db->setLogger(function (string $kind, string $sql, ?array $bindings): void {
            $this->calls[] = [$sql, $bindings];
        });
        $this->clients = new ClientRegistry();
        $this->clients->register('default', static fn() => $db);
    }

    private function generate(CompiledMapping $mapping): object
    {
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $registry = $mapping->symbols->registry;
        return $registry::create($this->clients, new SessionContext());
    }

    public static function targets(): iterable
    {
        yield 'automatic' => [null, 'AutoInserts'];
        yield 'fixed' => [SqlDialect::Sqlite, 'SqliteInserts'];
    }

    /** @dataProvider targets */
    public function testStaticDynamicAndSubstitutedInserts(?SqlDialect $dialect, string $namespace): void
    {
        $xml = str_replace('Generated\Inserts', 'Generated\\' . $namespace, self::XML);
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
        $mapper = $this->generate($mapping);
        self::assertSame(1, $mapper->fixed(1, 7));
        self::assertSame(2, $mapper->optional(2, 7, null));
        self::assertNull($mapper->optional(1, 7, 'ignored'));
        self::assertNull($mapper->fixed(2, 7));
        self::assertSame(['id' => 3, 'label' => null, 'tenant_id' => 7], $mapper->one(3, 7));
        self::assertSame(['id' => 4, 'label' => 'new', 'tenant_id' => 7], $mapper->row(4, 7, 'new'));
        self::assertNull($mapper->one(3, 7));
        self::assertNull($mapper->row(4, 7, null));
        self::assertSame(5, $mapper->field(5, 7, 'id'));
        self::assertSame(6, $mapper->put(6, 7));
        self::assertNull($mapper->put(6, 7));
        self::assertCount(11, $this->calls);
        foreach ($this->calls as [$sql, $bindings]) {
            self::assertSame(1, substr_count($sql, 'RETURNING'));
            self::assertSame(1, substr_count($sql, 'tenant_id'));
            self::assertSame(7, $bindings['owner']);
        }
        self::assertSame(['id' => 4, 'label' => 'new', 'owner' => 7], $this->calls[5][1]);
        self::assertStringEndsWith('ON CONFLICT (id) DO NOTHING RETURNING id', $this->calls[9][0]);
        self::assertSame($this->calls[0][0], StatementSql::staticSql($mapping->statement('fixed')->sql, 'fixed', $dialect));
    }

    public function testConflictingDeclarationIsRejectedEvenInDynamicSql(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('already contains RETURNING');
        (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Tags">
  <insert id="add" returning="id">
    INSERT INTO tags (id) VALUES (#{id}) <if test="extra">RETURNING *</if>
  </insert>
</mapper>
XML);
    }

    public function testOnlyNestedIdentifierListsCanKeepThePrecomputedClause(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\ReturningNames">
  <insert id="columns" textSubstitution="identifier" returning="id">
    INSERT INTO tags (${columns}) VALUES (1, 7); -- end
  </insert>
  <insert id="keyword" textSubstitution="identifier" returning="id">
    INSERT INTO tags (id, tenant_id) VALUES (2, 7) ${keyword} id
  </insert>
</mapper>
XML);
        $variant = StatementExplanation::describe($mapping, 'columns')['variants']['default'];
        self::assertNull($variant['sql']);
        self::assertSame('INSERT INTO tags (${columns}) VALUES (1, 7) RETURNING id', $variant['template']);
        self::assertArrayNotHasKey('deferred', $variant);
        self::assertSame('id', $mapping->dml('keyword')->sql->primary->deferred->returning);
        $mapper = $this->generate($mapping);
        self::assertSame(1, $mapper->columns(['id', 'tenant_id']));
        self::assertCount(1, $this->calls);
        self::assertSame(1, substr_count($this->calls[0][0], 'RETURNING'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already contains RETURNING');
        $mapper->keyword('RETURNING');
    }

    public function testSubstitutionCannotIntroduceASecondReturningClause(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\ReturningText">
  <insert id="add" textSubstitution="raw" returning="id">
    INSERT INTO tags (id, tenant_id) VALUES (1, 7) ${tail}
  </insert>
</mapper>
XML);
        $mapper = $this->generate($mapping);
        self::assertSame('id', $mapping->dml('add')->sql->primary->deferred->returning);
        self::assertSame(1, $mapper->add('; -- RETURNING *'));
        self::assertStringEndsWith("-- RETURNING *\nRETURNING id", $this->calls[0][0]);
        try {
            $mapper->add('RETURNING *');
            self::fail('Expected a conflicting RETURNING clause');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('already contains RETURNING', $error->getMessage());
        }
        self::assertCount(1, $this->calls);
    }

    public function testOneOperationPerVariantInExplainDiagnosticsAndGeneratedCode(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML, dialect: SqlDialect::Sqlite);
        $files = (new StubGenerator())->generate($mapping)->all();
        $code = $files['Test/Generated/Inserts/InsertsDataAccess.php'];
        self::assertSame(3, substr_count($code, '::appendReturningClause('));
        foreach ($mapping->mapper->getStatements() as $id => $statement) {
            $variant = StatementExplanation::describe($mapping, $id)['variants']['sqlite'];
            $returning = $statement->insert?->returning;
            self::assertStringNotContainsString('RETURNING', $statement->sql);
            if (in_array($id, ['fixed', 'one', 'put'], true)) {
                self::assertArrayNotHasKey('deferred', $variant);
                self::assertStringEndsWith('RETURNING ' . $returning, $variant['sql']);
                self::assertStringContainsString($variant['sql'], $code);
            } else {
                self::assertNull($variant['sql']);
                self::assertSame($returning, $variant['deferred']['returning']);
                self::assertSame(['tenant_id' => ':owner'], $variant['deferred']['insert']);
                self::assertStringNotContainsString('RETURNING', $variant['template'] ?? '');
            }
        }
        $report = SqlDiagnostics::validate([$mapping], $this->clients, strict: true);
        self::assertSame([], $report['errors']);
        self::assertSame([
            '[Test\Generated\Inserts] insert optional: dynamic SQL skipped',
            '[Test\Generated\Inserts] insert row: dynamic SQL skipped',
            '[Test\Generated\Inserts] insert field: text substitution skipped',
        ], $report['warnings']);
    }
}
