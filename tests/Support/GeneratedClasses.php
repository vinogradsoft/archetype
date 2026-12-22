<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Output\GenerationPublisher;
use PHPUnit\Framework\Assert;

/** Publish and load a test fixture in Composer's generated class directory. */
final class GeneratedClasses
{
    /** Return the registry for the first file. Publish related fixtures together. */
    public static function loadXml(string $path, string ...$others): string
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        Assert::assertFileExists($path);
        $primary = $compiler->compileFile($path);
        $files = $generator->generate($primary);
        foreach ($others as $source) {
            Assert::assertFileExists($source);
            $mapping = $compiler->compileFile($source);
            $files->add($mapping->symbols->mapper, $generator->generate($mapping)->all());
        }
        self::load($files);
        return $primary->symbols->registry;
    }

    public static function load(GeneratedFiles $output): void
    {
        $plan = GenerationPublisher::publish($output, ProjectRoot::path('var/generated'));
        foreach ($plan->paths as $path) {
            require_once $path;
        }
    }
}
