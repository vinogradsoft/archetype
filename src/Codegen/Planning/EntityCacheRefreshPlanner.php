<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

final class EntityCacheRefreshPlanner
{
    public function plan(MapperIr $mapper, ResultMapIr $resultMap): ?EntityCacheRefreshPlan
    {
        $lookupMap = $resultMap->getDiscriminatorRootId() ?? $resultMap->getId();
        foreach ($mapper->getStatements() as $statement) {
            $bindings = $statement->primaryKeyBindings;
            if ($bindings === [] || $statement->resultMapId !== $lookupMap) {
                continue;
            }

            // DataAccess follows the interface signature, which may differ from SQL and ID order.
            $paramPropertyMap = [];
            foreach ($statement->getParamOrder() as $name) {
                $paramPropertyMap[] = ['paramName' => $name, 'property' => $bindings[$name]];
            }
            return new EntityCacheRefreshPlan($statement->id, $paramPropertyMap);
        }

        return null;
    }
}
