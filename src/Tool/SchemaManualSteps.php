<?php
declare(strict_types=1);

namespace Archetype\Tool;

/**
 * @internal The editable review checklist is separate from the migration checksum.
 * @phpstan-type Step array{id:string,type:string,status:string,context?:array<string,mixed>,...}
 */
final class SchemaManualSteps
{
    /**
     * @param list<array<string,mixed>> $manual
     * @return list<Step>
     */
    public static function build(string $direction, array $manual): array
    {
        $steps = [];
        foreach ($manual as $index => $zone) {
            $steps[] = self::step(self::id($direction, $index), $zone);
        }
        return $steps;
    }

    /**
     * @param array<string,mixed> $zone
     * @return Step
     */
    private static function step(string $id, array $zone): array
    {
        $type = $zone['type'];
        $table = $zone['table'] ?? '';
        $column = $zone['column'] ?? '';
        $title = match ($type) {
            'rename_table_candidate' => 'Confirm table rename candidate',
            'rename_column_candidate' => 'Confirm column rename candidate',
            'data_migration_required' => 'Prepare explicit data migration',
            'backfill_required' => 'Backfill required before apply',
            'destructive_drop_table' => 'Review destructive table drop',
            'destructive_drop_column' => 'Review destructive column drop',
            default => 'Manual migration review required',
        };

        $checklist = [];
        if ($type === 'rename_table_candidate') {
            $checklist[] = 'Confirm whether add+drop table operations represent a rename.';
            $checklist[] = 'Prepare explicit RENAME TABLE migration script for production.';
            $checklist[] = 'Run data integrity checks before and after apply.';
        } elseif ($type === 'rename_column_candidate') {
            $checklist[] = $table !== ''
                ? "Confirm whether add+drop columns in {$table} represent a rename."
                : 'Confirm whether add+drop columns represent a rename.';
            $added = $zone['added'] ?? [];
            $dropped = $zone['dropped'] ?? [];
            if ($added !== []) {
                $checklist[] = 'Added columns: ' . implode(', ', $added) . '.';
            }
            if ($dropped !== []) {
                $checklist[] = 'Dropped columns: ' . implode(', ', $dropped) . '.';
            }
            $checklist[] = 'Prepare explicit rename/backfill SQL and verification query.';
        } elseif ($type === 'data_migration_required') {
            $target = $table !== '' && $column !== '' ? "{$table}.{$column}" : 'target column';
            $checklist[] = "Define data migration strategy for {$target}.";
            $checklist[] = 'Prepare backfill script and rollback path.';
            $checklist[] = 'Validate converted values with sampling query.';
        } elseif ($type === 'backfill_required') {
            $target = $table !== '' && $column !== '' ? "{$table}.{$column}" : 'target column';
            $checklist[] = "Backfill NULL values in {$target} before NOT NULL apply.";
            $checklist[] = 'Add validation query to ensure no NULL rows remain.';
            $checklist[] = 'Apply NOT NULL change only after successful validation.';
        } elseif ($type === 'destructive_drop_table') {
            $target = $table !== '' ? $table : 'target table';
            $checklist[] = "Confirm retention policy for {$target} data.";
            $checklist[] = 'Create backup/snapshot before destructive step.';
            $checklist[] = 'Schedule maintenance window and stakeholder approval.';
        } elseif ($type === 'destructive_drop_column') {
            $target = $table !== '' && $column !== '' ? "{$table}.{$column}" : 'target column';
            $checklist[] = "Confirm retention policy for {$target} data.";
            $checklist[] = 'Archive or migrate required data before drop.';
            $checklist[] = 'Run post-deploy query to validate dependent code paths.';
        } else {
            $checklist[] = 'Review manual migration zone and approve execution plan.';
            $checklist[] = 'Prepare explicit SQL script and rollback notes.';
            $checklist[] = 'Record verification evidence in release checklist.';
        }

        return [
            'id' => $id,
            'type' => $type,
            'title' => $title,
            'status' => 'pending',
            'checklist' => $checklist,
            'context' => self::context($zone),
            'sourceMessage' => (string)($zone['message'] ?? ''),
        ];
    }

    /**
     * @param array<string,mixed> $zone
     * @return array<string,mixed>
     */
    private static function context(array $zone): array
    {
        $context = [];
        foreach (['table', 'column', 'added', 'dropped'] as $key) {
            if (isset($zone[$key]) && $zone[$key] !== '') {
                $context[$key] = $zone[$key];
            }
        }
        return $context;
    }

    private static function id(string $direction, int $index): string
    {
        return sprintf('%s_manual_%03d', $direction, $index + 1);
    }

    /**
     * @param list<array<string,mixed>> $manual
     * @phpstan-assert list<Step> $steps
     */
    public static function validate(string $direction, mixed $steps, array $manual): void
    {
        self::assertShape($direction, $steps, $manual);
        self::assertCoverage($direction, $steps, $manual);
    }

    /**
     * @param list<array<string,mixed>> $manual
     * @phpstan-assert list<Step> $steps
     */
    private static function assertShape(string $direction, mixed $steps, array $manual): void
    {
        $path = "migration.{$direction}.manualSteps";
        if (!is_array($steps) || !array_is_list($steps)) {
            throw new ToolException("Invalid plan: {$path} must be list");
        }

        $manualTypes = array_fill_keys(array_column($manual, 'type'), true);
        foreach ($steps as $step) {
            if (!is_array($step)) {
                throw new ToolException("Invalid plan: {$path} entries must be objects");
            }
            $id = $step['id'] ?? null;
            if (!is_string($id) || preg_match('/^(?:up|down)_manual_[0-9]{3,}$/D', $id) !== 1) {
                throw new ToolException("Invalid plan: {$path}[].id must match {$direction}_manual_<nnn>");
            }
            if (!str_starts_with($id, $direction . '_')) {
                throw new ToolException("Invalid plan: {$path} contains a step for the wrong direction: {$id}");
            }
            $type = $step['type'] ?? null;
            if (!is_string($type) || $type === '') {
                throw new ToolException("Invalid plan: {$path}[].type must be non-empty string");
            }
            if ($manualTypes !== [] && !isset($manualTypes[$type])) {
                throw new ToolException("Invalid plan: {$path}[].type not found in migration.{$direction}.manual");
            }
            $title = $step['title'] ?? null;
            if (!is_string($title) || $title === '') {
                throw new ToolException("Invalid plan: {$path}[].title must be non-empty string");
            }
            $status = $step['status'] ?? null;
            if (!is_string($status) || !in_array($status, ['pending', 'approved', 'done'], true)) {
                throw new ToolException("Invalid plan: {$path}[].status must be pending|approved|done");
            }
            $checklist = $step['checklist'] ?? null;
            if (!is_array($checklist) || !array_is_list($checklist)) {
                throw new ToolException("Invalid plan: {$path}[].checklist must be list");
            }
            foreach ($checklist as $item) {
                if (!is_string($item) || trim($item) === '') {
                    throw new ToolException("Invalid plan: {$path}[].checklist items must be non-empty strings");
                }
            }
            if (($step['sourceMessage'] ?? null) !== null && !is_string($step['sourceMessage'])) {
                throw new ToolException("Invalid plan: {$path}[].sourceMessage must be string");
            }
            $context = array_key_exists('context', $step) ? $step['context'] : [];
            if (!is_array($context) || array_any($context, static fn($value, $key) => is_int($key))) {
                throw new ToolException("Invalid plan: {$path}[].context must be object");
            }
        }
    }

    /**
     * @param list<Step> $steps
     * @param list<array<string,mixed>> $manual
     */
    private static function assertCoverage(string $direction, array $steps, array $manual): void
    {
        if ($steps === [] && $manual !== []) {
            throw new ToolException("Manual approval plan must contain non-empty migration.{$direction}.manualSteps");
        }
        $expected = [];
        foreach ($manual as $index => $zone) {
            $expected[self::id($direction, $index)] = $zone;
        }
        $seen = [];
        foreach ($steps as $step) {
            $id = $step['id'];
            if (isset($seen[$id])) {
                throw new ToolException(
                    'Manual approval plan must cover all manual steps: duplicate step id ' . $id
                );
            }
            $seen[$id] = true;
            $context = $step['context'] ?? [];
            $target = self::context($expected[$id] ?? []);
            ksort($context);
            ksort($target);
            if (($expected[$id]['type'] ?? null) !== $step['type'] || $context !== $target) {
                throw new ToolException('Manual approval plan must cover all manual steps');
            }
        }
        if (count($seen) !== count($expected)) {
            throw new ToolException('Manual approval plan must cover all manual steps');
        }
    }

    /**
     * @param list<Step> $steps
     * @return list<string>
     */
    public static function pending(array $steps): array
    {
        $pending = [];
        foreach ($steps as $step) {
            if ($step['status'] === 'pending') {
                $pending[] = $step['id'];
            }
        }
        return $pending;
    }
}
