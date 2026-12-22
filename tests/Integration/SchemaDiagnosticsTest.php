<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\SchemaDiagnostics;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;
use Test\Support\WeatherStation;

interface DiagnosedStations
{
    public function change(WeatherStation $station): void;
    public function remove(int $id): void;
}

#[Mapper(namespace: 'Test\Generated\NotesDiagnostic')]
interface DiagnosedUpdates
{
    #[Update("UPDATE t SET note = COALESCE(#{note}, 'color=red') WHERE id = #{id}")]
    public function change(int $id, ?string $note): int;

    #[Update("UPDATE t SET note = 'ok returning value', tag = 7 WHERE id = #{id}")]
    public function invalid(int $id): int;
}

final class SchemaDiagnosticsTest extends TestCase
{
    private ClientRegistry $clients;
    private array $queries = [];

    protected function setUp(): void
    {
        $this->clients = new ClientRegistry();
    }

    /** Run real queries on SQLite, simulating only the PostgreSQL catalog and current_schema(). */
    private function database(string $name = 'default', ?string $failure = null): PdoClient
    {
        $pdo = new class('sqlite::memory:') extends \Pdo\Sqlite {
            public function getAttribute(int $attribute): mixed
            {
                return $attribute === \PDO::ATTR_DRIVER_NAME ? 'pgsql' : parent::getAttribute($attribute);
            }
        };
        $pdo->createFunction('current_schema', static fn() => $failure === 'current_schema()'
            ? throw new \PDOException('metadata unavailable') : 'public');
        $pdo->exec("ATTACH ':memory:' AS information_schema");
        $pdo->exec('CREATE TABLE information_schema.columns (table_schema TEXT, table_name TEXT, column_name TEXT, ordinal_position INT)');
        $pdo->exec("INSERT INTO information_schema.columns VALUES
            ('public','t','id',1),('public','t','note',2),('public','T','id',1),('other','t','id',1)");
        if ($failure === 'information_schema.columns') {
            $pdo->exec('DROP TABLE information_schema.columns');
        }
        $db = new PdoClient(new SqliteAccess([]), pdoFactory: static fn() => $pdo);
        $db->setLogger(function (string $kind, string $sql, ?array $params) use ($name): void {
            $this->queries[] = [$name, $sql, $params];
        });
        $this->clients->register($name, static fn() => $db);
        return $db;
    }

    public function testXmlAndAttributesExplainCheckAndExecuteTheSameStatement(): void
    {
        $db = $this->database();
        $db->update('CREATE TABLE t (id INTEGER PRIMARY KEY, note TEXT)');
        $db->insert("INSERT INTO t VALUES (1, 'old')");
        $compiler = new MappingCompiler();
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\NotesDiagnostic" interface="Test\Integration\DiagnosedUpdates">
              <update id="change">UPDATE t SET note = COALESCE(#{note}, 'color=red') WHERE id = #{id}</update>
              <update id="invalid">UPDATE t SET note = 'ok returning value', tag = 7 WHERE id = #{id}</update>
            </mapper>
            XML;
        $sql = "UPDATE t SET note = COALESCE(:note, 'color=red') WHERE id = :id";
        $generator = new StubGenerator();
        $compiled = $compiler->compileAttributes(DiagnosedUpdates::class, SqlDialect::PgSql);
        foreach ([$compiler->compileXml($xml, dialect: SqlDialect::PgSql), $compiled] as $mapping) {
            $plan = StatementExplanation::describe($mapping, 'change');
            self::assertSame($sql, $plan['variants']['pg']['sql']);
            self::assertSame([
                'errors' => ["[Test\\Generated\\NotesDiagnostic] update invalid: unknown column 'tag' in public.t"],
                'warnings' => [], 'stopped' => true,
            ], SchemaDiagnostics::validate([$mapping], $this->clients, true));
            self::assertSame($generator->generate($compiled)->all(), $generator->generate($mapping)->all());
        }
        GeneratedClasses::load($generator->generate($compiled));
        $mapper = $compiled->symbols->registry::create($this->clients, new SessionContext());
        $this->queries = [];
        self::assertSame(1, $mapper->change(1, null));
        self::assertSame([['default', $sql, ['note' => null, 'id' => 1]]], $this->queries);
        self::assertSame([['note' => 'color=red']], $db->select('SELECT note FROM t'));
    }

    public function testFixedDialectIsCheckedEvenWhenSqlPreparationIsDisabled(): void
    {
        $this->database();
        $mapping = (new MappingCompiler())->compileXml(
            '<mapper namespace="Notes"><delete id="remove">DELETE FROM t</delete></mapper>', dialect: SqlDialect::MySql,
        );
        $report = SqlDiagnostics::validate([$mapping], $this->clients, true);
        self::assertSame(["[Notes] delete remove: Expected dialect 'mysql' for client 'default', found 'pg'"], $report['errors']);
        self::assertSame($report, SchemaDiagnostics::validate([$mapping], $this->clients, true));
        self::assertSame([], $this->queries);
    }

    public function testMetadataCacheSeparatesConnectionsSchemasAndCaseSensitiveNames(): void
    {
        $this->database();
        $other = $this->database('secondary');
        $other->update("DELETE FROM information_schema.columns WHERE column_name = 'note'");
        $this->queries = [];
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Notes">
              <update id="first">UPDATE T SET NOTE = 'x' WHERE id = 1</update>
              <delete id="same">DELETE FROM public.t WHERE id = 7</delete>
              <update id="quoted">UPDATE "T" SET note = 1</update>
              <update id="wrongCase">UPDATE t SET "Note" = 1</update>
              <update id="other">UPDATE other.t SET note = 1</update>
              <update id="second" client="secondary">UPDATE t SET note = 1</update>
              <delete id="missing">DELETE FROM archived</delete>
              <delete id="stillMissing">DELETE FROM archived</delete>
            </mapper>
            XML);
        $result = SchemaDiagnostics::validate([$mapping], $this->clients);
        self::assertSame([], $result['warnings']);
        self::assertSame([
            "[Notes] update quoted: unknown column 'note' in public.T",
            "[Notes] update wrongCase: unknown column '\"Note\"' in public.t",
            "[Notes] update other: unknown column 'note' in other.t",
            "[Notes] update second: unknown column 'note' in public.t",
            "[Notes] delete missing: table 'public.archived' not found",
            "[Notes] delete stillMissing: table 'public.archived' not found",
        ], $result['errors']);
        self::assertSame(['default' => 5, 'secondary' => 2], array_count_values(array_column($this->queries, 0)));
    }

    public function testResultMapReusesTheResolvedTableAcrossShortAndQualifiedWrites(): void
    {
        $this->database();
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Stations" interface="Test\Integration\DiagnosedStations">
              <resultMap id="Station" type="Test\Support\WeatherStation" update="change" delete="remove">
                <id property="id" column="id"/>
                <result property="temperature" column="temperature"/>
              </resultMap>
              <update id="change">UPDATE t SET note = 1 WHERE id = #{station.id}</update>
              <delete id="remove">DELETE FROM public.t WHERE id = #{id}</delete>
            </mapper>
            XML);
        self::assertSame([
            'errors' => [],
            'warnings' => ["[Stations] resultMap Station: column 'temperature' not found in public.t"],
        ], SchemaDiagnostics::validate([$mapping], $this->clients, true));
        self::assertCount(2, $this->queries);
        $lookup = strtolower($this->queries[1][1]);
        self::assertStringContainsString('column_name as column_name', $lookup);
        self::assertStringNotContainsString('join ', $lookup);
        self::assertStringNotContainsString('column_default', $lookup);
    }

    public static function metadataFailures(): iterable
    {
        yield 'default schema' => ['current_schema()', 'current schema'];
        yield 'columns' => ['information_schema.columns', 'public.t'];
    }

    /** @dataProvider metadataFailures */
    public function testFailedMetadataReadIsASingleErrorAndNeverAMissingTable(string $failure, string $subject): void
    {
        $this->database(failure: $failure);
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Notes">
              <update id="edit">UPDATE t SET note = 'ok'</update>
              <delete id="remove">DELETE FROM t</delete>
            </mapper>
            XML);
        $report = SchemaDiagnostics::validate([$mapping], $this->clients, strict: true);
        self::assertSame([], $report['warnings']);
        self::assertTrue($report['stopped']);
        self::assertCount(1, $report['errors']);
        self::assertStringContainsString('[Notes] update edit:', $report['errors'][0]);
        self::assertStringContainsString($subject, $report['errors'][0]);
        self::assertStringContainsString($failure === 'current_schema()' ? 'metadata unavailable' : 'no such table', $report['errors'][0]);
        self::assertStringNotContainsString('not found', $report['errors'][0]);
    }

    public function testExplicitSchemaDoesNotNeedTheDefaultAndSkipsAreNamed(): void
    {
        $this->database(failure: 'current_schema()');
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Notes">
              <update id="fixed">UPDATE public.t AS x SET note = 'y' WHERE x.id = 3 RETURNING id, note</update>
              <update id="tuple">UPDATE t SET (note, id) = ('ok', 1)</update>
              <update id="dynamic">UPDATE t SET note = 'x' <if test="id != null">WHERE id = #{id}</if></update>
              <delete id="text" textSubstitution="identifier">DELETE FROM ${table}</delete>
              <select id="read" resultType="int">SELECT 1</select>
            </mapper>
            XML);
        $report = SchemaDiagnostics::validate([$mapping], $this->clients, strict: true);
        self::assertSame([], $report['errors']);
        self::assertSame([
            '[Notes] update tuple: schema check skipped (unsupported SQL)',
            '[Notes] update dynamic: dynamic SQL skipped (schema check)',
            '[Notes] delete text: text substitution skipped (schema check)',
            '[Notes] select read: schema check skipped (unsupported SQL)',
        ], $report['warnings']);
        self::assertCount(1, $this->queries);
    }
}
