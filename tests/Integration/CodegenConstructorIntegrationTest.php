<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final readonly class LabelPair
{
    public function __construct(public string $displayName, public string $display_name) {}
}

final readonly class LabelRecord
{
    public function __construct(public string $displayName, public string $display_name, public LabelPair $labels) {}
}

interface LabelRepository
{
    public function labels(): array;
}

final class CodegenConstructorIntegrationTest extends TestCase
{
    public function testDistinctPropertiesKeepTheirValuesInConstructorsAndEmbeddables(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="Label" interface="Test\Integration\LabelRepository" constructor="auto">
              <embeddableMap id="Pair" type="Test\Integration\LabelPair">
                <result property="displayName" column="primary_name"/>
                <result property="display_name" column="alternate_name"/>
              </embeddableMap>
              <resultMap id="Record" type="Test\Integration\LabelRecord">
                <result property="displayName" column="name"/>
                <result property="display_name" column="alias"/>
                <embeddable property="labels" map="Pair" columnPrefix="label_"/>
              </resultMap>
              <select id="labels" resultMap="Record">SELECT * FROM records</select>
            </mapper>
            XML);
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $record = (new LabelObjectConstructor())->buildForLabelRecord([
            'name' => 'a', 'alias' => 'b', 'label_primary_name' => 'c', 'label_alternate_name' => 'd',
        ]);
        self::assertSame(['a', 'b'], [$record->displayName, $record->display_name]);
        self::assertSame(['c', 'd'], [$record->labels->displayName, $record->labels->display_name]);
    }

    public function testConstructorAutoBuildsWithNew(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-constructor.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $objectConstructorPath = 'Archetype/Codegen/User/ExampleConstructor/ExampleConstructorObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);

        $code = $files[$objectConstructorPath];

        $this->assertStringContainsString('private static ?\\Closure $builderUser = null;', $code);
        $this->assertStringContainsString('return ($this->builderUser())($row, $prefix);', $code);
        $this->assertStringContainsString('new \\Archetype\\Codegen\\User\\ExampleConstructor\\User($val_id, $val_name);', $code);
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, 'email', \$val_email);",
            $code
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
