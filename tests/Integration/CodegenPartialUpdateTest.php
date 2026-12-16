<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenPartialUpdateTest extends TestCase
{
    public function testPartialUpdateFieldsAreWired(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/examples/partial-update.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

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
