<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

final class EntityCacheRefreshPlanner
{
    public function __construct(
        private readonly GeneratorContext $context,
    ) {}

    public function plan(MapperIr $mapper, ResultMapIr $resultMap): ?EntityCacheRefreshPlan
    {
        $lookupMap = $resultMap->getDiscriminatorRootId() ?? $resultMap->getId();
        foreach ($mapper->getStatements() as $statement) {
            $bindings = $statement->getPrimaryKeyBindings();
            if ($bindings === [] || $statement->getResultMapId() !== $lookupMap) {
                continue;
            }

            // DataAccess follows the interface signature, which may differ from SQL and ID order.
            $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
            $paramPropertyMap = [];
            foreach ($method->getParameters() as $param) {
                $name = $param->getName();
                $paramPropertyMap[] = ['paramName' => $name, 'property' => $bindings[$name]];
            }
            return new EntityCacheRefreshPlan($statement->getId(), $paramPropertyMap);
        }

        return null;
    }
}
