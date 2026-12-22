<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Generated\Bounds\BoundsRegistry;
use Test\Generated\Bounds\EntryFilter;
use Test\Generated\Bounds\OtherPage;
use Test\Generated\Bounds\Page;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenPaginationIntegrationTest extends TestCase
{
    public function testPaginationClassAndSelectWiringAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-pagination.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $paginationPath = 'Archetype/Codegen/Pagination/ExamplePagination/UserPage.php';
        $this->assertArrayHasKey($paginationPath, $files);
        $paginationCode = $files[$paginationPath];
        $this->assertStringContainsString('final class UserPage', $paginationCode);
        $paginationClass = GeneratedNames::queryClass($mapping->mapper->getNamespace(), 'UserPage');
        $pagination = new GeneratedClassSource($paginationCode, $paginationClass);
        foreach (['page', 'limit', 'offset', 'apply'] as $method) {
            self::assertTrue($pagination->hasMethod($method), $paginationClass . '::' . $method);
        }

        $dataAccessPath = 'Archetype/Codegen/Pagination/ExamplePagination/ExamplePaginationDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        $methodBlock = $dataAccess->publicMethod('findUsers');
        $this->assertStringContainsString('->apply($sql,', $methodBlock);
    }

    public function testOffsetAndLimitMergeIndependentlyWithoutMutatingThePage(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Bounds" classPrefix="Bounds" interface="Test\Integration\BoundsMethods">
  <resultMap id="Entry" type="Test\Integration\BoundsEntry">
    <id property="id" column="id"/>
  </resultMap>
  <criteria id="EntryFilter" resultMap="Entry">
    <field name="id" column="id" ops="gt"/>
  </criteria>
  <pagination id="Page"/>
  <pagination id="OtherPage"/>
  <select id="entries" resultMap="Entry" criteria="EntryFilter" pagination="Page">
    SELECT id FROM entries ORDER BY id
  </select>
  <select id="first" resultMap="Entry" criteria="EntryFilter" pagination="OtherPage">
    SELECT id FROM entries ORDER BY id LIMIT 1
  </select>
</mapper>
XML);
        self::assertSame(['Page', 'OtherPage'], $mapping->criteria['EntryFilter']->pageTypes);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE entries (id INTEGER PRIMARY KEY)');
        $db->update('INSERT INTO entries VALUES (1),(2),(3),(4),(5)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $repo = BoundsRegistry::create($clients, new SessionContext());
        $page = (new Page())->page(3, 2);
        $filter = (new EntryFilter())->offset(1);

        self::assertSame([2, 3], array_column($repo->entries($filter, $page), 'id'));
        self::assertSame([], $repo->entries($filter, (new Page())->limit(0)));
        self::assertSame([5], array_column($repo->entries(new EntryFilter(), $page), 'id'));
        self::assertSame([5], array_column($repo->entries((new EntryFilter())->limit(1), $page), 'id'));
        self::assertSame([3], array_column($repo->first((new OtherPage())->limit(2), $filter->whereIdGt(1)), 'id'));
        self::assertSame([3, 4, 5], array_column($repo->entries($filter, new Page()), 'id'));
        self::assertSame([3], array_column($repo->entries($filter->limit(1), $page), 'id'));
        self::assertSame([2, 3], array_column($repo->entries(new EntryFilter(), $page->offset(1)), 'id'));
    }
}

interface BoundsMethods
{
    public function entries(EntryFilter $criteria, Page $page): array;
    public function first(OtherPage $page, EntryFilter $criteria): array;
}

final class BoundsEntry
{
    public int $id;
}
