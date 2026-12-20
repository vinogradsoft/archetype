<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Codegen\Sti\ExampleSti\Cat;
use Archetype\Codegen\Sti\ExampleSti\Dog;
use PHPUnit\Framework\TestCase;

abstract class AbstractAnimal extends \Archetype\Codegen\Sti\ExampleSti\Animal {}

class ProtectedAnimal extends \Archetype\Codegen\Sti\ExampleSti\Animal
{
    protected function __construct() {}
}

final class Pet extends ProtectedAnimal {}

interface AdoptionRepository
{
    public function getAnimals(): array;
}

final class CodegenStiIntegrationTest extends TestCase
{
    public function testNumericDiscriminatorsKeepLeadingZeroesAcrossDriverTypes(): void
    {
        $xml = file_get_contents($this->rootPath('tests/fixtures/xml/codegen/codegen-sti.xml'));
        $mapping = (new MappingCompiler())->compileXml(str_replace(
            ['<mapper ', 'value="dog"', 'value="cat"', 'property="type" column="type"'],
            ['<mapper classPrefix="NumericAnimal" ', 'value="1"', 'value="01"', 'property="type" column="type" cast="string"'],
            $xml
        ));
        $generated = (new StubGenerator())->generate($mapping);
        foreach (GenerationPublisher::publish($generated, $this->rootPath('var/generated'))->paths as $file) {
            if (str_ends_with($file, 'ObjectConstructor.php')) {
                require_once $file;
            }
        }
        $builder = new \Archetype\Codegen\Sti\ExampleSti\NumericAnimalObjectConstructor();
        $row = ['p_id' => 1, 'p_name' => 'Rex', 'p_barks' => true, 'p_lives' => 9];
        $dog = $builder->buildForAnimal(['p_type' => 1] + $row, 'p_');
        self::assertInstanceOf(Dog::class, $dog);
        $builder->hydrateForAnimal($dog, ['p_type' => '1'] + $row, 'p_');
        self::assertInstanceOf(Dog::class, $builder->buildForAnimal(['p_type' => '1'] + $row, 'p_'));
        self::assertInstanceOf(Cat::class, $builder->buildForAnimal(['p_type' => '01'] + $row, 'p_'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing column: p_type');
        $builder->buildForAnimal($row, 'p_');
    }

    public static function invalidTargets(): iterable
    {
        yield 'unrelated class' => ['type="Archetype\Codegen\Sti\ExampleSti\Dog"', 'type="stdClass"', 'must extend'];
        yield 'abstract subtype' => ['type="Archetype\Codegen\Sti\ExampleSti\Dog"', 'type="Test\Integration\AbstractAnimal"', 'concrete'];
        yield 'different key column' => ['column="id"', 'column="dog_id"', 'same <id> columns'];
    }

    /** @dataProvider invalidTargets */
    public function testDiscriminatorCannotSelectAnIncompatibleTarget(string $from, string $to, string $message): void
    {
        $xml = file_get_contents($this->rootPath('tests/fixtures/xml/codegen/codegen-sti.xml'));
        [$base, $children] = explode('<resultMap id="DogMap"', $xml, 2);
        $this->assertInvalidDiscriminator($base . '<resultMap id="DogMap"' . str_replace($from, $to, $children), $message);
    }

    public function testInvalidDiscriminatorReferencesPointToTheDeclaringMap(): void
    {
        $xml = file_get_contents($this->rootPath('tests/fixtures/xml/codegen/codegen-sti.xml'));
        $this->assertInvalidDiscriminator(
            str_replace('resultMap="DogMap"', 'resultMap="Missing"', $xml),
            "case 'dog' references unknown resultMap 'Missing'",
        );
        $this->assertInvalidDiscriminator(
            str_replace('resultMap="DogMap"', 'resultMap="AnimalMap"', $xml),
            "Nested discriminator is not supported: resultMap 'AnimalMap'",
        );
        $this->assertInvalidDiscriminator(
            str_replace(
                ['<case value="cat" resultMap="CatMap"/>', '<result property="lives" column="lives"/>'],
                ['', '<discriminator column="type"><case value="dog" resultMap="DogMap"/></discriminator>'],
                $xml,
            ),
            "resultMap 'DogMap' is already used by discriminator 'AnimalMap'",
            'CatMap',
        );
    }

    private function assertInvalidDiscriminator(string $xml, string $message, string $base = 'AnimalMap'): void
    {
        try {
            (new MappingCompiler())->validateXml($xml);
            self::fail('Accepted invalid discriminator.');
        } catch (MappingException $error) {
            self::assertStringContainsString($message, $error->description);
            self::assertSame('resultMap', $error->definitionKind);
            self::assertSame($base, $error->definitionId);
            self::assertStringContainsString('<resultMap id="' . $base . '"', explode("\n", $xml)[$error->xmlLine - 1]);
        }
    }

    public function testAliasesDispatchToTheSameClassAndShareOneReadOnlySnapshot(): void
    {
        $xml = file_get_contents($this->rootPath('tests/fixtures/xml/codegen/codegen-sti.xml'));
        $mapping = (new MappingCompiler())->compileXml(str_replace(
            ['<mapper ', '</discriminator>'],
            ['<mapper classPrefix="AliasAnimal" ', '<case value="hound" resultMap="DogMap"/></discriminator>'],
            $xml,
        ));
        $discriminator = $mapping->objects->discriminators['AnimalMap'];
        self::assertFalse($discriminator->useBase);
        self::assertSame(['dog', 'cat', 'hound'], array_keys($discriminator->cases));
        self::assertSame(['DogMap', 'CatMap'], array_keys($discriminator->targets));
        self::assertSame($discriminator->cases['dog'], $discriminator->cases['hound']);
        self::assertFalse($mapping->writes->graph->enabled);

        $generator = new StubGenerator();
        $generated = $generator->generate($mapping);
        $files = $generated->all();
        $mapper = $files['Archetype/Codegen/Sti/ExampleSti/AliasAnimalMapper.php'];
        $snapshot = $this->extractMethodBlock($mapper, 'snapshotAnimal');
        self::assertSame(1, substr_count($snapshot, 'return $this->snapshotDog($entity);'));
        foreach (GenerationPublisher::publish($generated, $this->rootPath('var/generated'))->paths as $file) {
            if (str_ends_with($file, 'ObjectConstructor.php')) {
                require_once $file;
            }
        }
        $builder = new \Archetype\Codegen\Sti\ExampleSti\AliasAnimalObjectConstructor();
        $row = ['id' => 1, 'name' => 'Rex', 'barks' => true];
        $dog = $builder->buildForAnimal(['type' => 'hound'] + $row);
        self::assertInstanceOf(Dog::class, $dog);
        $builder->hydrateForAnimal($dog, ['type' => 'dog'] + $row);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unknown discriminator value for buildForAnimal: other');
        $builder->buildForAnimal(['type' => 'other'] + $row);
    }

    private function baseMapping(string $base): string
    {
        return <<<XML
            <mapper namespace="Test\Integration" classPrefix="Adoption" interface="Test\Integration\AdoptionRepository">
              <resultMap id="Base" type="{$base}">
                <id property="id" column="id"/>
                <result property="type" column="type"/>
                <discriminator column="type" default="base">
                  <case value="pet" resultMap="Pet"/>
                </discriminator>
              </resultMap>
              <resultMap id="Pet" type="Test\Integration\Pet">
                <id property="id" column="id"/>
              </resultMap>
              <select id="getAnimals" resultMap="Base">SELECT id, type FROM animals</select>
            </mapper>
            XML;
    }

    public function testDefaultBaseRejectsAnAbstractClass(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('default="base" requires a concrete class');
        (new MappingCompiler())->validateXml($this->baseMapping(AbstractAnimal::class));
    }

    public function testDefaultBaseAllowsAProtectedConstructorWhenHydratingWithoutIt(): void
    {
        $mapping = (new MappingCompiler())->compileXml($this->baseMapping(ProtectedAnimal::class));
        $generated = (new StubGenerator())->generate($mapping);
        foreach (GenerationPublisher::publish($generated, $this->rootPath('var/generated'))->paths as $file) {
            if (str_ends_with($file, 'ObjectConstructor.php')) {
                require_once $file;
            }
        }
        $builder = new AdoptionObjectConstructor();
        self::assertSame(ProtectedAnimal::class, $builder->buildForProtectedAnimal(['id' => 1, 'type' => 'other'])::class);
        self::assertSame(Pet::class, $builder->buildForProtectedAnimal(['id' => 2, 'type' => 'pet'])::class);
    }

    public function testDiscriminatorRoutesAndIdentityTypeUsesBase(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-sti.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $objectConstructorPath = 'Archetype/Codegen/Sti/ExampleSti/ExampleStiObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);
        $constructorCode = $files[$objectConstructorPath];

        $block = $this->extractMethodBlock($constructorCode, 'buildForAnimal');
        $this->assertStringContainsString("if (\$__disc === 'dog') {", $block);
        $this->assertStringContainsString('return $this->buildForDog(', $block);
        $this->assertStringContainsString("if (\$__disc === 'cat') {", $block);
        $this->assertStringContainsString('return $this->buildForCat(', $block);

        $mapperPath = 'Archetype/Codegen/Sti/ExampleSti/ExampleStiMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $attachDog = $this->extractMethodBlock($mapperCode, 'attachDog');
        $this->assertStringContainsString("'Archetype\\\\Codegen\\\\Sti\\\\ExampleSti\\\\Animal'", $attachDog);

        $attachCat = $this->extractMethodBlock($mapperCode, 'attachCat');
        $this->assertStringContainsString("'Archetype\\\\Codegen\\\\Sti\\\\ExampleSti\\\\Animal'", $attachCat);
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
