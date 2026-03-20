<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\L2CacheOptions;
use Archetype\Tool\L2CacheTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class L2CacheCommand extends ScriptCommand
{
    protected static $defaultName = 'l2-cache';

    protected function configure(): void
    {
        $this
            ->setName('l2-cache')
            ->setDescription('Inspect and evict generated L2 cache regions')
            ->addOption('bootstrap', null, InputOption::VALUE_REQUIRED, 'Path to PHP bootstrap returning L2CacheRuntime')
            ->addOption('bootstrap-policy', null, InputOption::VALUE_REQUIRED, 'Bootstrap policy: repo|any', 'repo')
            ->addOption('mapper', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Limit to specific cache runtime entry name(s)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print selected cache runtime entry names before summary')
            ->addOption('evict-all', null, InputOption::VALUE_NONE, 'Evict all declared regions in selected runtime')
            ->addOption('evict-entity-region', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Evict entity region by entity type')
            ->addOption('evict-collection-region', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Evict collection region by relationId')
            ->addOption('evict-query-region', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Evict query region by region name')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON report to stdout');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $bootstrap = (string)$input->getOption('bootstrap');
        if ($bootstrap === '') {
            $this->writeError($output, 'Missing required option --bootstrap');
            return Command::FAILURE;
        }

        $options = new L2CacheOptions(
            bootstrapPath: $bootstrap,
            bootstrapPolicy: (string)$input->getOption('bootstrap-policy'),
            mappers: $this->normalizeStringList($input->getOption('mapper')),
            list: (bool)$input->getOption('list'),
            evictAll: (bool)$input->getOption('evict-all'),
            evictEntityRegions: $this->normalizeStringList($input->getOption('evict-entity-region')),
            evictCollectionRegions: $this->normalizeStringList($input->getOption('evict-collection-region')),
            evictQueryRegions: $this->normalizeStringList($input->getOption('evict-query-region')),
        );
        $json = (bool)$input->getOption('json');

        try {
            $result = (new L2CacheTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        if ($json) {
            $output->writeln((string)json_encode(
                $result->toReportArray(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            ));
            return Command::SUCCESS;
        }

        $output->writeln('L2 cache:');
        $output->writeln('  Bootstrap: ' . $this->sanitizeConsoleMessage($result->bootstrapPath));
        $output->writeln('  Selected caches: ' . implode(', ', $result->selectedCaches));

        if ($options->list) {
            $output->writeln('  Cache entries:');
            foreach ($result->selectedCaches as $name) {
                $output->writeln('    - ' . $name);
            }
        }

        if ($result->hasActions()) {
            $output->writeln('  Actions:');
            foreach ($result->actions as $action) {
                $kind = $this->sanitizeConsoleMessage((string)($action['kind'] ?? 'unknown'));
                $target = $this->sanitizeConsoleMessage((string)($action['target'] ?? ''));
                $output->writeln("    - {$kind}: {$target}");
            }
        }

        $this->writeSummary($output, $result->summary);

        return Command::SUCCESS;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private function normalizeStringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }
            $name = trim($item);
            if ($name === '') {
                continue;
            }
            $normalized[$name] = true;
        }

        return array_keys($normalized);
    }

    /**
     * @param array<string, mixed> $summary
     */
    private function writeSummary(OutputInterface $output, array $summary): void
    {
        $configuration = $summary['configuration'] ?? null;
        $totals = $summary['totals'] ?? null;
        $regions = $summary['regions'] ?? null;

        if (is_array($configuration)) {
            $output->writeln('  Configuration:');
            $output->writeln(sprintf(
                '    - defaultLifetime=%d',
                (int)($configuration['defaultLifetime'] ?? 0)
            ));
        }

        if (is_array($totals)) {
            $output->writeln('  Totals:');
            $output->writeln(sprintf(
                '    - hits=%d, misses=%d, puts=%d, evictions=%d, regionEvictions=%d, hitRate=%s',
                (int)($totals['hits'] ?? 0),
                (int)($totals['misses'] ?? 0),
                (int)($totals['puts'] ?? 0),
                (int)($totals['evictions'] ?? 0),
                (int)($totals['regionEvictions'] ?? 0),
                number_format((float)($totals['hitRate'] ?? 0.0), 3, '.', '')
            ));
        }

        if (!is_array($regions) || $regions === []) {
            return;
        }

        $output->writeln('  Regions:');
        foreach ($regions as $regionName => $region) {
            if (!is_array($region)) {
                continue;
            }
            $kinds = $region['kinds'] ?? [];
            $kindList = is_array($kinds) ? implode(',', array_map('strval', $kinds)) : '';
            $output->writeln(sprintf(
                '    - %s: kinds=%s, lifetime=%d, explicit=%s, hits=%d, misses=%d, puts=%d, evictions=%d, regionEvictions=%d, hitRate=%s',
                $this->sanitizeConsoleMessage((string)$regionName),
                $this->sanitizeConsoleMessage($kindList),
                (int)($region['lifetime'] ?? 0),
                !empty($region['explicitLifetime']) ? 'true' : 'false',
                (int)($region['hits'] ?? 0),
                (int)($region['misses'] ?? 0),
                (int)($region['puts'] ?? 0),
                (int)($region['evictions'] ?? 0),
                (int)($region['regionEvictions'] ?? 0),
                number_format((float)($region['hitRate'] ?? 0.0), 3, '.', '')
            ));
        }
    }

    private function writeError(OutputInterface $output, string $message): void
    {
        $message = $this->sanitizeConsoleMessage($message);
        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->writeln('<error>' . $message . '</error>');
            return;
        }
        $output->writeln('<error>' . $message . '</error>');
    }
}
