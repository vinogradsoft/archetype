<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @group security */
final class CodegenSqliteColonParameterTest extends TestCase
{
    public static function targets(): iterable
    {
        yield 'fixed' => [SqlDialect::Sqlite];
        yield 'auto' => [null];
    }

    public function testSqliteBindsTheFullNamesIndependently(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $statement = $pdo->prepare('SELECT :name, :::name, :::::name, :::name');
        $statement->bindValue(':name', 1, \PDO::PARAM_INT);
        $statement->execute();
        self::assertSame([1, null, null, null], $statement->fetch(\PDO::FETCH_NUM));
        $statement->bindValue(':::name', 3, \PDO::PARAM_INT);
        $statement->bindValue(':::::name', 5, \PDO::PARAM_INT);
        $statement->execute();
        self::assertSame([1, 3, 5, 3], $statement->fetch(\PDO::FETCH_NUM));
    }

    /** @dataProvider targets */
    public function testReadChecksWholeAndAssembledParametersBeforeExecution(?SqlDialect $dialect): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $mapper = $this->mapper($db, $dialect, 'Read');
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $label = [['v' => ':::name']];
        self::assertSame($label, $mapper->one(expr: "':::name'"));
        self::assertSame([["SELECT ':::name' AS v", null]], $calls);
        $stats = $db->statementCacheStats();
        foreach ([
            fn() => $mapper->one(expr: ':::name'),
            fn() => $mapper->one(expr: ['1', ':::::name']),
            fn() => $mapper->one(expr: new RawExpression(':n + :::n', ['n' => 1])),
            fn() => $mapper->afterRun(name: 'amount'),
            fn() => $mapper->beforePair(prefix: ':'),
            fn() => $mapper->joined(a: ':::', b: '', c: 'name'),
            fn() => $mapper->joined(a: ':', b: '', c: '::name'),
            fn() => $mapper->joined(a: '::', b: ':', c: 'name'),
            fn() => $mapper->branch(a: ':::', b: 'unused', active: false, c: 'name'),
            fn() => $mapper->items(parts: [':', '', '::', 'name']),
            fn() => $mapper->separated(parts: [':', 'name']),
            fn() => $mapper->grouped(parts: [':', ':', ':'], tail: 'name'),
        ] as $operation) {
            $this->rejectParameter($operation);
            self::assertSame([["SELECT ':::name' AS v", null]], $calls);
            self::assertSame($stats, $db->statementCacheStats());
        }

        $nested = new RawExpression(':n + :n', ['n' => 7]);
        self::assertSame([['v' => 14]], $mapper->one(expr: $nested));
        self::assertSame([['v' => 12]], $mapper->branch(a: '1', b: ':::name', active: false, c: '2'));
        self::assertSame([['v' => 12]], $mapper->items(parts: ['1', '', '2']));
        self::assertSame([['v' => 12]], $mapper->grouped(parts: ['1'], tail: '2'));
        self::assertSame($label, $mapper->one(expr: "':::name'"));
        self::assertSame(['SELECT :__text_0_0_n + :__text_0_0_n AS v', ['__text_0_0_n' => 7]], $calls[1]);
        self::assertCount(6, $calls);
    }

    /** @dataProvider targets */
    public function testBracketsProtectTheIdentifierAndTheRealInputStillBinds(?SqlDialect $dialect): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $mapper = $this->mapper($db, $dialect, 'Brackets');
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        self::assertSame([['v' => 37]], $mapper->quoted(column: '[:::n]', id: 37));
        self::assertSame([['SELECT [:::n] AS v FROM (SELECT :id AS [:::n])', ['id' => 37]]], $calls);
    }

    /** @dataProvider targets */
    public function testFailedUpdateLeavesBothRowsIntact(?SqlDialect $dialect): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE samples (id INTEGER PRIMARY KEY, v INTEGER)');
        $db->insert('INSERT INTO samples VALUES (1, 11), (2, 22)');
        $mapper = $this->mapper($db, $dialect, 'Write');
        $writes = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bind) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = [$sql, $bind];
            }
        });
        $read = static fn() => $db->select('SELECT v FROM samples ORDER BY id');
        $this->rejectParameter(fn() => $mapper->save(a: ':::', b: 'id', id: 1));
        self::assertSame([], $writes);
        self::assertSame([['v' => 11], ['v' => 22]], $read());
        $mapper->save(a: '4', b: '2', id: 1);
        self::assertSame([['UPDATE samples SET v = 42 WHERE id = :id', ['id' => 1]]], $writes);
        self::assertSame([['v' => 42], ['v' => 22]], $read());
    }

    public function testUnknownClientUsesPortableRules(): void
    {
        $db = $this->createMock(Client::class);
        $db->expects(self::once())->method('select')->with('SELECT 12 AS v', null)->willReturn([['v' => 12]]);
        $mapper = $this->mapper($db, null, 'Unknown');
        $this->rejectParameter(fn() => $mapper->one(expr: ':::name'));
        $this->rejectParameter(fn() => $mapper->items(parts: ['::', ':', 'name']));
        self::assertSame([['v' => 12]], $mapper->items(parts: ['1', '2']));
    }

    private function rejectParameter(callable $operation): void
    {
        try {
            $rows = $operation();
        } catch (\RuntimeException $error) {
            self::assertNotInstanceOf(\PDOException::class, $error);
            self::assertStringContainsString('parameter', $error->getMessage());
            return;
        }
        self::fail('Unexpected client result ' . json_encode($rows));
    }

    private function mapper(Client $db, ?SqlDialect $dialect, string $case): object
    {
        $xml = str_replace('TARGET', $case . ($dialect?->value ?? 'Auto'), <<<'XML'
            <mapper namespace="Test\Generated\ColonTARGET" textSubstitution="raw">
              <select id="one" resultType="array">SELECT ${expr} AS v</select>
              <select id="afterRun" resultType="array">SELECT :::${name} AS v</select>
              <select id="beforePair" resultType="array">SELECT ${prefix}::name AS v</select>
              <select id="quoted" resultType="array">SELECT ${column} AS v FROM (SELECT #{id} AS [:::n])</select>
              <select id="joined" resultType="array">SELECT ${a}${b}${c} AS v</select>
              <select id="branch" resultType="array">SELECT ${a}<if test="active">${b}</if>${c} AS v</select>
              <select id="items" resultType="array">SELECT <foreach collection="parts">${item}</foreach> AS v</select>
              <select id="separated" resultType="array">SELECT <foreach collection="parts" separator="::">${item}</foreach> AS v</select>
              <select id="grouped" resultType="array">SELECT <trim><foreach collection="parts">${item}</foreach></trim>${tail} AS v</select>
              <update id="save">UPDATE samples SET v = ${a}${b} WHERE id = #{id}</update>
            </mapper>
            XML);
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return ($mapping->symbols->registry)::create($clients, new SessionContext());
    }
}
