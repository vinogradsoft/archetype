<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Schema\SchemaCompatibilityChecker;
use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Util\LocalPath;

/**
 * @internal Decide whether the generated SQL can run, before preparing hooks or opening a writer.
 * @phpstan-import-type SqlDiff from SchemaSqlGenerator
 * @phpstan-import-type Direction from SchemaSqlGenerator
 * @phpstan-import-type RollbackPolicy from SchemaSqlGenerator
 * @phpstan-import-type Compatibility from SchemaCompatibilityChecker
 */
final readonly class SchemaPreflight
{
    public SchemaMigration $migration;
    /** @var Direction */
    public array $selected;
    /** @var array{required:bool,verified:bool,planPath:?string,approvedSteps:int,totalSteps:int} */
    public array $manualApproval;
    /** @var array<string,mixed> */
    public array $report;

    /** @param SqlDiff $sql */
    public function __construct(SchemaOptions $options, public array $sql)
    {
        $this->selected = $selected = $sql[$options->direction];
        $this->migration = new SchemaMigration(
            $options, $sql['driver'], $selected['statements'], $sql[$options->oppositeDirection]['statements'],
        );
        $compatibility = $selected['compatibility'];
        $breaking = self::compatibilityError($options, $compatibility);
        if (!$options->preflightOnly && $breaking !== null) {
            throw $breaking;
        }

        $approvalError = null;
        $approved = 0;
        $total = count($selected['manual']);
        $required = $options->failOnUnapprovedManual && $total > 0;
        $path = $options->manualApprovalPlan;
        if ($path !== null || $required) {
            try {
                $pending = self::approvalPlan($path)->pendingSteps($sql, $options->direction);
                $approved = $total - count($pending);
                if ($pending !== []) {
                    throw new ToolException('Manual steps are not approved: ' . implode(', ', $pending), ToolException::EXIT_APPROVAL_BLOCK);
                }
            } catch (ToolException $error) {
                $approvalError = $error->exitCode() === ToolException::EXIT_APPROVAL_BLOCK
                    ? $error
                    : new ToolException($error->getMessage(), ToolException::EXIT_APPROVAL_BLOCK, $error);
                if (!$options->preflightOnly) {
                    throw $approvalError;
                }
            }
        }
        $verified = $path !== null && $approvalError === null;
        $manualApproved = $required && $verified;
        $this->manualApproval = [
            'required' => $required,
            'verified' => $verified,
            'planPath' => $verified ? $path : null,
            'approvedSteps' => $approved,
            'totalSteps' => $total,
        ];

        $history = self::historyError($sql['driver'], $selected['affectedTables']);
        $strict = self::manualError($options, $selected);
        $access = $options->allowManual || $manualApproved ? null : self::accessError($options, $selected, $sql['rollbackPolicy']);
        $repeat = self::idempotencyError($options, $selected);
        $transaction = null;
        if (!$this->migration->supportsTransactionScope()) {
            $transaction = new ToolException(
                'MySQL and MariaDB DDL can commit implicitly. Use --tx-scope=auto or none instead of --tx-scope=all.',
                ToolException::EXIT_INVALID_INPUT
            );
        }
        $first = $history ?? $strict ?? $access ?? $repeat ?? $transaction;
        if (!$options->preflightOnly && $first !== null) {
            throw $first;
        }

        // Report order differs from fail-fast precedence. Each rule runs only once.
        $reasons = [];
        foreach ([$breaking, $repeat, $strict, $approvalError, $access, $history, $transaction] as $failure) {
            if ($failure !== null) {
                $reasons[] = $failure->getMessage();
            }
        }
        $this->report = [
            'decision' => $reasons === [] ? 'apply' : 'block',
            'reasons' => $reasons,
            'risk' => $selected['risk']['overall'],
            'compatibility' => [
                'breakingCount' => count($compatibility['breaking']),
                'warningCount' => count($compatibility['warnings']),
                'strict' => $options->compatStrict,
            ],
            'idempotency' => [
                'idempotent' => $selected['idempotent'],
                'warnings' => $selected['idempotencyWarnings'],
                'strict' => $options->idempotentStrict,
            ],
            'manualPolicy' => [
                'manualCount' => $total,
                'allowManual' => $options->allowManual,
                'manualApproved' => $manualApproved,
                'strict' => $options->manualStrict,
                'rollbackMode' => $sql['rollbackPolicy']['mode'],
            ],
        ];
    }

    /** @param Compatibility $compatibility */
    public static function compatibilityError(SchemaOptions $options, array $compatibility): ?ToolException
    {
        $breaking = $compatibility['breaking'];
        if (!$options->compatStrict || $breaking === []) {
            return null;
        }
        $first = $breaking[0]['message'] ?? 'Breaking compatibility changes detected';
        $count = count($breaking);
        return new ToolException("Breaking compatibility changes detected ({$count}): {$first}", ToolException::EXIT_COMPAT_BLOCK);
    }

    /** @param Direction $sql */
    public static function assertSql(SchemaOptions $options, array $sql): void
    {
        $error = self::compatibilityError($options, $sql['compatibility'])
            ?? self::manualError($options, $sql) ?? self::idempotencyError($options, $sql);
        if ($error !== null) {
            throw $error;
        }
    }

    /** @param list<string> $tables */
    private static function historyError(string $driver, array $tables): ?ToolException
    {
        foreach ($tables as $table) {
            // MySQL table names may be case insensitive. A file-only preview cannot query the server setting.
            if (($driver === 'mysql' ? strtolower($table) : $table) === SchemaMigrationHistory::TABLE) {
                return new ToolException(
                    'Schema apply cannot change its own schema_migrations table.',
                    ToolException::EXIT_INVALID_INPUT
                );
            }
        }
        return null;
    }

    /** @param Direction $sql */
    private static function manualError(SchemaOptions $options, array $sql): ?ToolException
    {
        if (!$options->manualStrict || $sql['manual'] === []) {
            return null;
        }
        return new ToolException('Manual migration zones detected ' . self::manualSummary($sql), ToolException::EXIT_MANUAL_BLOCK);
    }

    /** @param Direction $sql */
    private static function manualSummary(array $sql): string
    {
        return '(' . count($sql['manual']) . '). ' . $sql['manual'][0]['message'];
    }

    /** @param Direction $sql */
    private static function idempotencyError(SchemaOptions $options, array $sql): ?ToolException
    {
        if (!$options->idempotentStrict || $sql['idempotent']) {
            return null;
        }
        $first = $sql['idempotencyWarnings'][0] ?? 'non-idempotent statements detected';
        $count = count($sql['idempotencyWarnings']);
        return new ToolException("Non-idempotent SQL diff ({$count}): {$first}", ToolException::EXIT_IDEMPOTENCY_BLOCK);
    }

    /**
     * @param Direction $sql
     * @param RollbackPolicy $policy
     */
    private static function accessError(SchemaOptions $options, array $sql, array $policy): ?ToolException
    {
        if ($options->direction === 'down' && $policy['mode'] === 'manual-only') {
            $detail = implode(' ', $policy['reasons']);
            $review = $sql['manual'] === []
                ? 'Use --allow-manual after reviewing the forward migration.'
                : $sql['manual'][0]['message'] . ' Approve the down steps with --fail-on-unapproved-manual and '
                    . '--manual-approval-plan or use --allow-manual after review.';
            return new ToolException(
                "Rollback is manual-only: {$detail} {$review}",
                ToolException::EXIT_ROLLBACK_BLOCK
            );
        }
        if ($sql['manual'] !== []) {
            return new ToolException(
                'Manual migration zones require explicit --allow-manual or approved up steps ' . self::manualSummary($sql),
                ToolException::EXIT_MANUAL_BLOCK
            );
        }
        return null;
    }

    private static function approvalPlan(?string $path): SchemaPlan
    {
        if ($path === null) {
            throw new ToolException(
                'Missing --manual-approval-plan for --fail-on-unapproved-manual',
                ToolException::EXIT_APPROVAL_BLOCK
            );
        }
        if (trim($path) === '') {
            throw new ToolException('Missing value for --manual-approval-plan', ToolException::EXIT_APPROVAL_BLOCK);
        }
        if (!LocalPath::isLocal($path) || !is_file($path)) {
            throw new ToolException('Manual approval plan not found: ' . $path, ToolException::EXIT_APPROVAL_BLOCK);
        }
        return SchemaPlan::load($path);
    }
}
