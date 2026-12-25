<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Linking\MapperLinker;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Planning\L2CollectionCachePlanner;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

final class L2CollectionCacheContractValidatorTest extends TestCase
{
    public static function ownedUpserts(): iterable
    {
        yield 'with collection cache' => ['codegen/codegen-relation-insert-batch-collection-cache.xml'];
        yield 'owned graph without collection cache' => ['write-graph/write-graph-insert-batch.xml'];
    }

    private static function batchUpsert(string $fixture): string
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/' . $fixture);
        return substr($xml, 0, strpos($xml, '<insert id="insertProjectsBatch"')) . <<<'XML'
          <insert id="insertProjectsBatch" bulkParam="items" upsert="pg" upsertConflict="id">
            INSERT INTO projects (id, user_id, name) VALUES (#{items.id}, #{items.userId}, #{items.name})
          </insert>
        </mapper>
        XML;
    }

    /** @dataProvider ownedUpserts */
    public function testOwnedBatchCannotConfirmEachProposedChildAfterConflict(string $fixture): void
    {
        try {
            (new MappingCompiler())->compileXml(self::batchUpsert($fixture));
            self::fail('The aggregate result cannot confirm each child snapshot');
        } catch (MappingException $error) {
            self::assertSame('insertProjectsBatch', $error->statementId);
            self::assertStringContainsString('insertBatch', $error->description);
            self::assertStringContainsString('UPSERT', $error->description);
        }
    }

    public function testMappedUpsertCannotDeferAllBulkEffectsUntilTheLastItemSucceeds(): void
    {
        $xml = str_replace(
            ['insertBatch="insertProjectsBatch"', 'insertBatchParam="items"', 'id="ProjectMap"'],
            ['', '', 'id="ProjectMap" insert="insertProjectsBatch"'],
            self::batchUpsert('codegen/codegen-relation-insert-batch-collection-cache.xml'),
        );
        try {
            (new MappingCompiler())->compileXml($xml);
            self::fail('A failure after a committed first item could leave a stale cached collection');
        } catch (MappingException $error) {
            self::assertSame('insertProjectsBatch', $error->statementId);
            self::assertStringContainsString('bulkParam', $error->description);
            self::assertStringContainsString('cached collections', $error->description);
        }
    }

    public static function shiftedBulkKeys(): iterable
    {
        yield 'different row' => ['#{items.id}', '#{items.id} + 1', 'WHERE column'];
        yield 'different item property' => ['#{items.id}', '#{items.userId}', 'WHERE column'];
        yield 'replacement identity' => ['SET user_id = #{items.userId}', 'SET id = #{items.id} + 1, user_id = #{items.userId}', 'SET column'];
        yield 'different owner' => ['#{items.userId}', '#{items.userId} + 1', 'SET column'];
        yield 'owner from the row id' => ['#{items.userId}', '#{items.id}', 'SET column'];
    }

    /** @dataProvider shiftedBulkKeys */
    public function testCachedBulkMoveRequiresThePreparedKeysInTheActualSql(string $path, string $expression, string $reason): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/examples/cache-writes.xml');
        try {
            (new MappingCompiler())->compileXml(str_replace($path, $expression, $xml));
            self::fail('The written row or its new list can differ from the prepared eviction keys');
        } catch (MappingException $error) {
            self::assertSame('moveProjects', $error->statementId);
            self::assertStringContainsString('projects', $error->description);
            self::assertStringContainsString($reason, $error->description);
        }
    }

    public static function sharedColumns(): iterable
    {
        yield 'ambiguous A B A stays ambiguous' => ['first,other,again', '', null];
        yield 'read map after ambiguous writes' => ['first,other,again', '<result property="readKey" column="region_ref"/>', 'readKey'];
        yield 'same write through two statements' => ['first,again', '', 'tenant.code'];
        yield 'unrelated write type is ignored' => ['first,unrelated', '', 'tenant.code'];
        yield 'read and write disagree' => ['first', '<result property="readKey" column="region_ref"/>', null];
        yield 'read prefix differs from physical prefix' => [
            'first', '<embeddable property="tenant" map="Region" columnPrefix="alias_"/>', 'tenant.code',
        ];
    }

    /** @dataProvider sharedColumns */
    public function testCompatibleWritesAreCombinedBeforeTheReadAliases(string $updates, string $read, ?string $path): void
    {
        $draft = (new MapperXmlParser())->parseDraft(<<<XML
            <mapper namespace="App\Regions">
              <embeddableMap id="Region" type="App\Region"><result property="code" column="ref"/></embeddableMap>
              <resultMap id="Owner" type="App\Owner">
                <id property="id" column="region_ref"/>
                <collection property="items" select="listItems" column="{filter=region_ref}"
                            cacheUsage="read_only" cacheRegion="items"/>
              </resultMap>
              <resultMap id="Item" type="App\Item" update="{$updates}">
                <id property="id" column="item_id"/>
                {$read}
              </resultMap>
              <writeMap id="A" type="\\App\Item"><embeddable property="tenant" map="Region" columnPrefix="region_"/></writeMap>
              <writeMap id="B" type="App\Item"><field property="foreignKey" column="region_ref"/></writeMap>
              <writeMap id="C" type="App\Another"><field property="foreignKey" column="region_ref"/></writeMap>
              <select id="listItems" resultMap="Item">SELECT item_id FROM items WHERE region_ref = #{filter}</select>
              <update id="first" writeMap="A">UPDATE items SET region_ref = #{region_ref}</update>
              <update id="other" writeMap="B">UPDATE items SET region_ref = #{region_ref}</update>
              <update id="again" writeMap="A">UPDATE items SET region_ref = #{region_ref}</update>
              <update id="unrelated" writeMap="C">UPDATE items SET region_ref = #{region_ref}</update>
            </mapper>
            XML);
        $linked = (new MapperLinker())->link($draft->mapper);
        $plan = (new L2CollectionCachePlanner())->plan($linked);
        $relation = $plan->relations['App\Owner::items'];
        self::assertSame(['filter' => 'id'], $relation['ownerProperties']);
        self::assertSame($path === null ? null : ['filter' => $path], $relation['targetProperties']);
    }

    public static function validMappings(): iterable
    {
        yield 'dynamic-fields' => ['dynamic-fields'];
        yield 'dynamic-fields-guarded' => ['dynamic-fields-guarded'];
        yield 'graph-fields-guarded' => ['graph-fields-guarded'];
        yield 'owner-dynamic-guarded' => ['owner-dynamic-guarded'];
        yield 'owner-dynamic-lookup' => ['owner-dynamic-lookup'];
        yield 'owner-dynamic-where' => ['owner-dynamic-where'];
        yield 'owner-write-map' => ['owner-write-map'];
        yield 'write-map-alias-where' => ['write-map-alias-where'];
        yield 'target-write-map' => ['target-write-map'];
        yield 'write-map-object-where' => ['write-map-object-where'];
    }

    /** @dataProvider validMappings */
    public function testValidatorAcceptsDeterministicMutations(string $fixture): void
    {
        $this->validateFixture($fixture);
        $this->addToAssertionCount(1);
    }

    public function testValidatorRejectsStaticWriteMapPhysicalKeyMutationWithoutOldKeySource(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleWriteMapPhysicalMutationCache\\Post::comments' requires deterministic collection-key invalidation for target update without deterministic old-key source."
        );

        $this->validateFixture('write-map-physical-mutation');
    }

    public function testValidatorRejectsUnrecoverableTargetReparentWithoutOldKeySource(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleUnrecoverableReparentCache\\Post::comments' requires deterministic collection-key invalidation for target update without deterministic old-key source."
        );

        $this->validateFixture('unrecoverable-reparent');
    }

    public static function ownerAssignments(): iterable
    {
        yield 'plain' => ['post_id'];
        yield 'quoted' => ['"post_id"'];
        yield 'quoted alias' => ['c."post_id"'];
        yield 'backticks' => ['`post_id`'];
        yield 'brackets' => ['[post_id]'];
        yield 'comment before equals' => ['post_id /* fk */'];
        yield 'misleading keyword' => ['/* where */ post_id'];
        yield 'subquery' => ['body = (SELECT body FROM comments WHERE id = 1), post_id'];
        yield 'quoted case' => ['"POST_ID"'];
        yield 'dollar string' => ['body = $tag$where$tag$, post_id', SqlDialect::PgSql];
        yield 'nested block comment' => ['body = #{body} /* outer /* inner */ WHERE tag */ , post_id', SqlDialect::PgSql];
    }

    /** @dataProvider ownerAssignments */
    public function testRejectsEquivalentMovesWithoutAPreviousOwner(string $left, ?SqlDialect $dialect = null): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Post::comments.*updateComment/');
        $this->generateUpdate("{$left} = #{post_id}", $dialect);
    }

    public static function unchangedOwners(): iterable
    {
        yield 'literal' => ["body = 'post_id = 7'"];
        yield 'comment' => ['body = #{body} /* post_id = 7 */'];
        yield 'nested predicate' => ['body = (SELECT body FROM comments WHERE post_id = 7)'];
        yield 'expression' => ["body = CASE WHEN post_id = 7 THEN 'a' ELSE 'b' END"];
    }

    /** @dataProvider unchangedOwners */
    public function testReadsOfKeyAreNotAssignments(string $assignments): void
    {
        $this->generateUpdate($assignments);
        $this->addToAssertionCount(1);
    }

    public static function unprovenOldKeys(): iterable
    {
        yield 'optional' => ['<if test="comment.oldPostId != null"> AND post_id = #{old_post_id}</if>'];
        yield 'conditional' => ['<choose><when test="comment.oldPostId != null"> AND post_id = #{old_post_id}</when><otherwise> AND id > 0</otherwise></choose>'];
        yield 'scope' => ['AND EXISTS (SELECT 1 FROM history WHERE post_id = #{old_post_id})'];
        yield 'read alias is not the written column' => ['AND post_owner_ref = #{old_post_id}'];
        yield 'property name is not the written column' => ['AND postId = #{old_post_id}'];
        yield 'alternatives disagree on old value' => ['AND (post_id = #{old_post_id} OR post_id = #{id})'];
        yield 'other alias' => ['AND other.post_id = #{old_post_id}'];
        yield 'other token in comment' => ['AND id != #{old_post_id} /* post_id = :old_post_id */'];
        yield 'current alias' => ['AND post_id = #{post_id}'];
        yield 'transformation' => ['AND post_id = #{old_post_id} + 1'];
        yield 'disjunction' => ['OR post_id = #{old_post_id}'];
        yield 'computed boolean' => ['AND (post_id = #{old_post_id} AND id > 0) = (0)'];
    }

    /** @dataProvider unprovenOldKeys */
    public function testUnsupportedPredicatesCannotJustifyAnUnconditionalMove(string $predicate): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-alias-where.xml');
        $xml = str_replace('AND post_id = #{old_post_id}', $predicate, $source);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Post::comments');
        (new MappingCompiler())->compileXml($xml);
    }

    public function testTheLinkedProjectionIdentifiesTheWrittenColumnWithoutAWriteMap(): void
    {
        $input = file_get_contents(dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-lookup-alias.xml');
        $xml = str_replace(' writeMap="CommentWrite" writeParam="comment"', '', $input);
        $plan = (new MappingCompiler())->compileXml($xml);
        foreach ([$plan->dml('updateComment')->direct->targets[0], $plan->writes->operations['CommentMap']->update->evictions[0]] as $move) {
            self::assertContains('postId', $move->maskFields['postId'] ?? []);
            self::assertSame(['postId' => 'post_owner_ref'], $move->lookup->rowColumns);
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches("/Post::comments.*SET.*'post_id'.*updateComment/");
        (new MappingCompiler())->compileXml(str_replace('post_id = #{comment.postId}', 'post_id = #{comment.body}', $xml));
    }

    public function testFieldNameAloneCannotGuardAnAssignmentToTheOwner(): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields-guarded.xml');
        $xml = str_replace('body = #{comment.body}', 'body = #{comment.body}, "post_id" = #{comment.postId}', $source);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Post::comments.*updateComment/');
        (new MappingCompiler())->compileXml($xml);
    }

    private function generateUpdate(string $assignments, ?SqlDialect $dialect = null): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-physical-mutation.xml');
        $xml = str_replace(
            ['body = #{body}, post_id = #{post_id}', 'cacheUsage="read_only"', 'id="CommentMap"'],
            [$assignments, 'cacheUsage="read_write"', 'id="CommentMap" cacheUsage="read_write" cacheRegion="comments.quoted"'],
            $source
        );
        (new StubGenerator())->generate((new MappingCompiler())->compileXml($xml, dialect: $dialect));
    }

    private function validateFixture(string $fixture): void
    {
        (new MappingCompiler())->compileFile(
            dirname(__DIR__) . "/fixtures/xml/codegen/codegen-post-select-collection-cache-{$fixture}.xml"
        );
    }
}
