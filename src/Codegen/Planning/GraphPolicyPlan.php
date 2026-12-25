<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationArguments;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\ScalarType;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Sql\SqlIdentifiers;

/** @internal Resolve policy inputs in signature space and their effects in property space. */
final readonly class GraphPolicyPlan
{
    /**
     * @param array<string, GraphArgument> $arguments
     * @param array<string, list<string>|null> $types Allowed scalar types after assignments. Null accepts any scalar.
     * @param array<string, InsertKeyPlan> $assignments Reversible assignments after a confirmed write.
     * @param array<string, array{ResultMapIr, ?string}> $childTenants Exact class to map and tenant path, null for shared data.
     */
    private function __construct(
        public array $arguments,
        public array $types,
        public ?string $tenant,
        public array $assignments,
        public array $childTenants = [],
    ) {}

    public static function plan(
        LinkedMapping $linked,
        ResultMapIr $map,
        StatementIr $statement,
        SqlPlan $sql,
        ?RelationArguments $relation = null,
    ): ?self {
        // A creator-only UPDATE still has a protected column, even without context arguments.
        if ($relation !== null && $statement->kind === StatementIr::KIND_UPDATE) {
            self::checkUpdate($linked, $statement);
        }
        $tenant = $statement->tenantParam;
        $actor = $statement->write?->auditActorParam;
        if (!$statement->hasWriteContext()) {
            return null;
        }
        if ($tenant === $actor) {
            throw new StatementPlanException($statement, "Graph '{$statement->id}' needs distinct tenantParam and auditActorParam");
        }
        $arguments = $types = [];
        foreach ([[$tenant, GraphArgument::TENANT], [$actor, GraphArgument::ACTOR]] as [$param, $role]) {
            if ($param === null) {
                continue;
            }
            // Generated SQL can rename a binding, e.g. __actor to p__actor.
            $key = $sql->keys[$param] ?? null;
            foreach ([$sql->primary, ...$sql->alternatives] as $variant) {
                if ($key === null || ($variant->bindings[$key] ?? null) !== $param) {
                    throw new StatementPlanException($statement, "Missing policy binding '{$param}' in '{$statement->id}'");
                }
            }
            $arguments[$param] = $role;
            $types[$param] = match ($type = $statement->signature->parameters[$param]->name ?? null) {
                null => null,
                'float' => ['int', 'float'],
                'null' => throw new StatementPlanException($statement, "Graph policy parameter '{$param}' cannot require null"),
                default => [$type],
            };
        }

        $mapper = $linked->mapper;
        $fields = $linked->policyFields(
            $map, $statement, relation: $relation !== null, useWriteMap: $relation->writeOwner ?? true,
        );
        $org = $fields['tenant'] ?? null;
        if ($relation !== null) {
            $children = [];
            if ($tenant !== null) {
                foreach ($relation->children as $child) {
                    $type = $linked->resultColumns[$child->getId()]->type;
                    $path = $linked->policyFields(
                        $child, $statement, relation: true, useWriteMap: $relation->writeChild,
                    )['tenant'] ?? null;
                    $children[$type] = [$child, $path];
                }
            }
            return new self($arguments, $types, $org, [], $children);
        }
        $assignments = [];
        $insert = $statement->kind === StatementIr::KIND_INSERT;
        $update = $statement->kind === StatementIr::KIND_UPDATE;
        foreach ([
            [$org, $tenant, $insert || $update],
            [$fields['creator'] ?? null, $actor, $insert],
            [$fields['editor'] ?? null, $actor, $insert || $update],
        ] as [$path, $param, $assign]) {
            if ($path === null) {
                continue;
            }
            // UPSERT may have updated an existing row or done nothing. RETURNING * hydrates its own row.
            if (!$assign || $param === null || $statement->insert?->upsert !== null || $statement->insert?->assignToParam !== null) {
                continue;
            }
            if (in_array($path, $map->getIdProperties(), true)) {
                if ($path !== $org) {
                    throw new StatementPlanException($statement, "Audit field '{$path}' cannot be a graph identifier");
                }
                continue;
            }
            if (str_contains($path, '.') || $map->findField($path)?->getConverter() !== null) {
                throw new StatementPlanException($statement, "Graph policy column '{$path}' requires a direct scalar property");
            }
            $plan = InsertKeyPlanner::plan($mapper, $map, $map->getType(), $path, true);
            $target = (new PropertyAccessPlanner($map))->checkWrite($plan->assignment, mutable: true);
            // A synchronized value must round-trip without scalar coercion.
            if ($target !== null && (string) $target !== 'mixed') {
                $members = $target instanceof \ReflectionUnionType ? $target->getTypes() : [$target];
                $accepted = [];
                foreach ($members as $member) {
                    if ($member instanceof \ReflectionNamedType) {
                        $accepted[] = $member->getName();
                    }
                }
                $candidates = $types[$param] ?? array_column(ScalarType::cases(), 'value');
                $types[$param] = array_values(array_intersect($candidates, $accepted));
                if ($types[$param] === []) {
                    throw new StatementPlanException($statement, "Incompatible type for graph policy field '{$path}'");
                }
            }
            $assignments[$path] = $plan;
        }
        return new self($arguments, $types, $org, $assignments);
    }

    /** Check only the mapping's SET. The compiler plans audit assignments separately. */
    public static function checkUpdate(LinkedMapping $linked, StatementIr $statement): void
    {
        $creator = $linked->mapper->getAuditCreatedByColumn();
        $editor = $linked->mapper->getAuditUpdatedByColumn();
        if ($statement->tenantColumn === null && $creator === null && $editor === null) {
            return;
        }
        $targets = $linked->analyzer->updateTargets($statement);
        foreach ([
            [$statement->tenantColumn, 'tenant'],
            [$creator, 'audit'],
            [$editor, 'audit'],
        ] as [$name, $role]) {
            if ($name === null) {
                continue;
            }
            $column = SqlIdentifiers::unqualifiedColumn($name);
            $mask = $targets[strtoupper($column)] ?? null;
            if ($targets !== null && $mask === null) {
                continue;
            }
            $branch = is_string($mask) ? " in fields.{$mask}" : '';
            $reason = $targets === null ? '. Cannot determine SET targets' : '';
            throw new StatementPlanException(
                $statement, "Cannot confirm a stable {$role} column '{$column}'{$branch} for graph '{$statement->id}'{$reason}",
            );
        }
    }
}
