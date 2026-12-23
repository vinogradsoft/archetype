<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Database\PdoClient;
use Archetype\Policy\SqlPolicyScope;
use Archetype\Query\QueryInterpolation;
use Archetype\Query\RawExpression;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

/** @group security */
final class SqlBindingNameTest extends TestCase
{
    /** @dataProvider names */
    public function testOneBindingCanSupplySeveralOccurrences(string $key, string $name): void
    {
        $values = [$key => 7];
        $sql = "SELECT :{$name} + :{$name} AS n";
        $scope = new SqlPolicyScope("id = :{$name}", $values);
        self::assertSame([$name => 7], $scope->getBindings());

        $outer = [$name => null];
        $embedded = QueryInterpolation::embedQuery(new RawExpression($sql, $values), 'q_', $outer);
        self::assertSame("SELECT :q_{$name} + :q_{$name} AS n", $embedded);
        self::assertSame([$name => null, 'q_' . $name => 7], $outer);

        $client = new PdoClient(new SqliteAccess([]));
        self::assertSame([['n' => 14]], $client->select($sql, $values));
        self::assertSame([['n' => 14]], $client->select($sql, $scope->getBindings()));
        self::assertSame([['original' => null, 'n' => 14]], $client->select(
            "SELECT :{$name} AS original, q.n FROM ({$embedded}) q", $outer,
        ));
    }

    public static function names(): iterable
    {
        yield 'bare' => ['id', 'id'];
        yield 'prefixed' => [':id', 'id'];
        yield 'underscore' => [':_', '_'];
        yield 'case and digits' => ['_aZ9', '_aZ9'];
    }

    public static function invalidMaps(): iterable
    {
        $invalid = [
            'empty' => ['' => 2],
            'colon' => [':' => 2],
            'double colon' => ['::id' => 2],
            'number' => [':0' => 2],
            'digit prefix' => ['1a' => 2],
            'dotted path' => ['item.id' => 2],
            'leading space' => [' id' => 2],
            'line ending' => ["id\n" => 2],
            'embedded zero' => ["id\0suffix" => 2],
            'non-ASCII' => ['имя' => 2],
            'mixed' => ['id' => 2, 0 => 1],
            'null first' => ['id' => null, ':id' => 2],
            'prefixed first' => [':id' => null, 'id' => 2],
        ];
        foreach ($invalid as $case => $values) {
            foreach (['scope', 'query', 'pdo'] as $consumer) {
                yield "$consumer $case" => [$consumer, $values];
            }
        }
    }

    /** @dataProvider invalidMaps */
    public function testAmbiguousOrInvalidKeysAreRejected(string $consumer, array $values): void
    {
        $outer = ['existing' => null];
        $duplicate = array_key_exists('id', $values) && array_key_exists(':id', $values);
        $this->expectException($consumer === 'query' && $duplicate ? \RuntimeException::class : \InvalidArgumentException::class);
        try {
            match ($consumer) {
                'scope' => new SqlPolicyScope('id = :id', $values),
                'query' => QueryInterpolation::embedQuery(new RawExpression('SELECT :id', $values), 'q_', $outer),
                'pdo' => (new PdoClient(new SqliteAccess([])))->select('SELECT :id', $values),
            };
        } finally {
            self::assertSame(['existing' => null], $outer);
        }
    }

    public function testPositionalListsBelongToTheClientOnly(): void
    {
        $client = new PdoClient(new SqliteAccess([]));
        self::assertSame([['a' => 3, 'b' => null]], $client->select('SELECT ? AS a, ? AS b', [3, null]));
        self::assertSame([['a' => 3, 'b' => 3]], $client->select('SELECT ?1 AS a, ?1 AS b', [3]));
        $bind = [];
        $this->expectException(\InvalidArgumentException::class);
        QueryInterpolation::embedQuery(new RawExpression('SELECT :id', [3]), 'q_', $bind);
    }

    public function testDuplicateKeysFailBeforePreparationAndBeforeReusingAStatement(): void
    {
        foreach ([0, 1] as $capacity) {
            $db = new PdoClient(new SqliteAccess([]), statementCacheSize: $capacity);
            $db->update('CREATE TABLE sample (id INT)');
            $sql = 'INSERT INTO sample VALUES (:id)';
            foreach (['INSERT INTO missing VALUES (:id)', $sql, $sql] as $i => $query) {
                if ($i === 1) {
                    $db->validateSql($sql);
                } elseif ($i === 2) {
                    $db->insert($sql, ['id' => 7]);
                }
                try {
                    $db->insert($query, ['id' => null, ':id' => 9]);
                    self::fail('Duplicate parameter accepted');
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString('id', $e->getMessage());
                }
            }
            self::assertSame([['id' => 7]], $db->select('SELECT id FROM sample'));
        }
    }
}
