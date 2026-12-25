<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\QueryLogger;
use Archetype\Diagnostics\QueryLoggerPolicy;
use Archetype\Mapper\SessionContext;
use Archetype\Query\Query;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @group security */
final class GeneratedQueryLoggingTest extends TestCase
{
    public static function redactionModes(): iterable
    {
        yield 'default omission' => [false];
        yield 'user projection' => [true];
    }

    /** @dataProvider redactionModes */
    public function testProductionOmitsValuesEvenWhenTheirSourceNamesAreLost(bool $custom): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\LoggedQueries">
  <select id="account" resultType="array">
    SELECT #{token} AS ordinary, #{user__password} AS direct, #{user.password} AS renamed
  </select>
  <select id="items" resultType="array" textSubstitution="raw">
    <foreach collection="rows" separator=" UNION ALL ">
      SELECT #{item.secret} AS local_value, (${nested}) AS inner_value
    </foreach>
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = $mapping->symbols->registry::create($clients, new SessionContext());
        $run = static function () use ($mapper, $db): array {
            return [
                $mapper->account(token: 'marker-A', user__password: 'marker-B', user: (object)['password' => 'marker-C']),
                $mapper->items(rows: [['secret' => 'marker-D'], ['secret' => 'marker-E']], nested: Query::raw('SELECT ?', ['marker-F'])),
                $db->select('SELECT ? AS positional', ['marker-G']),
            ];
        };
        $expected = [
            [['ordinary' => 'marker-A', 'direct' => 'marker-B', 'renamed' => 'marker-C']],
            [['local_value' => 'marker-D', 'inner_value' => 'marker-F'], ['local_value' => 'marker-E', 'inner_value' => 'marker-F']],
            [['positional' => 'marker-G']],
        ];
        self::assertSame($expected, $run());

        $sink = $trace = $slow = $seen = [];
        $logger = QueryLogger::forProduction(
            static function (...$args) use (&$sink): void { $sink[] = $args; },
            slowThresholdMs: 0,
            traceHook: static function (array $event) use (&$trace): void { $trace[] = $event; },
            slowQueryHook: static function (array $event) use (&$slow): void { $slow[] = $event; },
            bindRedactor: $custom ? static function (?array $values) use (&$seen): array {
                $seen[] = $values;
                return ['count' => count($values ?? [])];
            } : null,
        );
        QueryLoggerPolicy::assertProductionSafe($logger);
        $db->setLogger($logger);
        self::assertSame($expected, $run());
        self::assertCount(3, $sink);
        self::assertStringContainsString(':user__password_1 AS renamed', $sink[0][2]);
        self::assertStringContainsString(':__foreach_local_', $sink[1][2]);
        self::assertStringContainsString(':__text_', $sink[1][2]);
        self::assertStringContainsString('___qbr0', $sink[1][2]);
        self::assertSame('SELECT ? AS positional', $sink[2][2]);
        foreach ([$sink, $trace, $slow] as $channel) {
            self::assertCount(3, $channel);
        }
        self::assertStringNotContainsString('marker-', json_encode([$sink, $trace, $slow], JSON_THROW_ON_ERROR));
        $output = $custom ? [['count' => 3], ['count' => 4], ['count' => 1]] : [null, null, null];
        self::assertSame($output, array_column($sink, 3));
        self::assertSame($output, array_column($trace, 'bind'));
        self::assertSame($output, array_column($slow, 'bind'));
        if ($custom) {
            self::assertCount(3, $seen);
            self::assertSame(['token' => 'marker-A', 'user__password' => 'marker-B', 'user__password_1' => 'marker-C'], $seen[0]);
            self::assertSame(['marker-D', 'marker-F', 'marker-E', 'marker-F'], array_values($seen[1]));
            self::assertSame(['marker-G'], $seen[2]);
        }
    }
}
