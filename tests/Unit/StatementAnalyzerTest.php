<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Analysis\StatementAnalyzer;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\MapperLinker;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Planning\CollectionCacheMutationPlanner;
use PHPUnit\Framework\TestCase;

final class StatementAnalyzerTest extends TestCase
{
    private function statement(string $body, ?string $substitution = null): StatementIr
    {
        $options = $substitution === null ? '' : ' textSubstitution="' . $substitution . '"';
        $xml = '<mapper namespace="App\Example"><update id="write"' . $options . '>' . $body . '</update></mapper>';
        return (new MappingCompiler())->validateXml($xml)->getStatement('write');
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
        self::assertSame(strpos($statement->sql, 'SET '), $result->setOffset);
        self::assertSame(strpos($statement->sql, 'WHERE c.'), $result->whereOffset);
        self::assertSame(['BODY' => false, 'POST_ID' => 'currentId'], $result->assignments);
        self::assertTrue($result->writesAny(['post_id']));
        self::assertFalse($result->writesAny(['tenant_id']));
        self::assertSame(['POST_ID' => ['oldPostId'], 'TENANT_ID' => ['tenantId'], 'ID' => ['id']], $result->predicates);
        self::assertSame(['other', 'currentId', 'oldPostId', 'tenantId', 'id'], $result->parameters);
    }

    public function testTheDialectDeterminesThePhysicalTableForAnUpdateWithModifiers(): void
    {
        $statement = $this->statement('UPDATE LOW_PRIORITY IGNORE events AS e SET owner = #{next} WHERE e.id = #{id}');
        $mysql = (new StatementAnalyzer('mysql'))->analyze($statement);
        self::assertSame('events', $mysql->table);
        self::assertSame(['OWNER' => 'next'], $mysql->assignments);
        self::assertSame(['ID' => ['id']], $mysql->predicates);
        self::assertNull((new StatementAnalyzer())->analyze($statement)->table);
    }

    public static function assignments(): iterable
    {
        yield 'literal equality' => ["note = 'color=red'", ['NOTE' => false]];
        yield 'literal where' => ["note = 'ok where needed', tag = 7", ['NOTE' => false, 'TAG' => false]];
        yield 'plain literal' => ["note = 'standard'", ['NOTE' => false]];
        yield 'literal returning' => ["note = 'ok returning value', tag = 7", ['NOTE' => false, 'TAG' => false]];
        yield 'case equality' => ["note = CASE WHEN id = 1 THEN 'ok' ELSE 'bad' END", ['NOTE' => false]];
        yield 'comment' => ["note = 'x' /* color=red */", ['NOTE' => false]];
        yield 'function and subquery' => [
            'note = COALESCE((SELECT v FROM log WHERE k = 1), :value), tag = :row.tag',
            ['NOTE' => false, 'TAG' => 'row.tag'],
        ];
        yield 'distinct from' => ['note = id IS DISTINCT FROM :other, tag = :v', ['NOTE' => false, 'TAG' => 'v']];
        yield 'returning without where' => ['note = :row.note RETURNING id, note', ['NOTE' => 'row.note']];
        yield 'order and limit without where' => ['note = :v ORDER BY id LIMIT 1', ['NOTE' => 'v']];
        yield 'comma inside returning' => ['note = :v WHERE id = :id RETURNING id, note', ['NOTE' => 'v']];
        yield 'duplicate target' => ['note = :a, NOTE = :b', ['NOTE' => false]];
        yield 'trailing comma' => ['note = :v,', null];
        yield 'tuple is not a scalar target' => ['(note, tag) = (:v, :t)', null];
        yield 'joined update' => ['note = :v', null, 'UPDATE t JOIN x ON t.id = x.id SET '];
    }

    /** @dataProvider assignments */
    public function testOnlyCompleteOuterAssignmentsCanProveTheSource(
        string $set, ?array $expected, string $head = 'UPDATE t SET ',
    ): void {
        $result = (new StatementAnalyzer())->analyze(new StatementIr('update', 'write', $head . $set));
        self::assertSame($expected, $result->assignments);
        self::assertSame($expected === null ? null : isset($expected['TAG']), $result->writesAny(['tag']));
    }

    public function testAQualifiedMemberIsNotAClauseBoundary(): void
    {
        $sql = 'UPDATE t SET t.note = :v, t.returning = :tag WHERE t.limit = :old AND t.id = :id ORDER BY id';
        $result = (new StatementAnalyzer('mysql'))->analyze(new StatementIr('update', 'write', $sql));
        self::assertSame(['NOTE' => 'v', 'RETURNING' => 'tag'], $result->assignments);
        self::assertSame(['LIMIT' => ['old'], 'ID' => ['id']], $result->predicates);
    }

    public function testAnAliasCanAlsoNameACompositeColumn(): void
    {
        $write = new StatementIr('update', 'change', 'UPDATE t AS details SET details.note = :v WHERE details.id = :id');
        foreach (['portable', 'standard'] as $mode) {
            $result = (new StatementAnalyzer($mode))->analyze($write);
            self::assertNull($result->writesAny(['details']));
            self::assertNull($result->writesAny(['note']));
        }
        self::assertSame(['NOTE' => 'v'], (new StatementAnalyzer('mysql'))->analyze($write)->assignments);
    }

    public function testPostgresArrayElementsAreNotIndependentWherePredicates(): void
    {
        $write = new StatementIr('update', 'change', <<<'SQL'
            UPDATE t SET note = :v
            WHERE ARRAY[TRUE AND owner = :owner AND FALSE] IS NOT NULL AND id = :id
            SQL);
        self::assertSame(['ID' => ['id']], (new StatementAnalyzer('standard'))->analyze($write)->predicates);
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
        $mapper = new MapperIr('App\Example');
        $map = new ResultMapIr('Comment', 'App\Comment');
        $mapper->addStatement($statement);
        $mapper->addResultMap($map);
        $linked = (new MapperLinker())->link($mapper);
        self::assertNull((new CollectionCacheMutationPlanner($linked, []))->planCrudWhereOldRecovery(
            $statement, $map,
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
        self::assertEquals(['POST_ID' => false, 'BODY' => false], $result->assignmentGuards);
        self::assertSame(['POST_ID' => ['oldPost']], $result->predicates);
    }

    public function testAnAssignmentNeedsTheSameBindingWheneverItsTargetIsWritten(): void
    {
        $statement = $this->statement(<<<'XML'
            UPDATE comments SET
            <choose>
                <when test="move">body = #{comment.body}, post_id = #{comment.postId}</when>
                <otherwise>body = #{comment.body}, post_id = #{comment.otherId}</otherwise>
            </choose>
            WHERE id = #{comment.id}
            XML);
        $facts = (new StatementAnalyzer())->analyze($statement);
        self::assertSame([], $facts->assignmentGuards);
        self::assertSame(['BODY' => 'comment.body', 'POST_ID' => false], $facts->assignments);
        self::assertTrue($facts->writesAny(['post_id']));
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

    public function testAnIdListInTheOuterWhereDoesNotObscureUpdateTargets(): void
    {
        $ids = '<foreach collection="ids" item="id" separator=",">#{id}</foreach>';
        $analyzer = new StatementAnalyzer();
        foreach ([
            "WHERE post_id = #{post} AND id IN ({$ids}); /* end */",
            "<where>post_id = #{post} AND id IN ({$ids})</where>",
            "WHERE post_id = #{post} <if test=\"filter\">AND id IN ({$ids})</if>",
        ] as $tail) {
            $statement = $this->statement('UPDATE comments SET "body" = #{text}'
                . '<if test="move">, post_id = #{current}</if> ' . $tail);
            self::assertSame(['BODY' => false, 'POST_ID' => false], $analyzer->updateTargets($statement));
            self::assertSame([], $analyzer->analyze($statement)->predicates);
        }
    }

    public function testTargetsBeforeAnIdListRespectTheDialect(): void
    {
        $statement = $this->statement(<<<'XML'
            UPDATE comments AS c SET c.`body` = 'WHERE' /* WHERE */
            WHERE c.id IN <foreach collection="ids" item="id" open="(" close=")" separator=",">#{id}</foreach>
            XML);
        self::assertSame(['BODY' => false], (new StatementAnalyzer('mysql'))->updateTargets($statement));
        self::assertNull((new StatementAnalyzer())->updateTargets($statement));
    }

    public function testOnlyIdentifierSubstitutionAfterTheOuterWherePreservesKnownTargets(): void
    {
        $analyzer = new StatementAnalyzer();
        $prefix = 'UPDATE comments SET body = #{text} ';
        foreach ([
            'WHERE ${lookup} = #{id}',
            '<where><if test="filter">${lookup} = #{id} AND ${other} = 1</if></where>',
            '<choose><when test="filter">WHERE ${lookup} = #{id}</when><otherwise>WHERE id = 1</otherwise></choose>',
        ] as $predicate) {
            $statement = $this->statement($prefix . $predicate, 'identifier');
            self::assertSame(['BODY' => false], $analyzer->updateTargets($statement));
            self::assertSame([], $analyzer->analyze($statement)->predicates);
            self::assertNull($analyzer->updateTargets($this->statement($prefix . $predicate, 'raw')));
        }
        $quoted = $this->statement(<<<'SQL'
            UPDATE comments SET body = COALESCE(#{text}, '${lookup}') /* ${lookup} */ WHERE ${lookup} = #{id}
            SQL, 'identifier');
        self::assertSame(['BODY' => false], $analyzer->updateTargets($quoted));
        $masked = $this->statement('UPDATE comments <set><if test="fields.text">body = #{text},</if></set>'
            . ' WHERE ${lookup} = #{id}', 'identifier');
        self::assertSame(['BODY' => 'text'], $analyzer->updateTargets($masked));
        foreach ([
            '${column} = #{text} WHERE id = #{id}',
            'body = (SELECT name FROM posts WHERE ${lookup} = #{id}) WHERE id = 1',
            'body = #{text} <if test="move">, ${column} = 1</if> WHERE ${lookup} = #{id}',
            'body = #{text} /* WHERE */ , ${column} = 1 WHERE id = 1',
        ] as $set) {
            self::assertNull($analyzer->updateTargets($this->statement('UPDATE comments SET ' . $set, 'identifier')), $set);
        }
    }

    public function testLoopDelimitersAndEmptySqlParticipateInTargetAnalysis(): void
    {
        $prefix = 'UPDATE comments SET body = #{text} ';
        $loop = '<foreach collection="ids" item="k" open="WHERE id IN (" separator="," close=")" empty="%s">#{k}</foreach>';
        $analyzer = new StatementAnalyzer();
        foreach (['error', 'skip', 'null', 'WHERE 1 = 0'] as $empty) {
            $predicate = sprintf($loop, $empty);
            $statement = $this->statement($prefix . $predicate);
            self::assertSame(['BODY' => false], $analyzer->updateTargets($statement));
            self::assertSame([], $analyzer->analyze($statement)->predicates);
            $nested = $prefix . ', tag = (SELECT name FROM posts ' . $predicate . ') WHERE id = 1';
            self::assertNull($analyzer->updateTargets($this->statement($nested)));
        }
        foreach ([
            sprintf($loop, ', post_id = 1 WHERE id = 2'),
            sprintf(str_replace('open="WHERE', 'open=", post_id = 1 WHERE', $loop), 'error'),
        ] as $tail) {
            self::assertSame(['BODY' => false, 'POST_ID' => false], $analyzer->updateTargets($this->statement($prefix . $tail)));
        }
    }

    public function testEachBranchCanSupplyItsOwnWhereBeforeARepeatedPredicate(): void
    {
        $ids = '<foreach collection="ids" item="id" separator=",">#{id}</foreach>';
        $analyzer = new StatementAnalyzer();
        foreach ([
            '<if test="filter">WHERE id IN (' . $ids . ')</if>',
            '<choose><when test="filter">WHERE id IN (' . $ids . ')</when>'
                . '<otherwise>WHERE post_id = #{post}</otherwise></choose>',
            '<trim prefix="WHERE">id IN (' . $ids . ')</trim>',
        ] as $tail) {
            $statement = $this->statement('UPDATE comments SET body = #{text} ' . $tail);
            self::assertSame(['BODY' => false], $analyzer->updateTargets($statement));
            self::assertSame([], $analyzer->analyze($statement)->predicates);
        }
        $statement = $this->statement('UPDATE comments SET body = #{text} '
            . '<choose><when test="filter">WHERE id IN (' . $ids . ')</when>'
            . '<otherwise>, post_id = 1 WHERE id IN (' . $ids . ')</otherwise></choose>');
        self::assertSame(['BODY' => false, 'POST_ID' => false], $analyzer->updateTargets($statement));
    }

    public function testOnlyUpdateStatementsCanProveUpdateTargets(): void
    {
        $analyzer = new StatementAnalyzer();
        foreach (['INSERT INTO comments (body) VALUES (#{text})', 'DELETE FROM comments WHERE id = #{id}'] as $sql) {
            self::assertNull($analyzer->updateTargets($this->statement($sql)));
        }
    }

    public function testOnlyAnUnambiguousOuterWhereCanSeparateALoopFromTheAssignments(): void
    {
        $loop = '<foreach collection="ids" item="id" separator=",">#{id}</foreach>';
        foreach ([
            "SET body = 'WHERE' /* WHERE */ "
                . '<foreach collection="ids" item="id">, post_id = #{id}</foreach> WHERE id = 1',
            "SET body = (SELECT name FROM posts WHERE id IN ({$loop})) WHERE id = 1",
            "SET body = 1 <if test=\"byId\">WHERE id IN </if>{$loop}",
            'SET body = 1 <choose><when test="byId">WHERE id IN (' . $loop . ')</when>'
                . '<otherwise><foreach collection="ids" item="id">, post_id = #{id}</foreach></otherwise></choose>',
            'SET body = 1 <if test="byId">, post_id = (' . $loop . ') WHERE id = 1</if>',
            "SET body = 1 WHERE id IN ({$loop}); UPDATE comments SET post_id = 2",
            'SET body = 1 WHERE id IN (' . str_replace('separator=","', 'separator=";"', $loop) . ')',
        ] as $sql) {
            $statement = $this->statement('UPDATE comments ' . $sql);
            self::assertNull((new StatementAnalyzer())->updateTargets($statement), $sql);
        }
    }

    public function testTheAlternativeLimitOnlyAllowsOmittingPredicatesAfterWhere(): void
    {
        $assignments = $conditions = '';
        for ($i = 0; $i < 6; ++$i) {
            $assignments .= '<if test="set' . $i . '">, f' . $i . ' = 1</if>';
            $conditions .= '<if test="by' . $i . '"> AND f' . $i . ' = 1</if>';
        }
        $analyzer = new StatementAnalyzer();
        $prefix = 'UPDATE comments SET body = #{body} ';
        self::assertSame(['BODY' => false], $analyzer->updateTargets($this->statement($prefix . 'WHERE id = 1' . $conditions)));
        foreach (['', 'id = 1'] as $mandatory) {
            $where = '<if test="filter"><where>' . $mandatory . $conditions . '</where></if>';
            self::assertSame(['BODY' => false], $analyzer->updateTargets($this->statement($prefix . $where)));
            $nested = $prefix . ', note = (SELECT name FROM posts ' . $where . ') WHERE id = 1';
            self::assertNull($analyzer->updateTargets($this->statement($nested)));
        }
        self::assertNull($analyzer->updateTargets($this->statement($prefix . $assignments . ' WHERE id = 1')));
    }

    public function testDynamicPredicatesDoNotUseUpTheBudgetForAssignmentVariants(): void
    {
        $sql = 'UPDATE comments SET body = #{body} ';
        for ($i = 0; $i < 5; ++$i) {
            $sql .= '<if test="set' . $i . '">, f' . $i . ' = 1</if>';
        }
        $list = 'id IN (<foreach collection="ids" item="id" separator=",">#{id}</foreach>)';
        $open = '<foreach collection="ids" item="id" open="WHERE id IN (" separator="," close=")">#{id}</foreach>';
        $choice = '<choose><when test="filter">' . $open . '</when><otherwise>WHERE ${lookup} = #{id}</otherwise></choose>';
        $analyzer = new StatementAnalyzer();
        foreach ([
            '<where>' . $list . '</where>',
            '<where><if test="filter">' . $list . '</if></where>',
            '<if test="filter">WHERE ${lookup} = #{id}</if>',
            $open,
            $choice,
        ] as $predicate) {
            $statement = $this->statement($sql . ' ' . $predicate, 'identifier');
            self::assertEquals(
                ['BODY' => false, 'F0' => false, 'F1' => false, 'F2' => false, 'F3' => false, 'F4' => false],
                $analyzer->updateTargets($statement),
                $predicate,
            );
        }
        $extra = str_replace('<otherwise>WHERE', '<otherwise>, post_id = 1 WHERE', $choice);
        self::assertNull($analyzer->updateTargets($this->statement($sql . ' ' . $extra, 'identifier')));
        $subquery = $sql . ', note = (SELECT name FROM posts <where>' . $list . '</where>) WHERE id = 1';
        self::assertNull($analyzer->updateTargets($this->statement($subquery)));
    }

    public function testFlatFieldMaskNeedsNoEnumerationOfSubsets(): void
    {
        $fields = '';
        for ($i = 0; $i < 64; $i++) {
            $fields .= '<if test="fields.f' . $i . '">f' . $i . ' = #{value},</if>';
        }
        $statement = $this->statement('UPDATE comments <set>' . $fields . '</set> WHERE id = #{id}');
        $result = (new StatementAnalyzer())->analyze($statement);
        self::assertCount(64, $result->assignmentGuards);
        self::assertSame('f63', $result->assignmentGuards['F63']);
        self::assertSame('value', $result->assignments['F63']);
        self::assertFalse($result->writesAny(['post_id']));
        self::assertSame(['ID' => ['id']], $result->predicates);
    }

    public function testEachConditionalAssignmentResolvesAgainstTheOuterUpdate(): void
    {
        $statement = $this->statement(<<<'XML'
            WITH ids AS (SELECT id FROM history WHERE post_id = #{other})
            UPDATE app.comments AS c
            <set>
                <if test="fields.text">c.body = #{body},</if>
                <if test="fields.move">c.post_id = #{current},</if>
            </set>
            WHERE c.post_id = #{old} AND c.id IN (SELECT id FROM ids)
            XML);
        $analyzer = new StatementAnalyzer('mysql');
        $result = $analyzer->analyze($statement);
        self::assertSame('app.comments', $result->table);
        self::assertSame(['BODY' => 'body', 'POST_ID' => 'current'], $result->assignments);
        self::assertSame(['BODY' => 'text', 'POST_ID' => 'move'], $result->assignmentGuards);
        self::assertSame($result->assignmentGuards, $analyzer->updateTargets($statement));
        self::assertSame(['POST_ID' => ['old']], $result->predicates);
    }

    public function testProvingTargetsDoesNotMakeAnOptionalPredicateACollectionKey(): void
    {
        $statement = $this->statement(<<<'XML'
            UPDATE comments <set><if test="fields.text">body = #{body},</if></set>
            <where><if test="byPost">post_id = #{post}</if></where>; /* end */
            XML);
        $analyzer = new StatementAnalyzer();
        self::assertSame(['BODY' => 'text'], $analyzer->updateTargets($statement));
        self::assertSame([], $analyzer->analyze($statement)->predicates);
    }

    public function testTwoFieldsWritingOneColumnCannotProveASingleGuardOrSource(): void
    {
        $clear = '<if test="fields.clear">c.post_id = NULL,</if>';
        $move = '<if test="fields.move">c.post_id = #{current},</if>';
        $analyzer = new StatementAnalyzer('mysql');
        foreach ([$clear . $move, $move . $clear] as $parts) {
            $statement = $this->statement('UPDATE comments AS c <set>' . $parts . '</set> WHERE c.id = #{id}');
            $facts = $analyzer->analyze($statement);
            self::assertSame(['POST_ID' => false], $facts->assignments);
            self::assertSame(['POST_ID' => false], $facts->assignmentGuards);
            self::assertSame(['POST_ID' => false], $analyzer->updateTargets($statement));
        }
    }

    public function testAFieldMaskDoesNotRequireEnumeratingLargeOrRepeatedPredicates(): void
    {
        $fields = $conditions = '';
        for ($i = 0; $i < 64; ++$i) {
            $fields .= '<if test="fields.f' . $i . '">f' . $i . ' = #{value},</if>';
            $conditions .= '<if test="by' . $i . '"> AND f' . $i . ' = #{old}</if>';
        }
        $loop = 'id IN <foreach collection="ids" item="id" open="(" close=")" separator=",">#{id}</foreach>';
        foreach ([
            '<where>' . $conditions . '</where>;',
            '<where>id = #{id}' . $conditions . '; /* end */</where>',
            '<where>' . $loop . '</where>;',
            '<where>' . $loop . ';</where>',
            '<where>' . $loop . '</where> AND post_id = #{post}',
            'WHERE ' . $loop . ';',
        ] as $tail) {
            $statement = $this->statement('UPDATE comments <set>' . $fields . '</set> ' . $tail);
            $targets = (new StatementAnalyzer())->updateTargets($statement);
            self::assertNotNull($targets);
            self::assertCount(64, $targets);
            self::assertSame('f63', $targets['F63']);
        }
    }

    public static function unsafeTails(): iterable
    {
        yield 'extra assignment before where' => [', post_id = #{current} <where>id = #{id}</where>;'];
        yield 'extra assignment if where disappears' => ['<where><if test="byId">id = #{id}</if></where>, post_id = #{current}'];
        yield 'second statement' => ['<where>id = #{id}</where>; UPDATE comments SET post_id = #{current}'];
        yield 'second statement in branch' => ['<where>id = #{id}<if test="move">; UPDATE comments SET post_id = #{current}</if></where>'];
        yield 'executable comment' => ['<where>id = #{id}</where> /*! LIMIT 1 */'];
        $loop = '<foreach collection="ids" item="id" separator=",">#{id}</foreach>';
        yield 'extra target before loop' => [', post_id = #{current} <where>id IN (' . $loop . ')</where>;'];
        yield 'second statement after loop' => ['<where>id IN (' . $loop . '); UPDATE comments SET post_id = #{current}</where>'];
        yield 'statement boundary before loop' => [
            '<where>id = #{id}; UPDATE comments SET post_id = #{current} WHERE id IN (' . $loop . ')</where>',
        ];
        yield 'statement boundary inside loop' => [
            '<where>id IN (' . str_replace('separator=","', 'separator=";"', $loop) . ')</where>',
        ];
    }

    /** @dataProvider unsafeTails */
    public function testTheWholeTailMustAgreeWithTheMaskedTargets(string $tail): void
    {
        $statement = $this->statement('UPDATE comments <set><if test="fields.text">body = #{body},</if></set> ' . $tail);
        self::assertNull((new StatementAnalyzer('mysql'))->updateTargets($statement));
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
        self::assertNotEmpty((new StubGenerator())->generate($mapping)->all());
    }
}
