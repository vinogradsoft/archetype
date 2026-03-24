<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Symfony\Component\Console\Application;

final class ArchetypeApplication extends Application
{
    public function __construct()
    {
        parent::__construct('Archetype CLI', self::detectVersion());

        $this->addCommand(new CodegenCommand());
        $this->addCommand(new DiagnosticsCommand());
        $this->addCommand(new XmlMergeCommand());
        $this->addCommand(new SchemaCommand());
        $this->addCommand(new SeedCommand());
        $this->addCommand(new CiE2eCommand());
        $this->addCommand(new L2CacheCommand());
    }

    private static function detectVersion(): string
    {
        $path = dirname(__DIR__, 2) . '/composer.json';
        if (!is_file($path)) {
            return 'dev';
        }

        $json = file_get_contents($path);
        if (!is_string($json) || $json === '') {
            return 'dev';
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return 'dev';
        }

        $version = $decoded['version'] ?? null;
        if (!is_string($version) || $version === '') {
            return 'dev';
        }

        return $version;
    }
}
