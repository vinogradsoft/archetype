<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Output\GenerationPublisher;

/** Publish and load a test fixture in Composer's generated class directory. */
final class GeneratedClasses
{
    public static function load(GeneratedFiles $output): void
    {
        $plan = GenerationPublisher::publish($output, dirname(__DIR__, 2) . '/var/generated');
        foreach ($plan->paths as $path) {
            require_once $path;
        }
    }
}
