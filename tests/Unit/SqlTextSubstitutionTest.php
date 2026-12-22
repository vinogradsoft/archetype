<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Planning\SqlTextFragment;
use Archetype\Query\QueryInterpolation;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

final class SqlTextSubstitutionTest extends TestCase
{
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

    public function testIdentifierAllowsExtendedSyntax(): void
    {
        $out = QueryInterpolation::formatTextParams(
            ['orderBy' => 'lower(name) ASC NULLS LAST, id'],
            'identifier'
        );

        $this->assertSame(['orderBy' => 'lower(name) ASC NULLS LAST, id'], $out);
    }

    public function testIdentifierAllowsAlias(): void
    {
        $out = QueryInterpolation::formatTextParams(
            ['cols' => 'id AS user_id, lower(username) AS user_name'],
            'identifier'
        );

        $this->assertSame(['cols' => 'id AS user_id, lower(username) AS user_name'], $out);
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
