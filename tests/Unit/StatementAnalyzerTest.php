<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Analysis\StatementAnalyzer;
use Archetype\Codegen\Generator\CollectionKeyResolver;
use Archetype\Codegen\Generator\Planner\CollectionCacheMutationPlanner;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class StatementAnalyzerTest extends TestCase
{
    private function statement(string $body): StatementIr
    {
        $xml = '<mapper namespace="App\Example"><update id="write">' . $body . '</update></mapper>';
        return (new MapperXmlParser())->parseString($xml)->getStatement('write');
    }

    public function testOuterAssignmentsAndBindingsKeepByteOffsetsAndCase(): void
    {
        $statement = $this->statement(<<<'SQL'
            UPDATE comments AS c
            SET body = COALESCE((SELECT body FROM history WHERE post_id = #{other}), 'WHERE post_id = :fake'),
                "post_id" /* where */ = #{currentId}
            WHERE c."post_id" = #{oldPostId} AND (tenant_id = #{tenantId}) AND id = #{id}
            SQL);
        $analyzer = new StatementAnalyzer();
        $result = $analyzer->analyze($statement);
        self::assertSame($result, $analyzer->analyze($statement));
        self::assertSame(strpos($statement->getSql(), 'SET '), $result->setOffset);
        self::assertSame(strpos($statement->getSql(), 'WHERE c.'), $result->whereOffset);
        self::assertSame(['BODY' => true, 'POST_ID' => true], $result->assignments);
        self::assertTrue($result->writesAny(['post_id']));
        self::assertFalse($result->writesAny(['tenant_id']));
        self::assertSame(['POST_ID' => ['oldPostId'], 'TENANT_ID' => ['tenantId'], 'ID' => ['id']], $result->predicates);
        self::assertSame(['other', 'currentId', 'oldPostId', 'tenantId', 'id'], $result->parameters);
    }

    public function testMutuallyExclusiveBranchesDoNotProveACompositeKey(): void
    {
        $statement = $this->statement(<<<'XML'
            UPDATE comments SET post_id = #{current}
            <where>
                AND id = #{id}
                <choose>
                    <when test="byPost"> AND post_id = #{oldPost}</when>
                    <otherwise> AND tenant_id = #{oldTenant}</otherwise>
                </choose>
            </where>
            XML);
        self::assertSame(['ID' => ['id']], (new StatementAnalyzer())->analyze($statement)->predicates);
        self::assertNull((new CollectionCacheMutationPlanner(new CollectionKeyResolver([])))->planCrudWhereOldRecovery(
            new MapperIr('App\Example'), $statement, new ResultMapIr('Comment', 'App\Comment'),
            ['post', 'tenant'], ['post' => 'post_id', 'tenant' => 'tenant_id'],
            ['post' => 'postId', 'tenant' => 'tenantId'],
        ));
    }

    public function testAlternativesUnionAssignmentsAndKeepOnlySharedBindings(): void
    {
        $statement = $this->statement(<<<'XML'
            UPDATE comments
            <trim prefix="SET " suffixOverrides=",">
                <choose>
                    <when test="move">post_id = #{current},</when>
                    <otherwise>body = #{text},</otherwise>
                </choose>
            </trim>
            WHERE
            <choose>
                <when test="move">post_id = #{oldPost}</when>
                <otherwise>comments.post_id = #{oldPost}</otherwise>
            </choose>
            <if test="filter"> AND id = #{id}</if>
            XML);
        $result = (new StatementAnalyzer())->analyze($statement);
        self::assertTrue($result->writesAny(['post_id']));
        self::assertTrue($result->writesAny(['body']));
        self::assertSame(['POST_ID' => ['oldPost']], $result->predicates);
    }

    public function testLocalBindingsDoNotBecomePreviousKeyParameters(): void
    {
        $bound = $this->statement(<<<'XML'
            <bind name="computed" value="oldPost"/>
            UPDATE comments SET post_id = #{current} WHERE post_id = #{computed} AND id = #{id}
            XML);
        $loop = $this->statement(<<<'XML'
            UPDATE comments SET post_id = #{current} WHERE
            <foreach collection="items" item="oldPost" separator=" OR ">post_id = #{oldPost}</foreach>
            XML);
        $analyzer = new StatementAnalyzer();
        self::assertSame(['ID' => ['id']], $analyzer->analyze($bound)->predicates);
        self::assertNotContains('computed', $analyzer->analyze($bound)->parameters);
        self::assertSame([], $analyzer->analyze($loop)->predicates);
        self::assertNotContains('oldPost', $analyzer->analyze($loop)->parameters);
    }

    public function testFlatFieldMaskNeedsNoEnumerationOfSubsets(): void
    {
        $fields = '';
        for ($i = 0; $i < 64; $i++) {
            $fields .= '<if test="fields.f' . $i . '">f' . $i . ' = #{value},</if>';
        }
        $statement = $this->statement('UPDATE comments <set>' . $fields . '</set> WHERE id = #{id}');
        $result = (new StatementAnalyzer())->analyze($statement);
        self::assertCount(64, $result->fieldColumns);
        self::assertSame(['F63' => true], $result->fieldColumns['f63']);
        self::assertFalse($result->writesAny(['post_id']));
        self::assertSame(['ID' => ['id']], $result->predicates);
    }

    public static function unknownWrites(): iterable
    {
        yield ['UPDATE comments SET body = :body /*! , post_id = 7 */ WHERE id = :id'];
        yield ['UPDATE comments SET body = :body /*M! , post_id = 7 */ WHERE id = :id'];
        yield ["UPDATE comments SET body = :body --where post_id = :old\n, post_id = 7"];
        yield ['UPDATE comments SET body = :body; UPDATE comments SET post_id = 7'];
        yield ['UPDATE comments SET body = (SELECT MAX(id) FROM comments'];
        yield ['UPDATE comments SET body = '];
        yield ["UPDATE comments SET body = 'dir\\', post_id = :current WHERE id = :id"];
        yield ['UPDATE comments SET body = 1 /* outer /* inner */ WHERE tag */ , post_id = :current WHERE id = :id'];
        yield ['UPDATE comments SET body = 1 /* unfinished'];
        yield ['UPDATE comments SET body = $x$ unfinished'];
        yield ["UPDATE comments SET body = 'unfinished"];
        yield ['UPDATE comments SET body = "unfinished'];
        yield ['UPDATE comments SET body = [unfinished'];
    }

    /** @dataProvider unknownWrites */
    public function testAmbiguousOrUnsupportedWritesCannotProveStability(string $sql): void
    {
        $analysis = (new StatementAnalyzer())->analyze(new StatementIr('update', 'write', $sql));
        self::assertNull($analysis->writesAny(['post_id']));
        self::assertSame([], $analysis->predicates);
    }

    public function testEqualityInsideAComputedBooleanDoesNotProveTheOldKey(): void
    {
        $statement = $this->statement(
            'UPDATE comments SET post_id = #{current} WHERE ((id = #{id})) AND (post_id = #{old} AND active = 1) = (0)',
        );
        self::assertSame(['ID' => ['id']], (new StatementAnalyzer())->analyze($statement)->predicates);
    }

    public function testQualifiedTargetAfterACteStillUsesTheOuterUpdate(): void
    {
        $statement = $this->statement(<<<'SQL'
            WITH ids AS (SELECT id FROM history WHERE post_id = #{other})
            UPDATE app.comments c SET post_id = #{current} WHERE c.post_id = #{old} AND id IN (SELECT id FROM ids)
            SQL);
        $analysis = (new StatementAnalyzer())->analyze($statement);
        self::assertSame(['POST_ID' => ['old']], $analysis->predicates);
        self::assertTrue($analysis->writesAny(['post_id']));
    }

    public function testDeleteUsingKeepsTheTargetAliasSeparateFromTheSourceAlias(): void
    {
        $statement = new StatementIr('delete', 'remove', <<<'SQL'
            DELETE FROM app.comments AS c USING history AS h
            WHERE h.post_id = :unrelated AND c.post_id = :old AND c.id = :id RETURNING c.id
            SQL);
        self::assertSame(
            ['POST_ID' => ['old'], 'ID' => ['id']],
            (new StatementAnalyzer())->analyze($statement)->predicates,
        );
    }

    public function testUnknownShapeDoesNotBlockMappingsWithoutCachedRelations(): void
    {
        $sql = 'UPDATE comments SET (post_id, body) = (#{post}, #{body}) WHERE id = #{id}';
        $mapping = (new MappingCompiler())->compileXml(
            '<mapper namespace="App\Example"><update id="write">' . $sql . '</update></mapper>',
        );
        $analysis = (new StatementAnalyzer())->analyze($mapping->mapper->getStatement('write'));
        self::assertNull($analysis->writesAny(['post_id']));
        self::assertNotEmpty((new StubGenerator())->generate($mapping));
    }
}
