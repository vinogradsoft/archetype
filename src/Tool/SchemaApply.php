<?php
declare(strict_types=1);

namespace Archetype\Tool;

/** @internal Coordinate hooks, database effects and the report for a checked migration. */
final readonly class SchemaApply
{
    public function __construct(private string $repoRoot)
    {
    }

    public function run(SchemaPreflight $preflight): SchemaResult
    {
        $migration = $preflight->migration;
        $sql = $preflight->sql;
        $options = $migration->options;
        $direction = $migration->direction;
        $mode = $migration->mode;
        $migrationId = $migration->id;
        $executedStatements = count($migration->statements);
        $hooks = new SchemaHooks(new HookSecurityPolicy($this->repoRoot), $options);
        $details = [
            'migrationId' => $migrationId,
            'statementsTotal' => $executedStatements,
            'manualCount' => count($sql['manual']),
            'idempotent' => $sql['idempotent'],
        ];
        $hookPayload = [
            'direction' => $direction,
            'mode' => $mode,
            ...$details,
            'forced' => $options->force,
        ];
        $pre = $hooks->run('pre', $hookPayload);

        $execution = null;
        $alreadyApplied = false;
        if ($migration->isExecutable()) {
            [$client] = (new DatabaseConnector())->connect($migration->driver);
            $execution = (new SchemaMigrationExecutor($client))->execute($migration);
            $alreadyApplied = $execution === null;
        }
        $skipped = $options->preflightOnly || $executedStatements === 0 || $alreadyApplied;
        $historyRecorded = $execution !== null;
        $attempts = $execution['attempts'] ?? 0;
        $errors = $execution['errors'] ?? [];
        $failedStatements = count($errors);
        $applied = $historyRecorded && $errors === [];
        $post = $hooks->run('post', $hookPayload + [
            'applied' => $applied,
            'skipped' => $skipped,
            'historyRecorded' => $historyRecorded,
            'failedStatements' => $failedStatements,
        ]);

        $applyInfo = [
            'mode' => $mode,
            'direction' => $direction,
            ...$details,
            'applied' => $applied,
            'skipped' => $skipped,
            'forced' => $options->force,
            'historyRecorded' => $historyRecorded,
            'history' => [
                'status' => $execution['status'] ?? ($alreadyApplied ? 'success' : null),
                'startedAt' => $execution['startedAt'] ?? null,
                'finishedAt' => $execution['finishedAt'] ?? null,
                'error' => $execution['error'] ?? null,
                'checksum' => $historyRecorded || $alreadyApplied ? $migrationId : null,
                'actor' => $migration->actor,
            ],
            'failedStatements' => $failedStatements,
            'errors' => $errors,
            'rollbackPolicy' => $sql['rollbackPolicy'],
            'manualApproval' => $preflight->manualApproval,
            'preflight' => $preflight->report,
            'hooks' => ['pre' => $pre, 'post' => $post],
            'policy' => [
                'txScope' => $migration->txScope,
                'txEffective' => $historyRecorded && $migration->transactional,
                'stopOnError' => $options->stopOnError,
                'retryAttempts' => $options->retryAttempts,
                'retryUsed' => max(0, $attempts - 1),
                'attempts' => $attempts,
                'retryBaseDelayMs' => $options->retryBaseDelayMs,
                'retryMaxDelayMs' => $options->retryMaxDelayMs,
                'lockTimeoutSeconds' => $options->lockTimeoutSeconds,
                'actor' => $migration->actor,
                'hookPolicy' => $hooks->policy,
                'hookAllowedRoots' => $hooks->allowedRoots,
                'hookTimeoutSeconds' => $hooks->timeoutSeconds,
            ],
        ];
        $reportPath = $options->reportOut === '' ? null : $options->reportOut;
        $result = new SchemaResult(
            action: 'apply',
            sqlDiff: $sql,
            json: $options->json,
            pretty: $options->pretty,
            showRollback: $options->showRollback,
            applied: $applied,
            dryRun: $options->dryRun || $options->preflightOnly,
            direction: $direction,
            executedStatements: $executedStatements,
            skipped: $skipped,
            applyInfo: $applyInfo,
            applyReportPath: $reportPath
        );
        if ($reportPath !== null) {
            SchemaFiles::writeJson($reportPath, $result->applyReport(), $options->pretty, 'JSON artifact');
        }
        return $result;
    }
}
