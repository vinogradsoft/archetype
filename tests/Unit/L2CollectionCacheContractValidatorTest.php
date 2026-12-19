<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCacheContractValidator;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class L2CollectionCacheContractValidatorTest extends TestCase
{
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
        yield 'dollar string' => ['body = $tag$where$tag$, post_id'];
        yield 'nested block comment' => ['body = #{body} /* outer /* inner */ WHERE tag */ , post_id'];
    }

    /** @dataProvider ownerAssignments */
    public function testRejectsEquivalentMovesWithoutAPreviousOwner(string $left): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Post::comments.*updateComment/');
        $this->generateUpdate("{$left} = #{post_id}");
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
        $mapper = (new MapperXmlParser())->parseString($xml);
        $context = new GeneratorContext();
        $cache = (new L2CollectionCachePlanner($context))->plan($mapper);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Post::comments');
        (new L2CollectionCacheContractValidator($context))->assertStatementContracts($mapper, $cache);
    }

    public function testFieldNameAloneCannotGuardAnAssignmentToTheOwner(): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields-guarded.xml');
        $xml = str_replace('body = #{comment.body}', 'body = #{comment.body}, "post_id" = #{comment.postId}', $source);
        $mapper = (new MapperXmlParser())->parseString($xml);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Post::comments.*updateComment/');
        (new StubGenerator())->generate($mapper);
    }

    private function generateUpdate(string $assignments): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-physical-mutation.xml');
        $xml = str_replace(
            ['body = #{body}, post_id = #{post_id}', 'cacheUsage="read_only"', 'id="CommentMap"'],
            [$assignments, 'cacheUsage="read_write"', 'id="CommentMap" cacheUsage="read_write" cacheRegion="comments.quoted"'],
            $source
        );
        (new StubGenerator())->generate((new MapperXmlParser())->parseString($xml));
    }

    private function validateFixture(string $fixture): void
    {
        $mapper = (new MapperXmlParser())->parseFile(
            dirname(__DIR__) . "/fixtures/xml/codegen/codegen-post-select-collection-cache-{$fixture}.xml"
        );
        $context = new GeneratorContext();
        $plan = (new L2CollectionCachePlanner($context))->plan($mapper);
        (new L2CollectionCacheContractValidator($context))->assertStatementContracts($mapper, $plan);
    }
}
