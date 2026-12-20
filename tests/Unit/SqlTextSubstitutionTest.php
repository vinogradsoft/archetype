<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Query\QueryInterpolation;
use PHPUnit\Framework\TestCase;

final class SqlTextSubstitutionTest extends TestCase
{
    public function testSubstitutionSkipsLiteralsAndCommentsEvenWhenTheNameMatches(): void
    {
        $sql = <<<'SQL'
SELECT '${field}', $$${field}$$, ${field} /* ${field} */ FROM items -- ${field}
SQL;
        self::assertSame(<<<'SQL'
SELECT '${field}', $$${field}$$, name /* ${field} */ FROM items -- ${field}
SQL, QueryInterpolation::replaceTextParams($sql, ['field' => 'name'], 'identifier'));
    }

    public function testIdentifierAllowsExtendedSyntax(): void
    {
        $sql = 'SELECT * FROM users ORDER BY ${orderBy}';
        $out = QueryInterpolation::replaceTextParams(
            $sql,
            ['orderBy' => 'lower(name) ASC NULLS LAST, id'],
            'identifier'
        );

        $this->assertSame('SELECT * FROM users ORDER BY lower(name) ASC NULLS LAST, id', $out);
    }

    public function testIdentifierAllowsAlias(): void
    {
        $sql = 'SELECT ${cols} FROM users';
        $out = QueryInterpolation::replaceTextParams(
            $sql,
            ['cols' => 'id AS user_id, lower(username) AS user_name'],
            'identifier'
        );

        $this->assertSame('SELECT id AS user_id, lower(username) AS user_name FROM users', $out);
    }

    public function testIdentifierRejectsInvalidToken(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::replaceTextParams(
            'SELECT * FROM users ORDER BY ${orderBy}',
            ['orderBy' => 'id; DROP TABLE users'],
            'identifier'
        );
    }

    public function testIdentifierRejectsSqlCommentTokens(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::replaceTextParams(
            'SELECT * FROM users ORDER BY ${orderBy}',
            ['orderBy' => 'id -- comment'],
            'identifier'
        );
    }

    public function testIdentifierRejectsUnionSelectInjectionPattern(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::replaceTextParams(
            'SELECT * FROM users ORDER BY ${orderBy}',
            ['orderBy' => 'id UNION SELECT password FROM users'],
            'identifier'
        );
    }

    public function testIdentifierRejectsStringLiteralsInFunctionArgs(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::replaceTextParams(
            'SELECT * FROM users ORDER BY ${orderBy}',
            ['orderBy' => "lower('name')"],
            'identifier'
        );
    }

    public function testIdentifierRejectsUnbalancedParens(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::replaceTextParams(
            'SELECT * FROM users ORDER BY ${orderBy}',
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

        QueryInterpolation::replaceTextParams(
            'SELECT * FROM users ORDER BY ${orderBy}',
            ['orderBy' => $expr],
            'identifier'
        );
    }

    public function testIdentifierRejectsExcessiveLength(): void
    {
        $this->expectException(\RuntimeException::class);

        QueryInterpolation::replaceTextParams(
            'SELECT * FROM users ORDER BY ${orderBy}',
            ['orderBy' => str_repeat('a', 9000)],
            'identifier'
        );
    }

    public function testIdentifierErrorMessageDoesNotLeakRawInput(): void
    {
        $payload = "id; LEAK_MARKER_ABC123\nX-Injected: yes";

        try {
            QueryInterpolation::replaceTextParams(
                'SELECT * FROM users ORDER BY ${orderBy}',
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
