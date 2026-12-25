<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Query\QueryInterpolation;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlIdentifiers;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SqlIdentifierWordsTest extends TestCase
{
    // Expected public behaviour, independent of the parser's sets and shortcuts.
    public static function names(): iterable
    {
        $reserved = 'AND OR XOR NOT IS IN LIKE ILIKE BETWEEN EXISTS REGEXP RLIKE ISNULL NOTNULL GLOB MATCH ESCAPE '
            . 'COLLATE DIV MOD ANY SOME ALL DISTINCT CASE WHEN THEN ELSE END AS ASC DESC NULLS FIRST LAST '
            . 'SELECT FROM WHERE JOIN ON USING GROUP BY HAVING ORDER UNION INTERSECT EXCEPT LIMIT OFFSET FETCH '
            . 'FOR WITH INTO INSERT UPDATE SET DELETE RETURNING VALUES DEFAULT TABLE OVER WINDOW LOCK';
        $qualified = 'NULL TRUE FALSE UNKNOWN CURRENT_DATE CURRENT_TIME CURRENT_TIMESTAMP LOCALTIME LOCALTIMESTAMP '
            . 'UTC_DATE UTC_TIME UTC_TIMESTAMP USER CURRENT_USER SESSION_USER SYSTEM_USER CURRENT_ROLE CURRENT_CATALOG '
            . 'CURRENT_SCHEMA IGNORE LOW_PRIORITY ONLY';
        $contextual = 'CONFLICT DUPLICATE KEY MODE NEXT NO SHARE ROW VALUE';
        foreach (explode(' ', $reserved) as $word) {
            yield $word => [$word, false, false];
        }
        foreach (explode(' ', $qualified) as $word) {
            yield $word => [$word, false, true];
        }
        foreach (explode(' ', $contextual) as $word) {
            yield $word => [$word, true, true];
        }
    }

    /** @dataProvider names */
    public function testPortableNames(string $word, bool $bare, bool $qualified): void
    {
        $name = ucfirst(strtolower($word));
        foreach ([$name => $bare, "u.$name" => $qualified] as $column => $allowed) {
            $this->check($allowed, $column, fn() => SqlIdentifiers::identifier($column));
            foreach (["id, $column", ['id', $column]] as $list) {
                $this->check($allowed, "id, $column", fn() => SqlIdentifiers::identifierList($list));
                $this->check($allowed, "id, $column", fn() => SqlIdentifiers::selectList($list));
                $this->check($allowed, "id, $column", fn() => SqlIdentifiers::textList($list));
                $this->check($allowed, "id, $column", fn() => QueryInterpolation::formatTextParams(
                    ['cols' => $list], 'identifier',
                )['cols']);
            }
            $order = "$column DESC NULLS LAST";
            $this->check($allowed, $order, fn() => SqlIdentifiers::orderBy($order));
            $this->check($allowed, $order, fn() => SqlIdentifiers::identifierFromAllowlist('sort', ['sort' => $order]));
            $this->check($allowed, $order, fn() => SqlIdentifiers::identifierListFromAllowlist(['sort'], ['sort' => $order]));
            $this->check($allowed, $column, fn() => SqlFragments::join(
                [substr($column, 0, -1), substr($column, -1)], identifiers: true,
            ));
        }
        $this->check($bare, "id AS $name", fn() => SqlIdentifiers::selectList(["id AS $name"]));
    }

    private function check(bool $allowed, string $text, callable $format): void
    {
        try {
            $result = $format();
        } catch (\RuntimeException $error) {
            self::assertFalse($allowed, $text);
            self::assertStringContainsString('Invalid identifier list', $error->getMessage());
            return;
        }
        self::assertTrue($allowed, $text);
        self::assertSame($text, $result);
    }

    public function testNamesAreIndependentOfListSyntaxAndServerDictionaries(): void
    {
        foreach (['ASC', 'DESC', 'NULLS FIRST', 'NULLS LAST', 'ASC NULLS LAST', 'DESC NULLS FIRST'] as $suffix) {
            self::assertSame("u.user $suffix", SqlIdentifiers::orderBy(["u.user $suffix"]));
        }
        self::assertSame('u.user AS login', SqlIdentifiers::selectList('u.user AS login'));
        // A keyword in a server's dictionary need not participate in our clause grammar.
        self::assertSame('partition, range, groups, filter, ties', SqlIdentifiers::identifierList('partition, range, groups, filter, ties'));
        $this->expectExceptionMessage('use fixed SQL');
        SqlIdentifiers::identifier('u.wInDoW');
    }
}
