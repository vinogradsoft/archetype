<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaResult;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class SchemaCommand extends ScriptCommand
{
    protected function configure(): void
    {
        $this
            ->setName('schema')
            ->setDescription('Schema tooling (export/diff/plan/apply/status)')
            ->addArgument('action', InputArgument::REQUIRED, 'export, diff, apply, plan or status')
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'Select DB driver (pg|mysql)')
            ->addOption('schema', null, InputOption::VALUE_REQUIRED, 'Override schema/database name')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Output file for export')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'For status: max history rows', '100')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Source snapshot file or db')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Target snapshot file or db')
            ->addOption('prev', null, InputOption::VALUE_REQUIRED, 'For plan: previous migration id (prev link)')
            ->addOption('verify-chain', null, InputOption::VALUE_REQUIRED, 'For plan: verify chain in dir/file/glob')
            ->addOption('pretty', null, InputOption::VALUE_NONE, 'Pretty-print JSON output')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON diff')
            ->addOption('sql', null, InputOption::VALUE_NONE, 'Emit SQL diff')
            ->addOption('compat-strict', null, InputOption::VALUE_NONE, 'Fail when breaking compatibility changes are detected')
            ->addOption('manual-strict', null, InputOption::VALUE_NONE, 'Fail when manual migration zones are detected in SQL diff')
            ->addOption('idempotent-strict', null, InputOption::VALUE_NONE, 'Fail when SQL diff contains non-idempotent statements')
            ->addOption('show-rollback', null, InputOption::VALUE_NONE, 'Print rollback SQL section for --sql mode')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do not execute SQL in apply mode')
            ->addOption('preflight-only', null, InputOption::VALUE_NONE, 'Apply mode: build preflight decision/report without execution or hard-fail')
            ->addOption('rollback', null, InputOption::VALUE_NONE, 'Apply rollback (down) SQL in apply mode')
            ->addOption('allow-manual', null, InputOption::VALUE_NONE, 'Allow apply even when manual migration zones are detected')
            ->addOption('fail-on-unapproved-manual', null, InputOption::VALUE_NONE, 'In apply mode, block execution when manual zones are not explicitly approved in plan')
            ->addOption('manual-approval-plan', null, InputOption::VALUE_REQUIRED, 'Path to plan.json with approved manualSteps for apply strict mode')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Force apply even if migration history says already applied')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'For plan: verify existing plan file against generated checksum/id')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Postgres lock timeout in seconds for apply mode', '30')
            ->addOption('tx-scope', null, InputOption::VALUE_REQUIRED, 'Apply transaction scope: auto|all|none', 'auto')
            ->addOption('continue-on-error', null, InputOption::VALUE_NONE, 'Apply policy: continue on statement errors (requires --tx-scope=none)')
            ->addOption('retry', null, InputOption::VALUE_REQUIRED, 'Apply policy: retry attempts for retriable DB errors', '0')
            ->addOption('retry-base-ms', null, InputOption::VALUE_REQUIRED, 'Apply retry base delay in ms', '50')
            ->addOption('retry-max-ms', null, InputOption::VALUE_REQUIRED, 'Apply retry max delay in ms', '1000')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Migration actor name for history (apply mode)')
            ->addOption('pre-hook', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Pre-apply hook script path (repeatable)')
            ->addOption('post-hook', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Post-apply hook script path (repeatable)')
            ->addOption('hook-env', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Extra env var names to pass into schema hooks')
            ->addOption('hook-policy', null, InputOption::VALUE_REQUIRED, 'Hook security policy: any|repo|repo-strict', 'any')
            ->addOption('hook-allow-root', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Hook allowlist root directory (repeatable, optional)')
            ->addOption('hook-timeout', null, InputOption::VALUE_REQUIRED, 'Hook timeout in seconds (0 disables timeout)', '300')
            ->addOption('report-out', null, InputOption::VALUE_REQUIRED, 'For apply: write JSON report artifact (apply-report.json)')
            ->addOption('from-mapping', null, InputOption::VALUE_REQUIRED, 'Source mapping XML directory for schema')
            ->addOption('to-mapping', null, InputOption::VALUE_REQUIRED, 'Target mapping XML directory for schema');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string)$input->getArgument('action');
        if ($action === '') {
            $this->writeError($output, 'Missing required argument: action');
            return Command::FAILURE;
        }

        $options = new SchemaOptions(
            action: $action,
            db: $this->optionOrNull($input, 'db'),
            schema: $this->optionOrNull($input, 'schema'),
            out: $this->optionOrNull($input, 'out'),
            from: $this->optionOrNull($input, 'from'),
            to: $this->optionOrNull($input, 'to'),
            prev: $this->optionOrNull($input, 'prev'),
            verifyChain: $this->optionOrNull($input, 'verify-chain'),
            pretty: (bool)$input->getOption('pretty'),
            json: (bool)$input->getOption('json'),
            sql: (bool)$input->getOption('sql'),
            compatStrict: (bool)$input->getOption('compat-strict'),
            manualStrict: (bool)$input->getOption('manual-strict'),
            idempotentStrict: (bool)$input->getOption('idempotent-strict'),
            showRollback: (bool)$input->getOption('show-rollback'),
            dryRun: (bool)$input->getOption('dry-run'),
            preflightOnly: (bool)$input->getOption('preflight-only'),
            rollback: (bool)$input->getOption('rollback'),
            allowManual: (bool)$input->getOption('allow-manual'),
            failOnUnapprovedManual: (bool)$input->getOption('fail-on-unapproved-manual'),
            manualApprovalPlan: $this->optionOrNull($input, 'manual-approval-plan'),
            force: (bool)$input->getOption('force'),
            verify: (bool)$input->getOption('verify'),
            lockTimeoutSeconds: max(0, (int)$input->getOption('lock-timeout')),
            txScope: (string)$input->getOption('tx-scope'),
            stopOnError: !(bool)$input->getOption('continue-on-error'),
            retryAttempts: max(0, (int)$input->getOption('retry')),
            retryBaseDelayMs: max(0, (int)$input->getOption('retry-base-ms')),
            retryMaxDelayMs: max(0, (int)$input->getOption('retry-max-ms')),
            actor: $this->optionOrNull($input, 'actor'),
            preHooks: $this->optionList($input, 'pre-hook'),
            postHooks: $this->optionList($input, 'post-hook'),
            hookEnvAllowlist: $this->optionList($input, 'hook-env'),
            hookPolicy: (string)$input->getOption('hook-policy'),
            hookAllowedRoots: $this->optionList($input, 'hook-allow-root'),
            hookTimeoutSeconds: max(0, (int)$input->getOption('hook-timeout')),
            reportOut: $this->optionOrNull($input, 'report-out'),
            statusLimit: max(1, (int)$input->getOption('limit')),
            fromMapping: $this->optionOrNull($input, 'from-mapping'),
            toMapping: $this->optionOrNull($input, 'to-mapping'),
        );

        try {
            $result = (new SchemaTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            if ($options->json) {
                $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
                if ($options->pretty) {
                    $flags |= JSON_PRETTY_PRINT;
                }
                $output->writeln((string)json_encode([
                    'ok' => false,
                    'action' => $options->action,
                    'error' => [
                        'message' => $e->getMessage(),
                        'code' => $e->exitCode(),
                    ],
                ], $flags));
                return $e->exitCode();
            }
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        $this->renderResult($output, $result);
        return Command::SUCCESS;
    }

    private function renderResult(OutputInterface $output, SchemaResult $result): void
    {
        if ($result->action === 'status') {
            $payload = is_array($result->status) ? $result->status : [];
            if ($result->json) {
                $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
                if ($result->pretty) {
                    $flags |= JSON_PRETTY_PRINT;
                }
                $output->writeln((string)json_encode($payload, $flags));
                return;
            }

            $driver = (string)($payload['driver'] ?? 'unknown');
            $tableExists = (bool)($payload['tableExists'] ?? false);
            $limit = (int)($payload['limit'] ?? 0);
            $summary = is_array($payload['summary'] ?? null) ? $payload['summary'] : [];
            $rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
            $output->writeln(sprintf(
                'Schema status: driver=%s table=%s limit=%d',
                $driver,
                $tableExists ? 'present' : 'missing',
                $limit
            ));
            if (!$tableExists) {
                $output->writeln('No schema_migrations table found.');
                return;
            }

            $output->writeln(sprintf(
                'Summary: total=%d success=%d failed=%d running=%d other=%d',
                (int)($summary['total'] ?? 0),
                (int)($summary['success'] ?? 0),
                (int)($summary['failed'] ?? 0),
                (int)($summary['running'] ?? 0),
                (int)($summary['other'] ?? 0)
            ));
            $lastAppliedAt = $summary['lastAppliedAt'] ?? null;
            if (is_string($lastAppliedAt) && $lastAppliedAt !== '') {
                $output->writeln('Last applied at: ' . $lastAppliedAt);
            }
            if ($rows === []) {
                $output->writeln('No migration history entries.');
                return;
            }
            foreach ($rows as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $status = strtoupper((string)($entry['status'] ?? 'unknown'));
                $direction = strtoupper((string)($entry['direction'] ?? '-'));
                $migrationId = (string)($entry['migrationId'] ?? '');
                $statements = (int)($entry['statementsCount'] ?? 0);
                $actor = (string)($entry['actor'] ?? '-');
                $appliedAt = (string)($entry['appliedAt'] ?? '');
                $output->writeln(sprintf(
                    '[%s] %s migration=%s statements=%d actor=%s appliedAt=%s',
                    $status,
                    $direction,
                    $migrationId,
                    $statements,
                    $actor !== '' ? $actor : '-',
                    $appliedAt !== '' ? $appliedAt : '-'
                ));
                $error = (string)($entry['error'] ?? '');
                if ($error !== '') {
                    $output->writeln('  error: ' . $this->sanitizeConsoleMessage($error));
                }
            }
            return;
        }

        if ($result->action === 'export') {
            $output->writeln('Exported schema to ' . (string)$result->outPath);
            return;
        }

            if ($result->action === 'plan') {
                if ($result->json && $result->planInfo !== null) {
                $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
                if ($result->pretty) {
                    $flags |= JSON_PRETTY_PRINT;
                }
                $payload = [
                    'planInfo' => $result->planInfo,
                ];
                if ($result->plan !== null) {
                    $payload['plan'] = $result->plan;
                }
                $output->writeln((string)json_encode($payload, $flags));
                return;
            }
            if ($result->json || $result->outPath === null || $result->outPath === '') {
                $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
                if ($result->pretty) {
                    $flags |= JSON_PRETTY_PRINT;
                }
                $output->writeln((string)json_encode($result->plan, $flags));
                return;
            }
            if (($result->planInfo['mode'] ?? null) === 'verify') {
                $output->writeln('Migration plan verified: ' . $result->outPath);
                return;
            }
            if (($result->planInfo['mode'] ?? null) === 'verify-chain') {
                $output->writeln(sprintf(
                    'Migration chain verified: %d file(s), baseline=%s, head=%s',
                    (int)($result->planInfo['filesTotal'] ?? 0),
                    (string)($result->planInfo['baseline'] ?? ''),
                    (string)($result->planInfo['head'] ?? '')
                ));
                return;
            }
            $output->writeln('Migration plan written to ' . $result->outPath);
            return;
        }

        if ($result->sqlDiff !== null) {
            if ($result->json) {
                if ($result->action === 'apply') {
                    $payload = [
                        'sqlDiff' => $result->sqlDiff,
                        'apply' => $result->applyInfo ?? [
                        'mode' => $result->dryRun ? 'dry-run' : 'execute',
                        'direction' => $result->direction,
                        'applied' => $result->applied,
                        'skipped' => $result->skipped,
                        'forced' => false,
                        'statementsTotal' => $result->executedStatements,
                    ],
                ];
                    if ($result->applyReportPath !== null && $result->applyReportPath !== '') {
                        $payload['reportPath'] = $result->applyReportPath;
                    }
                    $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
                    if ($result->pretty) {
                        $flags |= JSON_PRETTY_PRINT;
                    }
                    $output->writeln((string)json_encode($payload, $flags));
                    return;
                }
                $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
                if ($result->pretty) {
                    $flags |= JSON_PRETTY_PRINT;
                }
                $output->writeln((string)json_encode($result->sqlDiff, $flags));
                return;
            }
            $warnings = $result->sqlDiff['warnings'] ?? [];
            $idempotencyWarnings = $result->sqlDiff['idempotencyWarnings'] ?? [];
            $manual = $result->sqlDiff['manual'] ?? [];
            $rollbackPolicy = $result->sqlDiff['rollbackPolicy'] ?? null;
            $risk = $result->sqlDiff['risk'] ?? null;
            $idempotent = (bool)($result->sqlDiff['idempotent'] ?? false);
            $statements = $result->sqlDiff['statements'] ?? [];
            if ($result->action === 'apply' && $result->direction === 'down') {
                $statements = $result->sqlDiff['rollback'] ?? [];
            }
            foreach ($warnings as $warning) {
                $output->writeln('-- WARN: ' . $this->sanitizeConsoleMessage((string)$warning));
            }
            foreach ($idempotencyWarnings as $warning) {
                $output->writeln('-- IDEMPOTENCY: ' . $this->sanitizeConsoleMessage((string)$warning));
            }
            foreach ($manual as $entry) {
                if (is_array($entry)) {
                    $message = (string)($entry['message'] ?? 'manual migration zone');
                    $type = (string)($entry['type'] ?? 'manual');
                    $output->writeln('-- MANUAL [' . $this->sanitizeConsoleMessage($type) . ']: ' . $this->sanitizeConsoleMessage($message));
                } else {
                    $output->writeln('-- MANUAL: ' . $this->sanitizeConsoleMessage((string)$entry));
                }
            }
            if (is_array($rollbackPolicy)) {
                $mode = (string)($rollbackPolicy['mode'] ?? 'auto');
                $output->writeln('-- ROLLBACK POLICY: ' . $this->sanitizeConsoleMessage($mode));
                foreach ((array)($rollbackPolicy['reasons'] ?? []) as $reason) {
                    $output->writeln('-- ROLLBACK REASON: ' . $this->sanitizeConsoleMessage((string)$reason));
                }
            }
            if (is_array($risk)) {
                foreach (['up', 'down'] as $dir) {
                    $payload = $risk[$dir] ?? null;
                    if (!is_array($payload)) {
                        continue;
                    }
                    $overall = (string)($payload['overall'] ?? 'safe');
                    $summary = is_array($payload['summary'] ?? null) ? $payload['summary'] : [];
                    $safe = (int)($summary['safe'] ?? 0);
                    $recheck = (int)($summary['recheck'] ?? 0);
                    $manualCount = (int)($summary['manual'] ?? 0);
                    $output->writeln(sprintf(
                        '-- RISK %s: %s (safe=%d, recheck=%d, manual=%d)',
                        strtoupper($dir),
                        $overall,
                        $safe,
                        $recheck,
                        $manualCount
                    ));
                }
            }
            $output->writeln('-- IDEMPOTENT: ' . ($idempotent ? 'yes' : 'no'));
            if ($result->action === 'apply' && is_array($result->applyInfo['preflight'] ?? null)) {
                $preflight = $result->applyInfo['preflight'];
                $decision = (string)($preflight['decision'] ?? 'apply');
                $output->writeln('-- PREFLIGHT: ' . $this->sanitizeConsoleMessage($decision));
                foreach ((array)($preflight['reasons'] ?? []) as $reason) {
                    $output->writeln('-- PREFLIGHT REASON: ' . $this->sanitizeConsoleMessage((string)$reason));
                }
            }
            foreach ($statements as $statement) {
                $output->writeln($statement . ';');
            }
            if ($result->showRollback) {
                $rollback = $result->sqlDiff['rollback'] ?? [];
                if ($rollback !== []) {
                    $output->writeln('-- ROLLBACK');
                    foreach ($rollback as $statement) {
                        $output->writeln($statement . ';');
                    }
                }
            }
            if ($result->action === 'apply') {
                $applyMode = (string)($result->applyInfo['mode'] ?? '');
                if ($applyMode === 'preflight') {
                    $decision = (string)($result->applyInfo['preflight']['decision'] ?? 'apply');
                    $output->writeln(sprintf(
                        'Preflight only: %d statement(s) evaluated for %s (decision: %s).',
                        $result->executedStatements,
                        $result->direction,
                        $decision
                    ));
                } elseif ($result->skipped) {
                    $output->writeln(sprintf(
                        'Skipped: migration already applied for %s.',
                        $result->direction
                    ));
                } elseif ($result->dryRun) {
                    $output->writeln(sprintf(
                        'Dry run: %d statement(s) prepared for %s.',
                        $result->executedStatements,
                        $result->direction
                    ));
                } else {
                    $output->writeln(sprintf(
                        'Applied %d statement(s) (%s).',
                        $result->executedStatements,
                        $result->direction
                    ));
                }
                if ($result->applyReportPath !== null && $result->applyReportPath !== '') {
                    $output->writeln('Apply report written to ' . $result->applyReportPath);
                }
            }
            return;
        }

        $diff = $result->diff ?? ['changes' => []];
        if ($result->compatibility !== null) {
            $diff['compatibility'] = $result->compatibility;
        }
        if ($result->json) {
            $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
            if ($result->pretty) {
                $flags |= JSON_PRETTY_PRINT;
            }
            $output->writeln((string)json_encode($diff, $flags));
            return;
        }

        $changes = $diff['changes'] ?? [];
        if ($changes === []) {
            $output->writeln('No changes');
            return;
        }
        foreach ($changes as $line) {
            $output->writeln((string)$line);
        }

        $compatibility = $result->compatibility;
        if (is_array($compatibility)) {
            $breaking = $compatibility['breaking'] ?? [];
            $warnings = $compatibility['warnings'] ?? [];
            foreach ($breaking as $entry) {
                $msg = is_array($entry) ? (string)($entry['message'] ?? 'breaking change') : (string)$entry;
                $output->writeln('<error>BREAKING: ' . $this->sanitizeConsoleMessage($msg) . '</error>');
            }
            foreach ($warnings as $entry) {
                $msg = is_array($entry) ? (string)($entry['message'] ?? 'compatibility warning') : (string)$entry;
                $output->writeln('<comment>WARN: ' . $this->sanitizeConsoleMessage($msg) . '</comment>');
            }
        }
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

    /**
     * @return list<string>
     */
    private function optionList(InputInterface $input, string $name): array
    {
        $value = $input->getOption($name);
        if (!is_array($value)) {
            return [];
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $entry = trim((string)$item);
            if ($entry === '') {
                continue;
            }
            $items[] = $entry;
        }
        return $items;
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
