<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class DiagnosticsCommand extends MappingCommand
{
    protected function configure(): void
    {
        $this->addMappingOptions(xmlOnly: true);
        $this
            ->setName('diagnostics')
            ->setDescription('Validate XML mappings and SQL')
            ->addOption('no-sql', null, InputOption::VALUE_NONE, 'Skip driver preparation, keeping any requested schema check')
            ->addOption('schema', null, InputOption::VALUE_NONE, 'Check static write targets and columns against database metadata')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print input XML files')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Stop on a parse error or at the first error in each database check')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON report to stdout');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool)$input->getOption('json');
        $list = (bool)$input->getOption('list');

        try {
            $options = new DiagnosticsOptions(
                ...$this->mappingArguments($input),
                noSql: (bool)$input->getOption('no-sql'),
                schema: (bool)$input->getOption('schema'),
                strict: (bool)$input->getOption('strict'),
            );
            $result = (new DiagnosticsTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        if ($list && !$json) {
            foreach ($result->files as $file) {
                $this->writeLine($output, $file);
            }
        }

        if (!$json) {
            $output->writeln("Parsed: {$result->parsedCount} mapper(s)");
            foreach ($result->parseErrors as $err) {
                $this->writeError($output, $err);
            }

            if ($result->sqlSkipped && $result->sqlSkipReason === 'no-sql') {
                $output->writeln('SQL validation skipped (--no-sql)');
            }
            if ($result->sqlSkipped && $result->sqlSkipReason === 'no-db') {
                $output->writeln('SQL validation skipped (no DB env found)');
            }

            if (!$result->sqlSkipped) {
                foreach ($result->sqlWarnings as $warn) {
                    $this->writeError($output, "[warn] {$warn}");
                }
                foreach ($result->sqlErrors as $err) {
                    $this->writeError($output, "[error] {$err}");
                }
            }
            if ($result->schemaRequested) {
                foreach ($result->schemaWarnings as $warn) {
                    $this->writeError($output, "[schema warn] {$warn}");
                }
                foreach ($result->schemaErrors as $err) {
                    $this->writeError($output, "[schema error] {$err}");
                }
            }

            $this->writeRuntimeSummary($output, $result->runtimeMetrics);

            if (!$result->sqlSkipped && !$result->hasErrors()) {
                $output->writeln('SQL validation OK');
            }
        } else {
            $this->writeJson($output, $result->toReportArray(), pretty: true);
        }

        return $result->exitCode();
    }


    /**
     * @param array<string,mixed> $runtime
     */
    private function writeRuntimeSummary(OutputInterface $output, array $runtime): void
    {
        $statementCache = $runtime['statementCache'] ?? null;
        $returning = $runtime['returning'] ?? null;
        $capabilities = $runtime['capabilities'] ?? null;
        $transactionExecutor = $runtime['transactionExecutor'] ?? null;
        if (!is_array($statementCache) && !is_array($returning) && !is_array($capabilities) && !is_array($transactionExecutor)) {
            return;
        }

        $output->writeln('Runtime:');

        if (is_array($statementCache) && $statementCache !== []) {
            $output->writeln('  Statement cache:');
            foreach ($statementCache as $name => $stats) {
                if (!is_array($stats)) {
                    continue;
                }
                $enabled = (bool)($stats['enabled'] ?? false);
                $capacity = (int)($stats['capacity'] ?? 0);
                $size = (int)($stats['size'] ?? 0);
                $hits = (int)($stats['hits'] ?? 0);
                $misses = (int)($stats['misses'] ?? 0);
                $evictions = (int)($stats['evictions'] ?? 0);
                $hitRatio = (float)($stats['hitRatio'] ?? 0.0);
                $status = $enabled ? 'on' : 'off';
                $ratio = number_format($hitRatio, 3, '.', '');
                $this->writeLine(
                    $output,
                    "    - {$name}: {$status}, cap={$capacity}, size={$size}, hits={$hits}, misses={$misses}, evictions={$evictions}, ratio={$ratio}"
                );
                if (!$enabled) {
                    $output->writeln('      recommendation: set statement_cache_size > 0 for production');
                }
            }
        }

        if (is_array($returning) && $returning !== []) {
            $output->writeln('  Returning capability:');
            foreach ($returning as $name => $cap) {
                if (!is_array($cap)) {
                    continue;
                }
                $status = (string)($cap['status'] ?? 'unknown');
                $mode = (string)($cap['mode'] ?? 'auto');
                $strict = (bool)($cap['strict'] ?? false);
                $driver = (string)($cap['driver'] ?? 'n/a');
                $line = "    - {$name}: status={$status}, mode={$mode}, strict=" . ($strict ? 'true' : 'false') . ", driver={$driver}";
                $detail = $cap['detail'] ?? null;
                if (is_string($detail) && $detail !== '') {
                    $line .= ', detail=' . ConsoleText::message($detail);
                }
                $this->writeLine($output, $line);
            }
        }

        if (is_array($capabilities) && $capabilities !== []) {
            $output->writeln('  Provider capabilities:');
            foreach ($capabilities as $name => $cap) {
                if (!is_array($cap)) {
                    continue;
                }
                $line = sprintf(
                    '    - %s: tx=%s, locks=%s, upsert=%s, returning=%s, stream=%s, bulk=%s',
                    $name,
                    ($cap['transactions'] ?? false) === true ? 'on' : 'off',
                    ($cap['locks'] ?? false) === true ? 'on' : 'off',
                    ($cap['upsert'] ?? false) === true ? 'on' : 'off',
                    ($cap['returning'] ?? false) === true ? 'on' : 'off',
                    ($cap['stream'] ?? false) === true ? 'on' : 'off',
                    ($cap['bulk'] ?? false) === true ? 'on' : 'off'
                );
                $this->writeLine($output, $line);
            }
        }

        if (is_array($transactionExecutor) && $transactionExecutor !== []) {
            $output->writeln('  Transaction executor:');
            foreach ($transactionExecutor as $name => $tx) {
                if (!is_array($tx)) {
                    continue;
                }
                $supportsRaw = $tx['supportsTransactions'] ?? null;
                $supports = is_bool($supportsRaw)
                    ? ($supportsRaw ? 'on' : 'off')
                    : 'unknown';
                $this->writeLine($output, sprintf(
                    '    - %s: name=%s, tx=%s, level=%d',
                    $name,
                    (string)($tx['name'] ?? 'n/a'),
                    $supports,
                    (int)($tx['level'] ?? 0)
                ));
            }
        }
    }
}
