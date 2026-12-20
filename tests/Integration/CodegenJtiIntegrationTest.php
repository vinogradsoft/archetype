<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Jti\ExampleJti\Dog;
use Archetype\Codegen\Jti\ExampleJti\ExampleJtiRegistry;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class CodegenJtiIntegrationTest extends TestCase
{
    public static function changedInputs(): iterable
    {
        foreach (['add', 'persist', 'remove'] as $action) {
            yield $action . ' identity' => [$action, 'id'];
        }
        yield 'insert values' => ['add', 'barks'];
        yield 'update values' => ['persist', 'barks'];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider changedInputs
     */
    public function testJoinedWriteRejectsMixedInputsBeforeTheSecondStatement(string $action, string $property): void
    {
        $mapping = (new MappingCompiler())->compileFile($this->rootPath('tests/fixtures/xml/codegen/codegen-jti.xml'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE animals (id INTEGER PRIMARY KEY, type TEXT, name TEXT)');
        $db->update('CREATE TABLE dogs (id INTEGER PRIMARY KEY, barks INTEGER)');
        if ($action !== 'add') {
            $db->insert("INSERT INTO animals VALUES (1, 'dog', 'old')");
            $db->insert('INSERT INTO dogs VALUES (1, 1)');
        }
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $context = new SessionContext();
        $registry = new MapperRegistry([Dog::class => ExampleJtiRegistry::create($clients, $context)], $context);
        $work = new UnitOfWork($registry, $db->getTransactionManager());
        $dog = new Dog();
        foreach (['id' => 1, 'type' => 'dog', 'name' => 'new', 'barks' => 2] as $field => $value) {
            MapperHelper::assignKey($dog, $field, $value);
        }
        $work->{$action}($dog);
        $calls = 0;
        $db->setLogger(static function () use ($dog, $property, &$calls): void {
            ++$calls;
            MapperHelper::assignKey($dog, $property, 3);
        });
        try {
            $work->flush();
            self::fail('The next statement used different inputs.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString($property === 'id' ? 'identifier changed' : 'fields changed', $error->getMessage());
        }
        $db->setLogger(null);
        self::assertSame(1, $calls);
        self::assertSame(1, $work->pendingCount());
        self::assertSame($action === 'add' ? [] : [['name' => 'old']], $db->select('SELECT name FROM animals'));
        self::assertSame($action === 'add' ? [] : [['barks' => 1]], $db->select('SELECT barks FROM dogs'));
        MapperHelper::assignKey($dog, $property, $property === 'id' ? 1 : 2);
        $work->flush();
        self::assertSame($action === 'remove' ? [] : [['name' => 'new']], $db->select('SELECT name FROM animals'));
        self::assertSame($action === 'remove' ? [] : [['barks' => 2]], $db->select('SELECT barks FROM dogs'));
    }

    public function testJoinedTableCrudCallsAreOrdered(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-jti.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Jti/ExampleJti/ExampleJtiMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $insertBlock = $this->extractMethodBlock($mapperCode, 'insertDogGraph');
        $this->assertCallOrder($insertBlock, '$this->insertAnimal(', '$this->insertDog(');

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateDogSelf');
        $this->assertCallOrder($updateBlock, '$this->updateAnimal(', '$this->updateDog(');

        $deleteBlock = $this->extractMethodBlock($mapperCode, 'deleteDogGraph');
        $this->assertCallOrder($deleteBlock, '$this->deleteDog(', '$this->deleteAnimal(');
    }

    private function assertCallOrder(string $block, string $first, string $second): void
    {
        $this->assertStringContainsString($first, $block);
        $this->assertStringContainsString($second, $block);
        $firstPos = strpos($block, $first);
        $secondPos = strpos($block, $second);
        $this->assertNotFalse($firstPos);
        $this->assertNotFalse($secondPos);
        $this->assertLessThan($secondPos, $firstPos);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
