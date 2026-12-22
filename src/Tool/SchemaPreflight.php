<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Schema\SchemaCompatibilityChecker;
use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Util\LocalPath;

/**
 * @internal Decide whether the generated SQL can run, before preparing hooks or opening a writer.
 * @phpstan-import-type SqlDiff from SchemaSqlGenerator
 * @phpstan-type Compatibility array{breaking:array<int,array<string,mixed>>,warnings:array<int,array<string,mixed>>}
 */
final readonly class SchemaPreflight
{
    public SchemaMigration $migration;
    /** @var array{required:bool,verified:bool,planPath:?string,approvedSteps:int,totalSteps:int} */
    public array $manualApproval;
    /** @var array<string,mixed> */
    public array $report;

    /**
     * @param SqlDiff $sql
     * @param array<int,array<string,mixed>> $details
     */
    public function __construct(SchemaOptions $options, public array $sql, array $details)
    {
        $this->migration = new SchemaMigration(
            $options,
            $sql['driver'],
            $options->rollback ? $sql['rollback'] : $sql['statements']
        );
        $compatibility = (new SchemaCompatibilityChecker())->analyze($details);
        $breaking = self::compatibilityError($options, $compatibility);
        if (!$options->preflightOnly && $breaking !== null) {
            throw $breaking;
        }

        $approvalError = null;
        $approved = null;
        $path = $options->manualApprovalPlan;
        if ($path !== null || ($options->failOnUnapprovedManual && $sql['manual'] !== [])) {
            try {
                $approved = self::approve($path, $sql);
            } catch (ToolException $error) {
                $approvalError = $error->exitCode() === ToolException::EXIT_APPROVAL_BLOCK
                    ? $error
                    : new ToolException($error->getMessage(), ToolException::EXIT_APPROVAL_BLOCK, $error);
                if (!$options->preflightOnly) {
                    throw $approvalError;
                }
            }
        }
        $required = $options->failOnUnapprovedManual && $sql['manual'] !== [];
        $manualApproved = $required && $approved !== null;
        $this->manualApproval = [
            'required' => $required,
            'verified' => $approved !== null,
            'planPath' => $approved === null ? null : $path,
            'approvedSteps' => $approved ?? 0,
            'totalSteps' => $approved ?? 0,
        ];

        $history = self::historyError($sql['driver'], $details);
        $strict = self::manualError($options, $sql);
        $access = $options->allowManual || $manualApproved ? null : self::accessError($options, $sql);
        $repeat = self::idempotencyError($options, $sql);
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
            'compatibility' => [
                'breakingCount' => count($compatibility['breaking']),
                'warningCount' => count($compatibility['warnings']),
                'strict' => $options->compatStrict,
            ],
            'idempotency' => [
                'idempotent' => $sql['idempotent'],
                'warnings' => $sql['idempotencyWarnings'],
                'strict' => $options->idempotentStrict,
            ],
            'manualPolicy' => [
                'manualCount' => count($sql['manual']),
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

    /** @param SqlDiff $sql */
    public static function assertSql(SchemaOptions $options, array $sql): void
    {
        $error = self::manualError($options, $sql) ?? self::idempotencyError($options, $sql);
        if ($error !== null) {
            throw $error;
        }
    }

    /** @param array<int,array<string,mixed>> $details */
    private static function historyError(string $driver, array $details): ?ToolException
    {
        foreach ($details as $detail) {
            // MySQL table names may be case insensitive. A file-only preview cannot query the server setting.
            $table = (string)$detail['table'];
            if (($driver === 'mysql' ? strtolower($table) : $table) === SchemaMigrationHistory::TABLE) {
                return new ToolException(
                    'Schema apply cannot change its own schema_migrations table.',
                    ToolException::EXIT_INVALID_INPUT
                );
            }
        }
        return null;
    }

    /** @param SqlDiff $sql */
    private static function manualError(SchemaOptions $options, array $sql): ?ToolException
    {
        if (!$options->manualStrict || $sql['manual'] === []) {
            return null;
        }
        $first = $sql['manual'][0]['message'] ?? 'manual migration zones detected';
        $count = count($sql['manual']);
        return new ToolException("Manual migration zones detected ({$count}): {$first}", ToolException::EXIT_MANUAL_BLOCK);
    }

    /** @param SqlDiff $sql */
    private static function idempotencyError(SchemaOptions $options, array $sql): ?ToolException
    {
        if (!$options->idempotentStrict || $sql['idempotent']) {
            return null;
        }
        $first = $sql['idempotencyWarnings'][0] ?? 'non-idempotent statements detected';
        $count = count($sql['idempotencyWarnings']);
        return new ToolException("Non-idempotent SQL diff ({$count}): {$first}", ToolException::EXIT_IDEMPOTENCY_BLOCK);
    }

    /** @param SqlDiff $sql */
    private static function accessError(SchemaOptions $options, array $sql): ?ToolException
    {
        if (!$options->rollback && $sql['manual'] !== []) {
            $first = $sql['manual'][0]['message'] ?? 'manual migration zones detected';
            $count = count($sql['manual']);
            return new ToolException(
                "Manual migration zones require explicit --allow-manual ({$count}): {$first}",
                ToolException::EXIT_MANUAL_BLOCK
            );
        }
        if ($options->rollback && $sql['rollbackPolicy']['mode'] === 'manual-only') {
            $reasons = $sql['rollbackPolicy']['reasons'];
            $detail = $reasons === [] ? 'manual review required' : implode(' | ', $reasons);
            return new ToolException(
                "Rollback is manual-only: {$detail} (use --allow-manual to override).",
                ToolException::EXIT_ROLLBACK_BLOCK
            );
        }
        return null;
    }

    /** @param SqlDiff $sql */
    private static function approve(?string $path, array $sql): int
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
        return SchemaPlan::load($path)->verifyApproval($sql);
    }
}
