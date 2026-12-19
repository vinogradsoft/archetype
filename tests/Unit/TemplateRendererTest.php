<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Generator\TemplateRenderer;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class TemplateRendererTest extends TestCase
{
    public function testExistingCustomClassTemplatesCanUseOrOverrideBundledFragments(): void
    {
        $root = dirname(__DIR__, 2);
        $templates = $root . '/src/Codegen/Generator/templates';
        $dir = sys_get_temp_dir() . '/archetype-templates-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        try {
            foreach (['data_access', 'lazy', 'mapper', 'object_constructor', 'registry', 'repository'] as $name) {
                copy("{$templates}/{$name}.php.tpl", "{$dir}/{$name}.php.tpl");
            }
            $compiled = (new MappingCompiler())->compileXml(file_get_contents(
                $root . '/tests/fixtures/xml/codegen/codegen-post-select-collection-cache-quoted.xml',
            ));
            $default = (new StubGenerator())->generate($compiled);
            $generator = new StubGenerator(templates: new TemplateRenderer($dir));
            self::assertSame($default, $generator->generate($compiled));
            $path = $dir . '/collection_cache.php.tpl';
            $fragment = file_get_contents($templates . '/collection_cache.php.tpl');
            file_put_contents($path, "    // custom fragment\n" . $fragment);
            $changed = implode("\n", $generator->generate($compiled));
            self::assertStringContainsString('// custom fragment', $changed);
            self::assertStringNotContainsString('{{configLiteral}}', $changed);
            file_put_contents($path, $fragment);
            self::assertSame($default, $generator->generate($compiled));
        } finally {
            foreach (glob($dir . '/*.tpl') as $path) {
                unlink($path);
            }
            rmdir($dir);
        }
    }
}
