<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Composer\InstalledVersions;
use Symfony\Component\Console\Application;

final class ArchetypeApplication extends Application
{
    public function __construct()
    {
        parent::__construct('Archetype CLI', InstalledVersions::getPrettyVersion('vinogradsoft/archetype') ?? 'dev');
        $this->addCommands([
            new CodegenCommand(),
            new ExplainCommand(),
            new DiagnosticsCommand(),
            new XmlMergeCommand(),
            new SchemaCommand(),
            new SeedCommand(),
            new L2CacheCommand(),
        ]);
    }
}
