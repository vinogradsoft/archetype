<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Symfony\Component\Console\Application;

final class ArchetypeApplication extends Application
{
    public function __construct()
    {
        parent::__construct('Archetype CLI', self::detectVersion());

        $this->add(new CodegenCommand());
        $this->add(new DiagnosticsCommand());
        $this->add(new XmlMergeCommand());
        $this->add(new SchemaCommand());
        $this->add(new SeedCommand());
        $this->add(new CiE2eCommand());
        $this->add(new L2CacheCommand());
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
