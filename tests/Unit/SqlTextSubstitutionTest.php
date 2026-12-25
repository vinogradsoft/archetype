<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Planning\SqlTextFragment;
use Archetype\Query\QueryInterpolation;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlIdentifiers;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SqlTextSubstitutionTest extends TestCase
{
    public static function notNames(): iterable
    {
        foreach (['id, name', 'id AS other', 'id DESC', 'id NULLS FIRST', 'lower(name)',
            'users.count(*)', 'OR', 'cAsE', 't.select', 'CURRENT_TIMESTAMP', 'true', "id\0"] as $name) {
            yield [$name];
        }
    }

    /** @dataProvider notNames */
    public function testOneNameCannotContainAnExpressionOrList(string $name): void
    {
        $this->expectException(\RuntimeException::class);
        SqlIdentifiers::identifier($name);
    }

    public static function sqlValues(): iterable
    {
        foreach (['USER', 'Current_Role', 'CURRENT_CATALOG', 'CURRENT_SCHEMA', 'Utc_Date', 'UTC_TIME', 'UTC_TIMESTAMP',
            'ISNULL', 'notnull'] as $word) {
            foreach (['identifier', 'identifierList', 'selectList', 'orderBy', 'formatTextParams'] as $method) {
                yield "{$method} {$word}" => [$method, $word];
            }
        }
    }

    /** @dataProvider sqlValues */
    public function testBareValuesAndOperatorsCannotSupplyIdentifierText(string $method, string $word): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid identifier list');
        if ($method === 'formatTextParams') {
            QueryInterpolation::formatTextParams(['column' => $word], 'identifier');
        } else {
            SqlIdentifiers::$method($word);
        }
    }

    public static function invalidFragments(): iterable
    {
        yield ['identifierList', 'id asc'];
        yield ['orderBy', 'id AS other'];
        yield ['orderBy', 'lower(name) DESC'];
        yield ['selectList', 'name NULLS LAST'];
        yield ['selectList', 'name AS select'];
        yield ['selectList', 'upper(name)'];
        yield ['selectList', []];
        yield ['identifierList', ['id', 'or']];
    }

    /** @dataProvider invalidFragments */
    public function testEachListHasItsOwnGrammar(string $method, string|array $value): void
    {
        $this->expectException(\RuntimeException::class);
        SqlIdentifiers::$method($value);
    }

    public function testPlainAndQualifiedNamesAndAllowlistedLists(): void
    {
        self::assertSame('u._name2', SqlIdentifiers::identifier(' u._name2 '));
        self::assertSame('u.user, u.current_role AS role_id', SqlIdentifiers::selectList(['u.user', 'u.current_role AS role_id']));
        self::assertSame('u.name AS login, id', SqlIdentifiers::selectList(['u.name AS login', 'id']));
        $order = SqlIdentifiers::identifierFromAllowlist('name', ['name' => 'u.name DESC NULLS LAST, id']);
        self::assertSame(['cols' => 'u.name AS login, id', 'sort' => $order],
            QueryInterpolation::formatTextParams(['cols' => ['u.name AS login', 'id'], 'sort' => $order], 'identifier'));
    }

    public function testCombinedListCannotExceedTheTextLimit(): void
    {
        $this->expectException(\RuntimeException::class);
        QueryInterpolation::formatTextParams(['cols' => array_fill(0, 4, str_repeat('a', 2048))], 'identifier');
    }

    public function testAllowlistAlsoChecksFunctionExpressions(): void
    {
        $this->expectException(\RuntimeException::class);
        SqlIdentifiers::identifierFromAllowlist('login', ['login' => 'lower(name)']);
    }

    public function testSubstitutionSkipsLiteralsAndCommentsEvenWhenTheNameMatches(): void
    {
        $sql = <<<'SQL'
SELECT '${field}', $$${field}$$, ${field} /* ${field} */ FROM items -- ${field}
SQL;
        $template = new SqlTextFragment([$sql], SqlDialect::PgSql);
        self::assertSame([
            'SELECT \'${field}\', $$${field}$$, ',
            ['text' => 'field'],
            ' /* ${field} */ FROM items -- ${field}',
        ], $template->parts);
        self::assertFalse($template->guardJoins);
    }

    public function testIdentifierAllowsOrdering(): void
    {
        $out = QueryInterpolation::formatTextParams(
            ['orderBy' => 'u.name ASC NULLS LAST, id'],
            'identifier'
        );

        $this->assertSame(['orderBy' => 'u.name ASC NULLS LAST, id'], $out);
    }

    public function testIdentifierAllowsAlias(): void
    {
        $out = QueryInterpolation::formatTextParams(
            ['cols' => 'id AS user_id, username AS user_name'],
            'identifier'
        );

        $this->assertSame(['cols' => 'id AS user_id, username AS user_name'], $out);
    }

    public function testIdentifierRejectsInvalidToken(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::formatTextParams(
            ['orderBy' => 'id; DROP TABLE users'],
            'identifier'
        );
    }

    public function testIdentifierRejectsSqlCommentTokens(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::formatTextParams(
            ['orderBy' => 'id -- comment'],
            'identifier'
        );
    }

    public function testIdentifierRejectsUnionSelectInjectionPattern(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::formatTextParams(
            ['orderBy' => 'id UNION SELECT password FROM users'],
            'identifier'
        );
    }

    public function testIdentifierRejectsStringLiteralsInFunctionArgs(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::formatTextParams(
            ['orderBy' => "lower('name')"],
            'identifier'
        );
    }

    public function testIdentifierRejectsUnbalancedParens(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::formatTextParams(
            ['orderBy' => 'lower(name'],
            'identifier'
        );
    }

    public function testIdentifierRejectsExcessiveNestingDepth(): void
    {
        $this->expectException(\RuntimeException::class);

        $expr = 'name';
        for ($i = 0; $i < 40; $i++) {
            $expr = "lower({$expr})";
        }

        QueryInterpolation::formatTextParams(
            ['orderBy' => $expr],
            'identifier'
        );
    }

    public function testIdentifierRejectsExcessiveLength(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::formatTextParams(
            ['orderBy' => str_repeat('a', 9000)],
            'identifier'
        );
    }

    public function testIdentifierErrorMessageDoesNotLeakRawInput(): void
    {
        $payload = "id; LEAK_MARKER_ABC123\nX-Injected: yes";

        try {
            QueryInterpolation::formatTextParams(
                ['orderBy' => $payload],
                'identifier'
            );
            self::fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('Invalid identifier list for text substitution', $message);
            $this->assertStringContainsString('(len=', $message);
            $this->assertStringNotContainsString('LEAK_MARKER_ABC123', $message);
            $this->assertStringNotContainsString('X-Injected', $message);
        }
    }
}
