<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Mapper\SessionContext;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class SqlLiteralTest extends TestCase
{
    private static function xml(string $sql, string $name = 'Literals'): string
    {
        return '<mapper namespace="Test\Generated\\' . $name . '"><select id="find" resultType="array">'
            . $sql . '</select></mapper>';
    }

    public static function badLiterals(): iterable
    {
        foreach (['08', '010', '1.', (string)PHP_INT_MAX . '0'] as $number) {
            yield 'test ' . $number => ['SELECT 1 <if test="n == ' . $number . '">WHERE 0</if>', $number];
            yield 'bind ' . $number => ['<bind name="k" value="' . $number . '"/>SELECT #{k}', $number];
        }
        $underflow = '0.' . str_repeat('0', 350) . '1';
        yield 'nonzero decimal rounded to zero' => ['<bind name="tiny" value="' . $underflow . '"/>SELECT #{tiny}', $underflow];
        yield 'two decimal points' => ['SELECT 1 <if test="n == 1.2.3">WHERE 0</if>', '1.2.3'];
    }

    /** @dataProvider badLiterals */
    public function testMalformedLiteralRejectedDuringCompilation(string $sql, string $number): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($number);
        (new MappingCompiler())->compileXml(self::xml($sql));
    }

    public function testNumbersAndConcatenationRunAsWritten(): void
    {
        $sql = <<<'XML'
<bind name="negative" value="-1"/>
<bind name="digits" value="'08'"/>
<bind name="fraction" value="0.25"/>
<bind name="joined" value="1.2.3"/>
<bind name="spaced" value="1.2 . 3"/>
SELECT #{negative} AS a, #{digits} AS b, #{fraction} AS c, #{joined} AS d, #{spaced} AS e
<if test="n > 0 and n == 10 and n > 0.25">, 'yes' AS ok</if>
XML;
        $mapping = (new MappingCompiler())->compileXml(self::xml($sql));
        $generated = (new StubGenerator())->generate($mapping);
        foreach (GenerationPublisher::publish($generated, dirname(__DIR__, 2) . '/var/generated')->paths as $file) {
            token_get_all(file_get_contents($file), TOKEN_PARSE);
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $mapper = \Test\Generated\Literals\LiteralsRegistry::create($clients, new SessionContext());
        $row = $mapper->find(10)[0];
        self::assertSame(['-1', '08', '0.25', '1.23', '1.23', 'yes'], array_map('strval', array_values($row)));
    }

    public function testBackslashBeforeClosingQuoteOnSqlite(): void
    {
        $xml = self::xml(<<<'SQL'
SELECT 'C:\' AS path, #{id} AS n
SQL, 'WindowsPath');
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::Sqlite);
        $plan = $mapping->statement('find')->sql->primary;
        self::assertSame(['id' => 'id'], $plan->bindings);
        self::assertStringContainsString(':id', $plan->sql);
        $description = StatementExplanation::describe($mapping, 'find');
        self::assertSame(['id'], $description['parameters']);
        self::assertSame($plan->sql, $description['variants']['sqlite']['sql']);
        self::assertSame([['key' => 'id', 'source' => 'id']], $description['variants']['sqlite']['bindings']);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $db = new PdoClient(new SqliteAccess([]));
        $clients->register('default', static fn() => $db);
        self::assertSame([], SqlDiagnostics::validate([$mapping], $clients, true)['errors']);
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $params) use (&$calls): void {
            $calls[] = [$sql, $params];
        });
        $mapper = \Test\Generated\WindowsPath\WindowsPathRegistry::create($clients, new SessionContext());
        $row = $mapper->find(7)[0];
        self::assertSame('C:\\', $row['path']);
        self::assertSame(7, (int)$row['n']);
        self::assertSame([[$plan->sql, ['id' => 7]]], $calls);
    }

    public function testCdataIncludesAndDynamicFragmentsUseOneQuotingRule(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\QuotedBranch">
  <sql id="dir"><![CDATA[C:\]]></sql>
  <select id="find" resultType="array">
    SELECT '<include refid="dir"/>' AS path
    <if test="flag">, 'X:\' AS other, #{user.id} AS n</if>
    <foreach collection="items" item="item" separator=" ">, 'Z:\' AS z, #{item} AS number</foreach>
  </select>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::Sqlite);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $mapper = \Test\Generated\QuotedBranch\QuotedBranchRegistry::create($clients, new SessionContext());
        $row = $mapper->find(flag: true, user: ['id' => 7], items: [8])[0];
        self::assertSame(['C:\\', 'X:\\', '7', 'Z:\\', '8'], array_map('strval', array_values($row)));
    }

    public function testDecimalValuesAreIndependentOfBuildHostPrecision(): void
    {
        $xml = self::xml(<<<'XML'
<bind name="fraction" value="0.1234567"/>
SELECT #{fraction} AS number
<if test="n == 0.1234567">, 'yes' AS exact</if>
XML, 'DecimalPrecision');
        $precision = ini_get('serialize_precision');
        $display = ini_get('precision');
        try {
            ini_set('serialize_precision', '2');
            ini_set('precision', '2');
            $mapping = (new MappingCompiler())->compileXml($xml);
            $generator = new StubGenerator();
            $generated = $generator->generate($mapping);
            $files = $generated->all();
            self::assertStringContainsString('0.1234567', $files['Test/Generated/DecimalPrecision/DecimalPrecisionDataAccess.php']);
        } finally {
            ini_set('serialize_precision', (string)$precision);
            ini_set('precision', (string)$display);
        }
        self::assertSame($files, $generator->generate($mapping)->all());
        GeneratedClasses::load($generated);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $mapper = \Test\Generated\DecimalPrecision\DecimalPrecisionRegistry::create($clients, new SessionContext());
        $row = $mapper->find(0.1234567)[0];
        self::assertSame('yes', $row['exact']);
        self::assertSame(0.1234567, (float)$row['number']);
    }
}
