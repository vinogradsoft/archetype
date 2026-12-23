<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaResult;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @phpstan-import-type Direction from SchemaSqlGenerator */
final class SchemaCommand extends ScriptCommand
{
    protected function configure(): void
    {
        $this
            ->setName('schema')
            ->setDescription('Schema tooling (export/diff/plan/apply/status)')
            ->addArgument('action', InputArgument::REQUIRED, 'export, diff, apply, plan or status')
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'Choose pg or mysql for connections and SQL generation. Required for SQL between two mappings.')
            ->addOption('schema', null, InputOption::VALUE_REQUIRED, 'Select the schema for reads and plan metadata. Apply uses the connection for writes.')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Snapshot or migration plan file (export, plan)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Limit status rows and summary to the latest 1–5000 entries', '100')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Source snapshot file or db')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Target snapshot file or db')
            ->addOption('prev', null, InputOption::VALUE_REQUIRED, 'For plan: previous migration id (prev link)')
            ->addOption('verify-chain', null, InputOption::VALUE_REQUIRED, 'For plan: verify chain in dir/file/glob')
            ->addOption('pretty', null, InputOption::VALUE_NONE, 'Pretty-print JSON output')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the result as JSON')
            ->addOption('sql', null, InputOption::VALUE_NONE, 'Emit SQL diff')
            ->addOption('compat-strict', null, InputOption::VALUE_NONE, 'Reject breaking changes in the selected direction')
            ->addOption('manual-strict', null, InputOption::VALUE_NONE, 'Reject manual steps in the selected direction')
            ->addOption('idempotent-strict', null, InputOption::VALUE_NONE, 'Reject non-idempotent SQL in the selected direction')
            ->addOption('show-rollback', null, InputOption::VALUE_NONE, 'Show down checks and SQL after the up direction')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Skip migration SQL and history writes. Database inputs, hooks and report output still run.')
            ->addOption('preflight-only', null, InputOption::VALUE_NONE, 'Apply mode: build preflight decision/report without execution or hard-fail')
            ->addOption('rollback', null, InputOption::VALUE_NONE, 'Check and execute the down direction in apply mode')
            ->addOption('allow-manual', null, InputOption::VALUE_NONE, 'Allow apply even when manual migration zones are detected')
            ->addOption('fail-on-unapproved-manual', null, InputOption::VALUE_NONE, 'Require approval for the selected direction\'s manual steps in apply mode')
            ->addOption('manual-approval-plan', null, InputOption::VALUE_REQUIRED, 'Validate a reviewed plan. Pair with --fail-on-unapproved-manual to authorize its approved steps.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Reapply after checking the database and any success, running or unknown history entry')
            ->addOption('verify', null, InputOption::VALUE_NONE, 'Validate the saved plan and compare its checksum and ID with the current diff')
            ->addOption('lock-timeout', null, InputOption::VALUE_REQUIRED, 'Postgres lock timeout in seconds for apply mode', '30')
            ->addOption('tx-scope', null, InputOption::VALUE_REQUIRED, 'Apply transaction scope auto|all|none. Only PostgreSQL supports all for DDL.', 'auto')
            ->addOption('continue-on-error', null, InputOption::VALUE_NONE, 'Continue after statement errors and return 40 (requires --tx-scope=none)')
            ->addOption('retry', null, InputOption::VALUE_REQUIRED, 'Retry transient transaction failures after a failed begin or confirmed rollback', '0')
            ->addOption('retry-base-ms', null, InputOption::VALUE_REQUIRED, 'Apply retry base delay in ms', '50')
            ->addOption('retry-max-ms', null, InputOption::VALUE_REQUIRED, 'Apply retry max delay in ms', '1000')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Migration actor name for history (apply mode)')
            ->addOption('pre-hook', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Pre-apply hook script path (repeatable)')
            ->addOption('post-hook', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Post-apply hook script path (repeatable)')
            ->addOption('hook-env', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Extra env var names to pass into schema hooks')
            ->addOption('hook-policy', null, InputOption::VALUE_REQUIRED, 'Hook security policy: any|repo|repo-strict', 'any')
            ->addOption('hook-allow-root', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Hook allowlist root directory (repeatable, optional)')
            ->addOption('hook-timeout', null, InputOption::VALUE_REQUIRED, 'Hook timeout in seconds (repo-strict requires a positive value, otherwise 0 disables it)', '300')
            ->addOption('report-out', null, InputOption::VALUE_REQUIRED, 'For apply: write JSON report artifact (apply-report.json)')
            ->addOption('from-mapping', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Source mapping XML file or directory. Repeat in merge order.')
            ->addOption('to-mapping', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Target mapping XML file or directory. Repeat in merge order.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string)$input->getArgument('action');
        if ($action === '') {
            $this->writeError($output, 'Missing required argument: action');
            return Command::FAILURE;
        }

        // Preserve every path verbatim. MappingInput validates each entry in merge order.
        /** @var list<string> $fromMapping */
        $fromMapping = (array)$input->getOption('from-mapping');
        /** @var list<string> $toMapping */
        $toMapping = (array)$input->getOption('to-mapping');
        $options = new SchemaOptions(
            action: $action,
            db: $this->optionOrNull($input, 'db'),
            schema: $this->optionOrNull($input, 'schema'),
            out: $this->optionOrNull($input, 'out'),
            from: $this->optionOrNull($input, 'from'),
            to: $this->optionOrNull($input, 'to'),
            prev: $this->optionOrNull($input, 'prev'),
            // An empty verification path must never turn a check into a write.
            verifyChain: $input->getOption('verify-chain'),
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
            manualApprovalPlan: $input->getOption('manual-approval-plan'),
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
            fromMapping: $fromMapping,
            toMapping: $toMapping,
        );

        try {
            $result = (new SchemaTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            if ($options->json) {
                $this->writeJson($output, [
                    'ok' => false,
                    'action' => $options->action,
                    'error' => [
                        'message' => $e->getMessage(),
                        'code' => $e->exitCode(),
                    ],
                ], $options->pretty);
                return $e->exitCode();
            }
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        $this->renderResult($output, $result);
        return $result->hasStatementFailures() ? ToolException::EXIT_DB : Command::SUCCESS;
    }

    private function renderResult(OutputInterface $output, SchemaResult $result): void
    {
        if ($result->action === 'status') {
            $this->renderStatus($output, $result);
            return;
        }
        if ($result->action === 'export') {
            $this->writeLine($output, 'Exported schema to ' . (string)$result->outPath);
            return;
        }
        if ($result->action === 'plan') {
            $this->renderPlan($output, $result);
            return;
        }
        if ($result->sqlDiff === null) {
            $this->renderStructuralDiff($output, $result);
            return;
        }

        if ($result->json) {
            if ($result->action === 'apply') {
                $payload = $result->applyReport();
                if ($result->applyReportPath !== null) {
                    $payload['reportPath'] = $result->applyReportPath;
                }
                $this->writeJson($output, $payload, $result->pretty);
                return;
            }
            $this->writeJson($output, $result->sqlDiff, $result->pretty);
            return;
        }
        $sql = $result->sqlDiff;
        $this->writeLine($output, '-- ROLLBACK POLICY: ' . $sql['rollbackPolicy']['mode']);
        foreach ($sql['rollbackPolicy']['reasons'] as $reason) {
            $output->writeln('-- ROLLBACK REASON: ' . ConsoleText::message($reason), OutputInterface::OUTPUT_RAW);
        }
        if ($result->action === 'apply' && is_array($result->applyInfo['preflight'] ?? null)) {
            $preflight = $result->applyInfo['preflight'];
            $decision = (string)($preflight['decision'] ?? 'apply');
            $output->writeln('-- PREFLIGHT: ' . ConsoleText::message($decision), OutputInterface::OUTPUT_RAW);
            foreach ((array)($preflight['reasons'] ?? []) as $reason) {
                $output->writeln('-- PREFLIGHT REASON: ' . ConsoleText::message((string)$reason), OutputInterface::OUTPUT_RAW);
            }
        }
        $this->renderDirection($output, $result->direction, $sql[$result->direction]);
        if ($result->showRollback && $result->direction === 'up' && $sql['down']['statements'] !== []) {
            $output->writeln('-- ROLLBACK');
            $this->renderDirection($output, 'down', $sql['down']);
        }
        if ($result->action === 'apply') {
            $this->renderApplyOutcome($output, $result);
        }
    }

    /** @param Direction $sql */
    private function renderDirection(OutputInterface $output, string $direction, array $sql): void
    {
        $risk = $sql['risk'];
        $this->writeLine($output, sprintf(
            '-- RISK %s: %s (safe=%d, recheck=%d, manual=%d)',
            strtoupper($direction),
            $risk['overall'],
            $risk['summary']['safe'],
            $risk['summary']['recheck'],
            $risk['summary']['manual']
        ));
        foreach ($sql['compatibility']['breaking'] as $change) {
            $output->writeln('-- BREAKING: ' . ConsoleText::message($change['message']), OutputInterface::OUTPUT_RAW);
        }
        foreach ($sql['compatibility']['warnings'] as $change) {
            $output->writeln('-- WARN: ' . ConsoleText::message($change['message']), OutputInterface::OUTPUT_RAW);
        }
        $output->writeln('-- IDEMPOTENT: ' . ($sql['idempotent'] ? 'yes' : 'no'));
        foreach ($sql['idempotencyWarnings'] as $warning) {
            $output->writeln('-- IDEMPOTENCY: ' . ConsoleText::message($warning), OutputInterface::OUTPUT_RAW);
        }
        foreach ($sql['manual'] as $entry) {
            $message = (string)($entry['message'] ?? 'manual migration zone');
            $type = (string)($entry['type'] ?? 'manual');
            $output->writeln('-- MANUAL [' . ConsoleText::message($type) . ']: ' . ConsoleText::message($message), OutputInterface::OUTPUT_RAW);
        }
        foreach ($sql['statements'] as $statement) {
            $output->writeln(ConsoleText::sql($statement, '  ') . ';', OutputInterface::OUTPUT_RAW);
        }
    }

    private function renderApplyOutcome(OutputInterface $output, SchemaResult $result): void
    {
        $applyMode = (string)($result->applyInfo['mode'] ?? '');
        if ($applyMode === 'preflight') {
            $decision = (string)($result->applyInfo['preflight']['decision'] ?? 'apply');
            $output->writeln(sprintf(
                'Preflight only: %d statement(s) evaluated for %s (decision: %s).',
                $result->executedStatements,
                $result->direction,
                $decision
            ));
        } elseif ($result->hasStatementFailures()) {
            $this->writeError($output, sprintf(
                'Failed %d of %d statement(s) (%s).',
                $result->applyInfo['failedStatements'],
                $result->executedStatements,
                $result->direction
            ));
            foreach ($result->applyInfo['errors'] as $error) {
                $this->writeError($output, $error);
            }
        } elseif ($result->executedStatements === 0) {
            $output->writeln(sprintf('No statements to apply (%s).', $result->direction));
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
        if ($result->applyReportPath !== null) {
            $this->writeLine($output, 'Apply report written to ' . $result->applyReportPath);
        }
    }

    private function renderStatus(OutputInterface $output, SchemaResult $result): void
    {
        $payload = is_array($result->status) ? $result->status : [];
        if ($result->json) {
            $this->writeJson($output, $payload, $result->pretty);
            return;
        }

        $driver = (string)($payload['driver'] ?? 'unknown');
        $tableExists = (bool)($payload['tableExists'] ?? false);
        $limit = (int)($payload['limit'] ?? 0);
        $summary = is_array($payload['summary'] ?? null) ? $payload['summary'] : [];
        $rows = is_array($payload['rows'] ?? null) ? $payload['rows'] : [];
        $this->writeLine($output, sprintf(
            'Schema status: driver=%s table=%s limit=%d',
            $driver,
            $tableExists ? 'present' : 'missing',
            $limit
        ));
        if (!$tableExists) {
            $output->writeln('No schema_migrations table found.');
            return;
        }

        $this->writeLine($output, sprintf(
            'Summary: total=%d success=%d failed=%d running=%d other=%d',
            (int)($summary['total'] ?? 0),
            (int)($summary['success'] ?? 0),
            (int)($summary['failed'] ?? 0),
            (int)($summary['running'] ?? 0),
            (int)($summary['other'] ?? 0)
        ));
        $lastAppliedAt = $summary['lastAppliedAt'] ?? null;
        if (is_string($lastAppliedAt) && $lastAppliedAt !== '') {
            $this->writeLine($output, 'Last applied at: ' . $lastAppliedAt);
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
            $this->writeLine($output, sprintf(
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
                $output->writeln('  error: ' . ConsoleText::message($error), OutputInterface::OUTPUT_RAW);
            }
        }
    }

    private function renderPlan(OutputInterface $output, SchemaResult $result): void
    {
        if ($result->json) {
            $payload = [
                'planInfo' => $result->planInfo,
            ];
            if ($result->plan !== null) {
                $payload['plan'] = $result->plan;
            }
            $this->writeJson($output, $payload, $result->pretty);
            return;
        }
        if (($result->planInfo['mode'] ?? null) === 'verify') {
            $this->writeLine($output, 'Migration plan verified: ' . $result->outPath);
            return;
        }
        if (($result->planInfo['mode'] ?? null) === 'verify-chain') {
            $this->writeLine($output, sprintf(
                'Migration chain verified: %d file(s), baseline=%s, head=%s',
                (int)($result->planInfo['filesTotal'] ?? 0),
                (string)($result->planInfo['baseline'] ?? ''),
                (string)($result->planInfo['head'] ?? '')
            ));
            return;
        }
        $this->writeLine($output, 'Migration plan written to ' . $result->outPath);
    }

    private function renderStructuralDiff(OutputInterface $output, SchemaResult $result): void
    {
        $diff = $result->diff ?? ['changes' => []];
        if ($result->compatibility !== null) {
            $diff['compatibility'] = $result->compatibility;
        }
        if ($result->json) {
            $this->writeJson($output, $diff, $result->pretty);
            return;
        }

        $changes = $diff['changes'] ?? [];
        if ($changes === []) {
            $output->writeln('No changes');
            return;
        }
        foreach ($changes as $line) {
            $this->writeLine($output, (string)$line);
        }

        $compatibility = $result->compatibility;
        if (is_array($compatibility)) {
            $breaking = $compatibility['breaking'] ?? [];
            $warnings = $compatibility['warnings'] ?? [];
            foreach ($breaking as $entry) {
                $msg = is_array($entry) ? (string)($entry['message'] ?? 'breaking change') : (string)$entry;
                $output->writeln('<error>BREAKING: ' . OutputFormatter::escape(ConsoleText::message($msg)) . '</error>');
            }
            foreach ($warnings as $entry) {
                $msg = is_array($entry) ? (string)($entry['message'] ?? 'compatibility warning') : (string)$entry;
                $output->writeln('<comment>WARN: ' . OutputFormatter::escape(ConsoleText::message($msg)) . '</comment>');
            }
        }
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
}
