<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Planning\SqlPlan;
use Archetype\Codegen\Runtime\SqlClauses;
use Archetype\Database\SqlDialect;

/** @internal Diagnostics and explain use exactly the same SQL when the final shape is known. */
final class StatementSql
{
    public static function staticSql(SqlPlan $plan, string $id, ?SqlDialect $dialect): ?string
    {
        $variant = $plan->forDialect($dialect);
        if ($variant->nodes !== null || $variant->textParams !== []) {
            return null;
        }
        $sql = $variant->sql;
        foreach ($variant->filters as $filter) {
            $sql = SqlClauses::appendWhereClause($sql, $filter, $variant->lexerMode);
        }
        $lock = $plan->lockFor($dialect);
        return $lock === null ? $sql : SqlClauses::appendLockClause($sql, $lock, 'select ' . $id, $variant->lexerMode);
    }

    public static function runtimeShape(StatementIr $statement): ?string
    {
        return match (true) {
            $statement->isDynamic() => 'dynamic SQL',
            $statement->getPolicyScopeParam() !== null => 'runtime policy scope',
            $statement->getWithDeletedParam() !== null => 'optional soft-delete filter',
            $statement->getProjectionId() !== null => 'runtime projection',
            $statement->getCriteriaId() !== null => 'runtime criteria',
            $statement->getPaginationId() !== null => 'runtime pagination',
            default => null,
        };
    }

    /** @return array<string,array<string,mixed>> */
    public static function variants(SqlPlan $plan, ?SqlDialect $target, string $id, ?string $runtimeShape): array
    {
        $primary = $target->value ?? ($plan->alternatives === [] ? 'default' : 'standard');
        $choices = [$primary => $target];
        foreach (SqlDialect::cases() as $dialect) {
            $mode = $dialect->lexerMode();
            if (isset($plan->alternatives[$mode])) {
                $choices[$mode] ??= $dialect;
            }
            if (isset($plan->lockOverrides[$dialect->value])) {
                $choices[$dialect->value] = $dialect;
            }
        }

        $variants = [];
        foreach ($choices as $name => $dialect) {
            $variant = $plan->forDialect($dialect);
            $reason = $runtimeShape ?? ($variant->textParams === [] ? null : 'text substitution');
            $bindings = [];
            foreach ($variant->bindings as $key => $source) {
                $bindings[] = ['key' => $key, 'source' => $source];
            }
            $result = [
                'sql' => $reason === null ? self::staticSql($plan, $id, $dialect) : null,
                'bindings' => $bindings,
                'lock' => $plan->lockFor($dialect),
            ];
            if ($reason !== null) {
                $result['runtime'] = $reason;
                if ($variant->nodes === null) {
                    $result['template'] = $variant->sql;
                } else {
                    $result['nodes'] = SqlNodeExplanation::describe($variant->nodes);
                }
                $result['textInputs'] = $variant->textParams;
                $result['filters'] = $variant->filters;
                if ($variant->deferred !== null
                    && ($variant->deferred->insert !== [] || $variant->deferred->assignments !== [] || $variant->deferred->conditions !== [])
                ) {
                    $result['deferred'] = [
                        'insert' => $variant->deferred->insert,
                        'assignments' => $variant->deferred->assignments,
                        'conditions' => $variant->deferred->conditions,
                    ];
                }
            }
            $variants[$name] = $result;
        }
        return $variants;
    }
}
