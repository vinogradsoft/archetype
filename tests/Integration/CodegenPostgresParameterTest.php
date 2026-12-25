<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Mapper\SessionContext;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;

/** @group security */
final class CodegenPostgresParameterTest extends TestCase
{
    public static function targets(): iterable
    {
        yield 'fixed pg' => [true, true];
        yield 'auto pg' => [false, true];
        yield 'auto unknown' => [false, false];
    }

    public function testRuntimePrefixDeterminesWhetherTheDollarContinuesAnIdentifier(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\NumberedColumn" textSubstitution="raw">
              <select id="column" resultType="array">SELECT ${name}$<if test="extra">1</if>0 FROM t</select>
            </mapper>
            XML, dialect: SqlDialect::PgSql);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = $this->createMock(Client::class);
        $db->expects(self::once())->method('select')->with('SELECT price$10 FROM t', null)->willReturn([['price$10' => 12]]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        self::assertSame([['price$10' => 12]], $mapper->column(name: 'price', extra: true));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('parameter');
        $mapper->column(name: '', extra: true);
    }

    /** @dataProvider targets */
    public function testOnlyActiveSlotsStopExecution(bool $fixed, bool $known): void
    {
        $name = $fixed ? 'Fixed' : ($known ? 'Auto' : 'Unknown');
        $xml = str_replace('TARGET', $name, <<<'XML'
            <mapper namespace="Test\Generated\NumbersTARGET" textSubstitution="raw">
              <select id="one" resultType="array">SELECT ${expr} + #{n} AS n</select>
              <select id="joined" resultType="array">SELECT ${a}${b}${c} + #{n} AS n</select>
              <select id="branch" resultType="array">SELECT ${a}<if test="useB">${b}</if>10 + #{n} AS n</select>
              <select id="items" resultType="array">SELECT <foreach collection="values">${item}</foreach> + #{n} AS n</select>
              <select id="separated" resultType="array">SELECT <foreach collection="values" separator="1">${item}</foreach> + #{n} AS n</select>
            </mapper>
            XML);
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $fixed ? SqlDialect::PgSql : null);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = $this->createMock($known ? NumberClient::class : Client::class);
        if ($known) {
            $db->method('providerCapabilities')->willReturn(new ProviderCapabilities(true, true, true, true, true, true, true, SqlDialect::PgSql));
        }
        $calls = [];
        $db->method('select')->willReturnCallback(static function (string $sql, ?array $bind) use (&$calls): array {
            $calls[] = [$sql, $bind];
            return [['n' => 17]];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        foreach ([
            fn() => $mapper->one(expr: '$1', n: 7),
            fn() => $mapper->one(expr: '2 + $2::int', n: 7),
            fn() => $mapper->one(expr: ['1', '$10'], n: 7),
            fn() => $mapper->one(expr: new RawExpression(':v + $1', ['v' => 1]), n: 7),
            fn() => $mapper->joined(a: '$', b: '', c: '1', n: 7),
            fn() => $mapper->branch(a: '$', b: 'x', useB: false, n: 7),
            fn() => $mapper->items(values: ['$', '', '1', '0'], n: 7),
            fn() => $mapper->separated(values: ['$', '+1'], n: 7),
        ] as $invoke) {
            try {
                $invoke();
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
                self::assertSame([], $calls);
                continue;
            }
            self::fail('Unexpected client call ' . json_encode($calls));
        }
        $rows = [['n' => 17]];
        self::assertSame($rows, $mapper->one(expr: '10 /* $2 */', n: 7));
        self::assertSame($rows, $mapper->joined(a: '1', b: '', c: '0', n: 7));
        self::assertSame($rows, $mapper->branch(a: '', b: '$1', useB: false, n: 7));
        self::assertSame($rows, $mapper->items(values: ['1', '', '0'], n: 7));
        self::assertSame($rows, $mapper->separated(values: ['10'], n: 7));
        self::assertSame([
            ['SELECT 10 /* $2 */ + :n AS n', ['n' => 7]],
            ...array_fill(0, 4, ['SELECT 10 + :n AS n', ['n' => 7]]),
        ], $calls);
    }
}

interface NumberClient extends Client, ProviderCapabilitiesProvider {}
