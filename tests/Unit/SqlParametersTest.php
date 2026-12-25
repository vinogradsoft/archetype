<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;
use PHPUnit\Framework\TestCase;

final class SqlParametersTest extends TestCase
{
    public function testTerminalMarkersHaveTheSameOffsetsAsTheFullScan(): void
    {
        foreach (['portable', ...SqlLexicalRules::MODES] as $mode) {
            foreach (['id = ?', '?', ':_', 'SELECT :__qbr0', 'SELECT имя = :Value_2', 'SELECT :p + :p',
                'SELECT 3', 'SELECT /* :id */ :id', "SELECT '?' AS label, ?"] as $sql) {
                self::assertSame(iterator_to_array(SqlLexer::scan($sql, SqlScan::RawParameters, $mode)),
                    iterator_to_array(SqlParameters::queryParameters($sql, $mode)), $sql);
            }
        }
    }

    public function testOnePassRenamingPreservesTheMarkersThatPdoMustPlan(): void
    {
        $sql = "SELECT 'имя :p', :item.id, :p, :item.id, :p__dup2 # :item.id";
        $renamed = SqlParameters::replaceParamKeys($sql, ['item.id' => 'p', 'p' => 'other'], 'mysql');
        self::assertSame("SELECT 'имя :p', :p, :other, :p, :p__dup2 # :item.id", $renamed);
        self::assertSame([
            'sql' => "SELECT 'имя :p', :p, :other, :p__dup3, :p__dup2 # :item.id",
            'bindings' => ['p' => ['p__dup3'], 'other' => [], 'p__dup2' => []],
        ], SqlParameters::planNamedPlaceholders($renamed));
    }

    public function testAvailableNameReservesBothSpellingsEvenForNull(): void
    {
        self::assertSame('id_2', SqlParameters::availableParamName('id', [':id' => null, 'id_1' => null]));
    }

    public function testReplaceParamKeysPrefersFullDottedToken(): void
    {
        $sql = SqlParameters::replaceParamKeys(
            'SELECT * FROM users WHERE owner = :item AND email = :item.id',
            [
                'item' => 'item_1',
                'item.id' => 'item__id',
            ]
        );

        $this->assertSame(
            'SELECT * FROM users WHERE owner = :item_1 AND email = :item__id',
            $sql
        );
    }

    public function testReplaceParamKeysDoesNotPartiallyRewriteDottedToken(): void
    {
        $sql = SqlParameters::replaceParamKeys(
            'SELECT * FROM users WHERE email = :item.id',
            ['item' => 'item_1']
        );

        $this->assertSame('SELECT * FROM users WHERE email = :item.id', $sql);
    }

    public function testReplaceParamKeysSkipsLiteralsCommentsAndPgCasts(): void
    {
        $sql = SqlParameters::replaceParamKeys(
            "SELECT ':item.id' AS lit, profile::text\n" .
            "FROM users -- :item.id\n" .
            "WHERE email = :item.id /* :item.id */ AND note = ':item.id'",
            [
                'item.id' => 'item__id',
                'text' => 'text_rewritten',
            ]
        );

        $this->assertSame(
            "SELECT ':item.id' AS lit, profile::text\n" .
            "FROM users -- :item.id\n" .
            "WHERE email = :item__id /* :item.id */ AND note = ':item.id'",
            $sql
        );
    }

    public function testReplaceParamKeysSkipsPostgresDollarQuotedStrings(): void
    {
        $sql = SqlParameters::replaceParamKeys(
            "SELECT \$\$ :item.id \$\$ AS a, \$tag\$ :item.id \$tag\$ AS b, :item.id AS c",
            ['item.id' => 'item__id'], 'standard'
        );

        $this->assertSame(
            "SELECT \$\$ :item.id \$\$ AS a, \$tag\$ :item.id \$tag\$ AS b, :item__id AS c",
            $sql
        );
    }

    public function testNamedPlaceholderPlanReservesNamesEvenIfTheyOccurLater(): void
    {
        $result = SqlParameters::planNamedPlaceholders(
            'SELECT :id, :id, :other, :id__dup2, :id, :other'
        );

        self::assertSame('SELECT :id, :id__dup3, :other, :id__dup2, :id__dup4, :other__dup2', $result['sql']);
        self::assertSame([
            'id' => ['id__dup3', 'id__dup4'],
            'other' => ['other__dup2'],
            'id__dup2' => [],
        ], $result['bindings']);
    }

    public function testNamedPlaceholderPlanIgnoresLiteralsCommentsAndCasts(): void
    {
        $sql = <<<'SQL'
SELECT ':id', ":id", `:id`, $price, cost$usd, :id::id, /* :id */ 1 -- :id
# :id
SQL;
        self::assertSame(['sql' => $sql, 'bindings' => []], SqlParameters::planNamedPlaceholders($sql));
        $plan = SqlParameters::planNamedPlaceholders($sql . "\n, :id");
        self::assertSame($sql . "\n, :id__dup2", $plan['sql']);
        self::assertSame(['id' => ['id__dup2']], $plan['bindings']);
    }
}
