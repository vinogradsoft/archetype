<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Codegen\Generator\Planner\SqlPlan;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;

/** @internal Diagnostics and explain use exactly the same SQL when the final shape is known. */
final class StatementSql
{
    public static function staticSql(SqlPlan $plan, string $id, bool $mysql, bool $mariaDb): ?string
    {
        $variant = $plan->forClient($mysql);
        if ($variant->nodes !== null || $variant->textParams !== []) {
            return null;
        }
        $sql = $variant->sql;
        foreach ($variant->filters as $filter) {
            $sql = SqlHelper::appendWhereClause($sql, $filter, $variant->lexerMode());
        }
        $lock = $mariaDb && $plan->shareMode !== null ? $plan->shareMode : $plan->lock;
        return $lock === null ? $sql : SqlHelper::appendLockClause($sql, $lock, 'select ' . $id, $variant->lexerMode());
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
    public static function variants(SqlPlan $plan, ?SqlTarget $target, string $id, ?string $runtimeShape): array
    {
        $primary = $target->value ?? ($plan->mysql !== null ? 'standard' : 'default');
        $choices = [$primary => [false, false]];
        if ($plan->mysql !== null) {
            $choices['mysql'] = [true, false];
        }
        if ($plan->shareMode !== null) {
            $choices['mariadb'] = [true, true];
        }

        $variants = [];
        foreach ($choices as $name => [$mysql, $mariaDb]) {
            $variant = $plan->forClient($mysql);
            $reason = $runtimeShape ?? ($variant->textParams === [] ? null : 'text substitution');
            $bindings = [];
            foreach ($variant->bindings as $key => $source) {
                $bindings[] = ['key' => $key, 'source' => $source];
            }
            $result = [
                'sql' => $reason === null ? self::staticSql($plan, $id, $mysql, $mariaDb) : null,
                'bindings' => $bindings,
                'lock' => $mariaDb ? $plan->shareMode : $plan->lock,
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
