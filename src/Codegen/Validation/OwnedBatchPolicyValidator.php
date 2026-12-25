<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlIdentifiers;

/** @internal An owned batch receives only the collection, never the graph's captured tenant or actor. */
final class OwnedBatchPolicyValidator
{
    public static function validate(
        LinkedMapping $linked,
        ResultMapIr $owner,
        RelationMapIr $relation,
        string $operation,
        StatementIr $statement,
    ): void
    {
        foreach ($linked->graph->targets($owner, $relation) as $target) {
            $reason = self::unsupportedPolicy($linked, $target, $statement);
            if ($reason === null) {
                continue;
            }
            $property = $relation->getProperty();
            throw (new MappingException(
                "{$operation} statement '{$statement->id}' for '{$owner->getId()}.{$property}' cannot write "
                . "resultMap '{$target->getId()}': {$reason}. Use a per-child statement instead."
            ))->inDefinition('resultMap', $owner->getId(), property: $property);
        }
    }

    private static function unsupportedPolicy(
        LinkedMapping $linked,
        ResultMapIr $target,
        StatementIr $statement,
    ): ?string
    {
        // Without an interface the collection and a policy parameter can have the same name.
        if ($statement->tenantParam !== null) {
            return 'the batch cannot bind the session tenant';
        }
        if ($statement->write?->auditActorParam !== null) {
            return 'the batch cannot bind the captured audit actor';
        }

        $mapper = $linked->mapper;
        $tenant = $mapper->getTenantColumn();
        if ($tenant !== null) {
            // Opting out on the batch does not remove the child's tenant. A physical column can
            // be visible only in a writeMap used by one of the child's own graph methods.
            $writes = [$statement->id, ...$target->getInsertIds(), ...$target->getUpdateIds(), ...$target->getDeleteIds()];
            foreach ($writes as $id) {
                foreach ($linked->policyColumnBindings($target, $id, $tenant, $mapper->getTenantParam()) as [, $path]) {
                    return "the batch cannot enforce the tenant policy for '{$path}'";
                }
                if ($linked->statements[$id]->statement->tenantParam !== null) {
                    return "the child statement '{$id}' requires tenant scope";
                }
            }
        }

        // A creator-only UPDATE takes no actor, but must still preserve the original creator.
        $creator = $mapper->getAuditCreatedByColumn();
        if ($statement->kind === StatementIr::KIND_UPDATE && $creator !== null) {
            $column = SqlIdentifiers::unqualifiedColumn($creator);
            $targets = $linked->analyzer->updateTargets($statement);
            if ($targets === null) {
                return "cannot verify that the SET clause preserves the audit creator column '{$column}'";
            }
            if (isset($targets[strtoupper($column)])) {
                return "the UPDATE assigns the audit creator column '{$column}'";
            }
        }
        return null;
    }
}
