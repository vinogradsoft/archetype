<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Policy\SqlPolicyScope;
use PHPUnit\Framework\TestCase;

final class SqlPolicyScopeTest extends TestCase
{
    public function testRejectsNumericBindingKeys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Policy scope binding key must be a non-empty string');

        new SqlPolicyScope('author_id = :id', [1]);
    }

    public function testRejectsSemicolon(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SqlPolicyScope('author_id = :id; DROP TABLE users', ['id' => 1]);
    }

    public function testRejectsDashDashComment(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SqlPolicyScope('author_id = :id -- comment', ['id' => 1]);
    }

    public function testRejectsBlockComment(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SqlPolicyScope('author_id = :id /* hint */', ['id' => 1]);
    }

    public function testAllowsCommentTokensInsideStringLiteral(): void
    {
        $scope = new SqlPolicyScope("note = '-- not a comment' AND kind = '/*ok*/'");

        $this->assertSame("note = '-- not a comment' AND kind = '/*ok*/'", $scope->getWhereClause());
        $this->assertSame([], $scope->getBindings());
    }

    public function testDialectSpecificCommentsCannotHideTheRestOfAScope(): void
    {
        foreach (['--hidden', '# hidden', '#{hidden}'] as $comment) {
            try {
                new SqlPolicyScope('visible = 1 ' . $comment);
                self::fail('Accepted a line comment in a policy scope');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('SQL comments', $error->getMessage());
            }
        }
        $sql = "label = 'it''s # safe --hidden'";
        self::assertSame($sql, (new SqlPolicyScope($sql))->getWhereClause());
    }

    public function testNormalizesBindingKeysByStrippingLeadingColon(): void
    {
        $scope = new SqlPolicyScope('author_id = :id', [':id' => 1]);

        $this->assertSame('author_id = :id', $scope->getWhereClause());
        $this->assertSame(['id' => 1], $scope->getBindings());
    }

    public function testRejectsBindingKeyCollisionsAfterNormalization(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SqlPolicyScope('author_id = :id', [
            'id' => 1,
            ':id' => 2,
        ]);
    }
}
