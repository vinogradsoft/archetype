<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;
use Test\Support\Interfaces\ScalarReturnRepository;

final class MappingCompilerTest extends TestCase
{
    private const string XML = __DIR__ . '/../fixtures/xml/';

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

    public function testDirectParserStillSupportsComposition(): void
    {
        $partial = (new MapperXmlParser())->parseString('<mapper namespace="App\Partial"/>');
        self::assertFalse($partial->isSealed());
        $partial->setProfile('pg');
        self::assertSame('pg', $partial->getProfile());
    }

    public function testConflictingOptionsIncludeStatementAndLocation(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessageMatches('/resultType cannot be combined with resultMap.*readOne.*line 2/');
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="App\Example">
              <select id="readOne" resultType="int" resultMap="One">SELECT 1</select>
            </mapper>
            XML);
    }
}
