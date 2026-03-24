<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class EntityCacheRefreshPlanner
{
    public function __construct(
        private readonly GeneratorContext $context,
    ) {}

    /**
     * Find the first eligible SELECT statement for entity cache refresh.
     *
     * Selection semantics: iterate mapper statements in declaration order,
     * take first that passes eligibility + param matching. No sorting,
     * no "best" candidate selection.
     */
    public function plan(MapperIr $mapper, ResultMapIr $resultMap): ?EntityCacheRefreshPlan
    {
        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        foreach ($mapper->getStatements() as $statement) {
            if (!$this->statementSupportsRefresh($statement, $resultMap)) {
                continue;
            }

            $paramToProperty = $this->matchParams($statement, $idColumns, $idProperties);
            if ($paramToProperty === null) {
                continue;
            }

            // Build paramPropertyMap in orderedParams order (not idColumns order)
            $paramPropertyMap = [];
            foreach ($this->context->orderedParams($statement) as $paramName) {
                $property = $paramToProperty[$paramName] ?? null;
                if ($property === null) {
                    $paramPropertyMap = [];
                    break;
                }
                $paramPropertyMap[] = ['paramName' => $paramName, 'property' => $property];
            }

            if ($paramPropertyMap === [] && $this->context->orderedParams($statement) !== []) {
                continue;
            }

            return new EntityCacheRefreshPlan($statement->getId(), $paramPropertyMap);
        }

        return null;
    }

    private function statementSupportsRefresh(StatementIr $statement, ResultMapIr $resultMap): bool
    {
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            return false;
        }
        if ($statement->getResultMapId() !== $resultMap->getId()) {
            return false;
        }
        if ($statement->isStream()) {
            return false;
        }
        if ($statement->isDynamic()) {
            return false;
        }
        if (
            $statement->getCriteriaId() !== null
            || $statement->getProjectionId() !== null
            || $statement->getPaginationId() !== null
        ) {
            return false;
        }
        if ($statement->getLockMode() !== null || $statement->getLockWait() !== null) {
            return false;
        }
        if ($statement->getPolicyScopeParam() !== null) {
            return false;
        }
        if ($statement->getSoftDeleteColumn() !== null || $statement->getWithDeletedParam() !== null) {
            return false;
        }
        if ($statement->getTenantColumn() !== null || $statement->getTenantParam() !== null) {
            return false;
        }
        if ($statement->getGlobalFilters() !== [] || $statement->getGlobalFilterParams() !== []) {
            return false;
        }
        if ($statement->getTextParams() !== [] || $statement->getTextSubstitution() !== null) {
            return false;
        }
        return true;
    }

    /**
     * @param string[] $idColumns
     * @param string[] $idProperties
     * @return array<string, string>|null paramName → property
     */
    private function matchParams(
        StatementIr $statement,
        array $idColumns,
        array $idProperties,
    ): ?array {
        $paramNames = $this->context->orderedParams($statement);
        if (count($paramNames) !== count($idColumns)) {
            return null;
        }

        $available = array_fill_keys($paramNames, true);
        $used = [];
        $mappedParams = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            if ($property === null || $property === '') {
                return null;
            }
            $candidates = array_values(array_unique([$property, $column]));
            $match = null;
            foreach ($candidates as $candidate) {
                if (isset($available[$candidate]) && !isset($used[$candidate])) {
                    $match = $candidate;
                    break;
                }
            }
            if ($match === null) {
                return null;
            }
            $used[$match] = true;
            $mappedParams[$idx] = $match;
        }
        if (count($used) !== count($available)) {
            return null;
        }

        $sql = $statement->getSql();
        $paramToProperty = [];
        foreach ($idColumns as $idx => $column) {
            $paramName = $mappedParams[$idx] ?? null;
            $property = $idProperties[$idx] ?? null;
            if ($paramName === null || $property === null || $property === '') {
                return null;
            }
            $columnPattern = preg_quote($column, '/');
            $paramPattern = preg_quote($paramName, '/');
            $pattern = '/\b' . $columnPattern . '\b\s*=\s*(?:#\{' . $paramPattern . '\}|:' . $paramPattern . '\b)/i';
            if (preg_match($pattern, $sql) !== 1) {
                return null;
            }
            $paramToProperty[$paramName] = $property;
        }

        return $paramToProperty;
    }
}
