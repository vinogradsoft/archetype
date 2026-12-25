<?php
declare(strict_types=1);

namespace Archetype\Schema;

/**
 * @internal Each statement keeps its operation from rendering through plan verification.
 * @phpstan-type Statement array{self,string}
 * @phpstan-type DirectionRisk array{
 *   overall:string,
 *   summary:array{safe:int,recheck:int,manual:int},
 *   steps:list<array{index:int,operation:string,level:string,reason:string,statement:string}>
 * }
 * @phpstan-type Assessment array{
 *   statements:list<string>,risk:DirectionRisk,idempotent:bool,idempotencyWarnings:list<string>
 * }
 */
enum SchemaOperation: string
{
    case CreateTable = 'create_table';
    case DropTable = 'drop_table';
    case AddColumn = 'add_column';
    case DropColumn = 'drop_column';
    case ModifyColumn = 'modify_column';
    case ChangeType = 'change_type';
    case SetNotNull = 'set_not_null';
    case DropNotNull = 'drop_not_null';
    case SetDefault = 'set_default';
    case DropDefault = 'drop_default';
    case AddPrimaryKey = 'add_primary_key';
    case DropPrimaryKey = 'drop_primary_key';
    case ReplacePrimaryKey = 'replace_primary_key';
    case AddForeignKey = 'add_foreign_key';
    case DropForeignKey = 'drop_foreign_key';
    case CreateIndex = 'create_index';
    case DropIndex = 'drop_index';

    /**
     * @param list<Statement> $operations
     * @return Assessment
     */
    public static function assess(string $driver, array $operations): array
    {
        $statements = $steps = $warnings = [];
        $summary = ['safe' => 0, 'recheck' => 0, 'manual' => 0];
        foreach ($operations as $index => [$operation, $sql]) {
            $statements[] = $sql;
            [$level, $reason, $idempotent] = $operation->assessment($driver);
            if (!$idempotent) {
                $warnings[] = sprintf('Statement #%d is not idempotent: %s', $index + 1, $sql);
            }
            $summary[$level]++;
            $steps[] = [
                'index' => $index + 1,
                'operation' => $operation->value,
                'level' => $level,
                'reason' => $reason,
                'statement' => $sql,
            ];
        }
        return [
            'statements' => $statements,
            'risk' => [
                'overall' => $summary['manual'] > 0 ? 'manual' : ($summary['recheck'] > 0 ? 'recheck' : 'safe'),
                'summary' => $summary,
                'steps' => $steps,
            ],
            'idempotent' => $warnings === [],
            'idempotencyWarnings' => $warnings,
        ];
    }

    /** @return array{'safe'|'recheck'|'manual',string,bool} */
    private function assessment(string $driver): array
    {
        $locks = 'Schema operation may affect locks/performance. Verify in a maintenance window.';
        return match ($this) {
            self::CreateTable => ['safe', 'Idempotent guarded DDL statement.', true],
            self::DropTable => ['manual', 'Destructive table drop requires manual validation.', true],
            self::DropColumn => ['manual', 'Destructive column drop requires manual validation.', $driver === 'pgsql'],
            self::ChangeType => ['manual', 'Column type change may require explicit data migration.', false],
            self::ModifyColumn => ['manual', 'Column modify may require backfill and manual checks.', false],
            self::SetNotNull => ['manual', 'NOT NULL tighten requires backfill validation.', false],
            self::DropIndex, self::DropPrimaryKey, self::DropForeignKey => ['recheck', $locks, $driver === 'pgsql'],
            self::AddColumn, self::CreateIndex, self::AddForeignKey, self::AddPrimaryKey, self::ReplacePrimaryKey
                => ['recheck', $locks, false],
            self::DropNotNull, self::SetDefault, self::DropDefault
                => ['recheck', 'Non-idempotent statement requires additional review.', false],
        };
    }
}
