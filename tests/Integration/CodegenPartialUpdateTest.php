<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\User\ExampleUser\User;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class CodegenPartialUpdateTest extends TestCase
{
    public function testPartialUpdateFieldsAreWired(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/examples/partial-update.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString(
            'function updateUser(\\Archetype\\Codegen\\User\\ExampleUser\\User $user, array $fields)',
            $mapperCode
        );

        $selfBlock = $this->extractMethodBlock($mapperCode, 'updateUserSelf');
        $this->assertStringContainsString('updateUser($entity', $selfBlock);
        $this->assertStringContainsString("'email' => true", $selfBlock);
        $this->assertStringContainsString("'name' => true", $selfBlock);
        $this->assertStringNotContainsString("'id' => true", $selfBlock);

        $fieldsBlock = $this->extractMethodBlock($mapperCode, 'updateUserFields');
        $this->assertStringNotContainsString('array_intersect_key(', $fieldsBlock);
        $this->assertStringContainsString('updateUser($entity, $fields)', $fieldsBlock);
        $this->assertStringContainsString('return $fields;', $fieldsBlock);

        $supportBlock = $this->extractMethodBlock($mapperCode, 'supportsUpdateUserFields');
        $this->assertStringContainsString('return true;', $supportBlock);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $this->assertStringContainsString("array_key_exists('email', \$fields)", $dataAccessCode);
        $this->assertStringContainsString("array_key_exists('name', \$fields)", $dataAccessCode);
        $this->assertStringNotContainsString('PropertyAccessHelper::readProperty($fields', $dataAccessCode);
        $this->assertStringContainsString("MapperHelper::readKey(\$user, 'email')", $dataAccessCode);
    }

    public function testOnlySelectedUserFieldsAreReadAndUpdated(): void
    {
        $xml = file_get_contents($this->rootPath('tests/fixtures/xml/examples/partial-update.xml'));
        $mapping = (new MappingCompiler())->compileXml(str_replace('<mapper ', '<mapper classPrefix="Partial" ', $xml));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, name TEXT)');
        $db->insert("INSERT INTO users VALUES (13, 'old', 'original')");
        $user = new User();
        MapperHelper::assignKey($user, 'id', 13);
        MapperHelper::assignKey($user, 'email', 'new');
        $mapper = \Archetype\Codegen\User\ExampleUser\PartialRegistry::create($clients, new SessionContext());
        $mapper->updateUser($user, ['email' => true]);
        self::assertSame([['email' => 'new', 'name' => 'original']], $db->select('SELECT email, name FROM users'));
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
