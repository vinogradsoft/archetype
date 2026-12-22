<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\L2CacheOptions;
use Archetype\Tool\L2CacheTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class L2CacheCommand extends ScriptCommand
{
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
            mappers: $input->getOption('mapper'),
            list: (bool)$input->getOption('list'),
            evictAll: (bool)$input->getOption('evict-all'),
            evictEntityRegions: $input->getOption('evict-entity-region'),
            evictCollectionRegions: $input->getOption('evict-collection-region'),
            evictQueryRegions: $input->getOption('evict-query-region'),
        );
        $json = (bool)$input->getOption('json');

        try {
            $result = (new L2CacheTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        if ($json) {
            // PHP otherwise encodes an empty map or consecutive numeric keys as a JSON list.
            $report = $result->toReportArray();
            $report['summary']['regions'] = (object)$result->summary['regions'];
            $this->writeJson($output, $report, pretty: true);
            return Command::SUCCESS;
        }

        $output->writeln('L2 cache:');
        $output->writeln('  Bootstrap: ' . $this->sanitizeConsoleMessage($result->bootstrapPath), OutputInterface::OUTPUT_RAW);
        $names = array_map($this->sanitizeConsoleMessage(...), $result->selectedCaches);
        $output->writeln('  Selected caches: ' . implode(', ', $names), OutputInterface::OUTPUT_RAW);

        if ($options->list) {
            $output->writeln('  Cache entries:');
            foreach ($names as $name) {
                $output->writeln('    - ' . $name, OutputInterface::OUTPUT_RAW);
            }
        }

        if ($result->hasActions()) {
            $output->writeln('  Actions:');
            foreach ($result->actions as $action) {
                $kind = $this->sanitizeConsoleMessage($action['kind']);
                $target = $this->sanitizeConsoleMessage($action['target']);
                $output->writeln("    - {$kind}: {$target}", OutputInterface::OUTPUT_RAW);
            }
        }

        $this->writeSummary($output, $result->summary);

        return Command::SUCCESS;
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
            $output->writeln('    - ' . self::counters($totals));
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
                '    - %s: kinds=%s, lifetime=%d, explicit=%s, %s',
                $this->sanitizeConsoleMessage((string)$regionName),
                $this->sanitizeConsoleMessage($kindList),
                (int)($region['lifetime'] ?? 0),
                ($region['explicitLifetime'] ?? false) === true ? 'true' : 'false',
                self::counters($region),
            ), OutputInterface::OUTPUT_RAW);
        }
    }

    /** @param array<string,mixed> $counts */
    private static function counters(array $counts): string
    {
        return sprintf(
            'hits=%d, misses=%d, puts=%d, evictions=%d, regionEvictions=%d, hitRate=%s',
            (int)($counts['hits'] ?? 0),
            (int)($counts['misses'] ?? 0),
            (int)($counts['puts'] ?? 0),
            (int)($counts['evictions'] ?? 0),
            (int)($counts['regionEvictions'] ?? 0),
            number_format((float)($counts['hitRate'] ?? 0.0), 3, '.', ''),
        );
    }
}
