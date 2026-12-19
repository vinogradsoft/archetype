<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\PhpClassWriter;
use Archetype\Codegen\Generator\Planner\CollectionCacheReadPlan;
use Archetype\Codegen\Generator\Renderer\CollectionCacheRenderer;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class PhpRenderingTest extends TestCase
{
    public function testChangingOneHeaderAndOneCacheFragmentIsLocalToThisGenerator(): void
    {
        $mapping = (new MappingCompiler())->compileFile(
            dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-quoted.xml',
        );
        $normal = (new StubGenerator())->generate($mapping);
        $classes = new class extends PhpClassWriter {
            protected function header(string $namespace, string $name): string
            {
                $base = parent::header($namespace, $name);
                return str_ends_with($name, 'Mapper') ? $base . "\n// custom mapper" : $base;
            }
        };
        $collections = new class extends CollectionCacheRenderer {
            public function render(CollectionCacheReadPlan $plan, GeneratorContext $context): string
            {
                return "    // custom cache\n" . parent::render($plan, $context);
            }
        };
        $generator = new StubGenerator(classes: $classes, collections: $collections);
        $actual = $generator->generate($mapping);
        self::assertSame(array_keys($normal), array_keys($actual));
        $changed = [];
        foreach ($actual as $path => $php) {
            token_get_all($php, TOKEN_PARSE);
            self::assertStringEndsWith("\n}\n", $php);
            if (str_ends_with($path, 'Mapper.php')) {
                self::assertStringStartsWith("<?php\ndeclare(strict_types=1);\n// custom mapper\n", $php);
                self::assertStringContainsString('    // custom cache', $php);
                $changed[] = $path;
            }
            self::assertSame($normal[$path], str_replace(["// custom mapper\n", "    // custom cache\n"], '', $php));
        }
        self::assertCount(1, $changed);
        self::assertSame($actual, $generator->generate($mapping));
        self::assertSame($normal, (new StubGenerator())->generate($mapping));
    }

    public function testSqlBracesAreLiteralAndTheClassBodyIsNeverInterpreted(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\Braces">
  <select id="read" resultType="array">SELECT '{{literal}} {{body}} {{class}}' AS text</select>
</mapper>
XML;
        $files = (new StubGenerator())->generate((new MappingCompiler())->compileXml($xml));
        self::assertStringContainsString(
            "SELECT '{{literal}} {{body}} {{class}}' AS text",
            $files['Test/Generated/Braces/BracesDataAccess.php'],
        );
    }

    public function testClassWithoutNamespaceHasAValidDeclaration(): void
    {
        $code = (new PhpClassWriter())->render('', 'ItemsLazy', '', parent: '\ArrayObject');
        self::assertStringNotContainsString('namespace ', $code);
        self::assertStringContainsString('final class ItemsLazy extends \ArrayObject', $code);
        token_get_all($code, TOKEN_PARSE);
    }
}
