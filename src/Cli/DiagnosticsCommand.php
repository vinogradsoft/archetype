<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class DiagnosticsCommand extends ScriptCommand
{
    protected static $defaultName = 'diagnostics';

    protected function configure(): void
    {
        $this
            ->setName('diagnostics')
            ->setDescription('Validate XML mappings and SQL')
            ->addOption('in', null, InputOption::VALUE_REQUIRED, 'Path to XML file or directory with XML files')
            ->addOption('autoload', null, InputOption::VALUE_REQUIRED, 'Path to composer autoload.php')
            ->addOption('autoload-policy', null, InputOption::VALUE_REQUIRED, 'Autoload policy: repo|any', 'repo')
            ->addOption('interface', null, InputOption::VALUE_REQUIRED, 'Override interface FQCN from XML')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Select SQL profile (compile-time)')
            ->addOption('fetch-profile', null, InputOption::VALUE_REQUIRED, 'Select fetch profile for relations (compile-time)')
            ->addOption('no-sql', null, InputOption::VALUE_NONE, 'Skip SQL validation step')
            ->addOption('schema', null, InputOption::VALUE_NONE, 'Validate schema using DB metadata (best-effort)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print input XML files')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Stop on first error')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON report to stdout');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $in = (string)$input->getOption('in');
        if ($in === '') {
            $this->writeError($output, 'Missing required option --in');
            return Command::FAILURE;
        }

        $options = new DiagnosticsOptions(
            inPath: $in,
            autoloadPath: $this->optionOrNull($input, 'autoload'),
            interface: $this->optionOrNull($input, 'interface'),
            profile: $this->optionOrNull($input, 'profile'),
            fetchProfile: $this->optionOrNull($input, 'fetch-profile'),
            noSql: (bool)$input->getOption('no-sql'),
            schema: (bool)$input->getOption('schema'),
            strict: (bool)$input->getOption('strict'),
            autoloadPolicy: (string)$input->getOption('autoload-policy'),
        );
        $json = (bool)$input->getOption('json');
        $list = (bool)$input->getOption('list');

        try {
            $result = (new DiagnosticsTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        if ($list && !$json) {
            foreach ($result->files as $file) {
                $output->writeln($file);
            }
        }

        if (!$json) {
            $output->writeln("Parsed: {$result->parsedCount} mapper(s)");
            foreach ($result->parseErrors as $err) {
                $this->writeError($output, $err);
            }

            if ($result->sqlSkipped && $result->sqlSkipReason === 'no-sql' && !$result->schemaRequested) {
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

            if (!$result->hasErrors()) {
                $output->writeln('SQL validation OK');
            }
        } else {
            $report = $result->toReportArray();
            $output->writeln((string)json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            ));
        }

        return $result->exitCode();
    }

    private function optionOrNull(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);
        if ($value === null) {
            return null;
        }
        $value = (string)$value;
        return $value === '' ? null : $value;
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
                $output->writeln(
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
                    $line .= ', detail=' . $this->sanitizeConsoleMessage($detail);
                }
                $output->writeln($line);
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
                    !empty($cap['transactions']) ? 'on' : 'off',
                    !empty($cap['locks']) ? 'on' : 'off',
                    !empty($cap['upsert']) ? 'on' : 'off',
                    !empty($cap['returning']) ? 'on' : 'off',
                    !empty($cap['stream']) ? 'on' : 'off',
                    !empty($cap['bulk']) ? 'on' : 'off'
                );
                $output->writeln($line);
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
                $output->writeln(sprintf(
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
