<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;
use Test\Support\Interfaces\ScalarReturnRepository;

final class MappingCompilerTest extends TestCase
{
    private const string XML = __DIR__ . '/../fixtures/xml/';

    public function testPartialValidationRetainsTheExplicitKeyRecipientForCompilation(): void
    {
        $compiler = new MappingCompiler();
        $xml = file_get_contents(self::XML . 'codegen/codegen-user-keyproperty-param.xml');
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler->validateDraft($draft);
        $mapping = $compiler->compileDraft($draft);
        $key = $mapping->mapper->getStatement('insertUser')->getSelectKey();
        self::assertSame('user', $key->getKeyParam());
        self::assertSame('id', $key->getKeyProperty());
        self::assertTrue($mapping->symbols->transactionAccess);
        $generator = new StubGenerator();
        self::assertSame($generator->generate($compiler->compileXml($xml)), $generator->generate($mapping));
    }

    public function testCompilerSealsEntireMappingAfterLinking(): void
    {
        $xml = file_get_contents(self::XML . 'codegen/codegen-criteria.xml');
        $mapper = (new MappingCompiler())->compileXml($xml)->mapper;
        $statement = $mapper->getStatement('findUsers');
        self::assertSame($mapper->getInterface()->methods['findUsers'], $statement->getMethodSignature());
        self::assertNotEmpty($statement->getParamOrder());
        self::assertInstanceOf(SelectOptionsIr::class, $statement->select);
        self::assertNull($statement->insert);
        self::assertSame('UserCriteria', $statement->select->criteriaId);
        foreach ([
            fn() => $mapper->setProfile('other'),
            fn() => $statement->addParam(new ParamIr('extra', 9)),
            fn() => $mapper->getResultMap('UserMap')->setCache('read_only', 'new'),
            fn() => $mapper->getCriteria('UserCriteria')->addField($mapper->getCriteria('UserCriteria')->getField('id')),
        ] as $modify) {
            try {
                $modify();
                self::fail('Compiled mapping was mutable');
            } catch (\LogicException $error) {
                self::assertStringContainsString('sealed', $error->getMessage());
            }
        }
    }

    public function testProfilesAndRepeatedGenerationAreIndependent(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $xml = file_get_contents(self::XML . 'profile/profile-select.xml');
        $pg = $compiler->compileXml($xml, profile: 'pg');
        $snapshot = serialize($pg);
        $files = $generator->generate($pg);
        $default = $compiler->compileXml($xml);
        self::assertNotSame($files, $generator->generate($default));
        self::assertSame($files, $generator->generate($pg));
        self::assertSame($snapshot, serialize($pg));
        self::assertStringContainsString('users_pg', $pg->mapper->getStatement('getUser')->getSql());
        self::assertStringNotContainsString('users_pg', $default->mapper->getStatement('getUser')->getSql());
    }

    public function testAttributeAndXmlStatementsAreBuiltWithTheSameOptions(): void
    {
        $compiler = new MappingCompiler();
        $mapper = $compiler->compileAttributes(ScalarReturnRepository::class)->mapper;
        self::assertTrue($mapper->isSealed());
        self::assertInstanceOf(SelectOptionsIr::class, $mapper->getStatement('getUserName')->select);
        $bulk = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-bulk-upsert.xml'))->mapper;
        $pg = $bulk->getStatement('upsertUserPg');
        self::assertNull($pg->select);
        self::assertInstanceOf(InsertOptionsIr::class, $pg->insert);
        self::assertSame('pg', $pg->insert->upsertDialect);
        self::assertSame('id', $pg->insert->returning);
        self::assertSame(['email', 'name'], $pg->insert->upsertUpdateColumns);
    }

    public function testGraphUsesBoundArgumentsAndPreservesDependencyOrder(): void
    {
        $xml = file_get_contents(self::XML . 'e2e/e2e-user-projects.xml');
        $compiler = new MappingCompiler();
        $compiled = $compiler->compileXml($xml);
        $graph = $compiled->writeGraph;
        $update = $compiled->mapper->getStatement('updateUser');
        self::assertSame(['user', 'fields'], $update->getParamOrder());
        self::assertSame(['UserMap' => true], $graph->partialRelationUpdates);
        $relation = $compiled->mapper->getResultMap('UserMap')->getCollections()[0];
        $operations = $graph->owned['UserMap'];
        self::assertSame([$relation], $operations['insert_after']);
        self::assertSame([$relation], $operations['update_after']);
        self::assertSame([$relation], $operations['delete_before']);
        self::assertSame([], $operations['insert_before']);
        self::assertSame([], $operations['delete_after']);
        $generator = new StubGenerator();
        $php = implode("\n", $generator->generate($compiled));
        self::assertSame(1, substr_count($php, 'function updateUserGraphFields('));
        self::assertNotSame($graph, $compiler->compileXml($xml)->writeGraph);
    }

    public function testGraphHelperNamesAndOrphanPathsMatchTheEmittedMethods(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $lookup = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-user-entity-cache-readwrite.xml'));
        self::assertSame(['insertUser' => 'executeInsertUserDml'], $lookup->writeGraph->dmlHelpers);
        $source = implode("\n", $generator->generate($lookup));
        self::assertSame(1, substr_count($source, 'function executeInsertUserDml('));

        $orphan = $compiler->compileXml(file_get_contents(
            self::XML . 'codegen/codegen-relation-orphan-removal-by-owner-collection-cache.xml',
        ));
        self::assertSame([], $orphan->writeGraph->orphanItems);
        self::assertSame('projects', $orphan->writeGraph->orphanOwners['UserMap'][0]->getProperty());
        $source = implode("\n", $generator->generate($orphan));
        self::assertSame(1, substr_count($source, 'function deleteUserProjectsOrphansByOwner('));
    }

    public function testResolvingStatementsTracksDraftChangesInDeclarationOrder(): void
    {
        $mapper = (new MappingCompiler())->validateXml(<<<'XML'
            <mapper namespace="App\Weather">
              <select id="first" profile="pg" resultType="int">SELECT 1</select>
              <select id="second" resultType="int">SELECT 2</select>
            </mapper>
            XML);
        self::assertSame(['second'], array_keys($mapper->getStatements()));
        self::assertNull($mapper->getStatement('first'));
        $mapper->setProfile('pg');
        $pg = $mapper->getStatement('first');
        self::assertSame('SELECT 1', $pg->getSql());
        self::assertSame(['first', 'second'], array_keys($mapper->getStatements()));
        $fallback = new StatementIr('select', 'first', 'SELECT 3');
        $mapper->addStatement($fallback);
        self::assertSame($pg, $mapper->getStatements()['first']);
        $mapper->setProfile('mysql');
        self::assertSame($fallback, $mapper->getStatements()['first']);
        $mysql = new StatementIr('select', 'first', 'SELECT 4');
        $mysql->setProfile('mysql');
        $mapper->addStatement($mysql);
        self::assertSame($mysql, $mapper->getStatement('first'));
        self::assertSame($mysql, $mapper->getStatements()['first']);
        $mapper->setProfile(null);
        self::assertSame($fallback, $mapper->getStatement('first'));
        $mapper->seal();
        self::assertTrue($pg->isSealed());
        self::assertTrue($mysql->isSealed());
        self::assertSame($fallback, $mapper->getStatement('first'));
        self::assertSame(['first', 'second'], array_keys($mapper->getStatements()));
    }

    public function testDirectParserStillSupportsComposition(): void
    {
        $partial = (new MappingCompiler())->validateXml('<mapper namespace="App\Partial"/>');
        self::assertFalse($partial->isSealed());
        $partial->setProfile('pg');
        self::assertSame('pg', $partial->getProfile());
    }

    public function testReadPlansResolveModifierArgumentsBeforeRendering(): void
    {
        $compiler = new MappingCompiler();
        $combined = $compiler->compileXml(file_get_contents(self::XML . 'e2e/e2e-pessimistic-lock.xml'));
        $page = $combined->reads->statements['pageForShare'];
        self::assertSame(['criteria' => 'criteria', 'pagination' => 'page'], $page->modifiers);
        self::assertSame($combined->bindings['pageForShare']->modifiers, $page->modifiers);
        self::assertTrue($page->pageWithCriteria);

        $projection = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-projection.xml'));
        $stats = $projection->reads->statements['findUserStats'];
        self::assertSame(['projection' => 'projection'], $stats->modifiers);
        self::assertSame($projection->bindings['findUserStats']->modifiers, $stats->modifiers);
        self::assertFalse($stats->pageWithCriteria);
    }

    public function testMissingModifierInterfaceIsReportedDuringCompilation(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Pagination requires interface method for find');
        (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="App\Paging">
  <pagination id="Page"/>
  <select id="find" resultType="array" pagination="Page">SELECT 1</select>
</mapper>
XML);
    }

    public function testReadPlansRespectStreamsIdentityAndFetchProfiles(): void
    {
        $compiler = new MappingCompiler();
        $stream = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-user-stream.xml'))->reads;
        self::assertTrue($stream->statements['streamUsers']->stream);
        self::assertFalse($stream->statements['streamUsers']->tracksIdentity);
        self::assertTrue($stream->statements['streamManagedUsers']->rowTransaction);
        self::assertNull($stream->statements['streamUsernames']->map);
        $xml = file_get_contents(self::XML . 'codegen/codegen-fetch-profile.xml');
        $detail = $compiler->compileXml($xml, fetchProfile: 'detail')->reads->statements['getUser'];
        $default = $compiler->compileXml($xml)->reads->statements['getUser'];
        self::assertNull($default->relations);
        self::assertSame('getProfileByUserId', $detail->relations->selects[0]->query->select->getId());
        self::assertFalse($detail->cursor);
        self::assertFalse($detail->rowTransaction);
        $joined = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-post-nested.xml'));
        $read = $joined->reads->statements['findPostsByUser'];
        self::assertTrue($read->cursor);
        self::assertSame([0, 1, 2], array_column($read->relations->deferred, 'id'));
        self::assertStringNotContainsString('$relIndex', serialize($read));
    }

    public function testOneDraftPerProfileAndRepeatableGeneration(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Switching">
  <select id="read" resultType="array">SELECT 1</select>
  <select id="read" resultType="array" profile="pg">SELECT 2</select>
</mapper>
XML;
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $first = (new MappingCompiler())->compileDraft($parser->parseDraft($xml));
        $initial = $generator->generate($first);
        self::assertStringContainsString('SELECT 1', implode('', $initial));

        $draft = $parser->parseDraft($xml);
        $draft->mapper->setProfile('pg');
        $pg = (new MappingCompiler())->compileDraft($draft);
        self::assertStringContainsString('SELECT 2', implode('', $generator->generate($pg)));
        self::assertSame($initial, $generator->generate((new MappingCompiler())->compileDraft($parser->parseDraft($xml))));
        self::assertSame($initial, $generator->generate($first));
    }

    public function testConflictingOptionsIncludeStatementAndLocation(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessageMatches('/resultType cannot be combined with resultMap.*readOne.*line 2/');
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="App\Example">
              <select id="readOne" resultType="int" resultMap="One">SELECT 1</select>
            </mapper>
            XML);
    }
}
