<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\User\ExampleOptimisticFields\ExampleOptimisticFieldsRegistry;
use Archetype\Codegen\User\ExampleOptimisticFields\User;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class CodegenOptimisticLockFieldsTest extends TestCase
{
    /** @requires extension pdo_sqlite */
    public function testVersionAdvancesInTheSnapshotWithoutConsumingALaterEdit(): void
    {
        $mapping = (new MappingCompiler())->compileFile($this->rootPath('tests/fixtures/xml/examples/optimistic-lock-fields.xml'));
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, version INTEGER)');
        $db->insert("INSERT INTO users VALUES (1, 'old', 5)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $registry = new MapperRegistry([User::class => ExampleOptimisticFieldsRegistry::create($clients)]);
        $tx = $db->getTransactionManager();
        $work = new UnitOfWork($registry, $tx);
        $user = new User();
        MapperHelper::assignKey($user, 'id', 1);
        MapperHelper::assignKey($user, 'name', 'old');
        MapperHelper::assignKey($user, 'version', 5);
        $work->attach($user);

        $tx->beginTransaction();
        MapperHelper::assignKey($user, 'name', 'written');
        $db->setLogger(static function () use ($db, $user): void {
            $db->setLogger(null);
            MapperHelper::assignKey($user, 'name', 'pending');
        });
        $work->flush();
        $snapshots = $registry->getSnapshotMap();
        self::assertSame(['name' => 'written', 'version' => 6], $snapshots->get(User::class, '1'));
        self::assertSame(['name' => 'written', 'version' => 6], $db->select('SELECT name, version FROM users')[0]);
        $work->flush();
        self::assertSame(['name' => 'pending', 'version' => 7], $db->select('SELECT name, version FROM users')[0]);
        $tx->rollBack();
        self::assertSame(5, MapperHelper::readKey($user, 'version'));
        self::assertSame(['name' => 'old', 'version' => 5], $snapshots->get(User::class, '1'));
        $work->flush();
        self::assertSame(['name' => 'pending', 'version' => 6], $db->select('SELECT name, version FROM users')[0]);
    }

    public function testOptimisticLockAddsVersionToFieldsUpdate(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/examples/optimistic-lock-fields.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $mapperPath = 'Archetype/Codegen/User/ExampleOptimisticFields/ExampleOptimisticFieldsMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $selfBlock = $this->extractMethodBlock($mapperCode, 'updateUserSelf');
        $this->assertStringContainsString("'version' => true", $selfBlock);

        $fieldsBlock = $this->extractMethodBlock($mapperCode, 'updateUserFields');
        $this->assertStringContainsString("array_key_exists('version', \$fields)", $fieldsBlock);
        $this->assertStringContainsString("\$fields['version'] = true", $fieldsBlock);
        $this->assertStringContainsString('OptimisticLockException', $fieldsBlock);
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
