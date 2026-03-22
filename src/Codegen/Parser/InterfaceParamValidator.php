<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;

final class InterfaceParamValidator
{
    use MapperParserHelpers;

    /**
     * @return array<string, array{params:string[], paramTypes:array, returnType:?string, returnAllowsNull:bool}>
     */
    public function validate(MapperIr $mapper, string $interfaceFqcn): array
    {
        return $this->validateInterfaceParams($mapper, $interfaceFqcn);
    }

    private function validateInterfaceParams(MapperIr $mapper, string $interfaceFqcn): array
    {
        $reader = new InterfaceSignatureReader();
        $methodParams = $reader->read($interfaceFqcn);

        foreach ($mapper->getStatements() as $statement) {
            $method = $statement->getId();
            if (!isset($methodParams[$method])) {
                throw new MapperParseException("Method not found in interface {$interfaceFqcn}: {$method}");
            }
            $info = $methodParams[$method];
            $allowed = $info['params'];
            $paramTypes = $info['paramTypes'];
            $objectParams = $this->collectObjectParamNames($paramTypes);
            $bulkParam = $statement->getBulkParam();
            $bulkParamType = null;
            if ($bulkParam !== null) {
                if (!in_array($bulkParam, $allowed, true)) {
                    throw new MapperParseException("Unknown bulkParam '{$bulkParam}' for method {$method} in {$interfaceFqcn}");
                }
                $bulkParamType = $paramTypes[$bulkParam] ?? null;
                if ($bulkParamType === null) {
                    throw new MapperParseException("Missing type info for bulkParam '{$bulkParam}' in {$interfaceFqcn}");
                }
                if (!$this->isAllowedForeachCollectionType($bulkParamType)) {
                    throw new MapperParseException(
                        "bulkParam '{$bulkParam}' must be array/iterable in {$interfaceFqcn}"
                    );
                }
            }
            $statementParams = array_values(array_unique(array_merge($statement->getParamNames(), $statement->getTextParams())));
            $bindNames = $statement->getBindNames();
            if ($bindNames !== []) {
                $collisions = array_values(array_intersect($bindNames, $allowed));
                if ($collisions !== []) {
                    throw new MapperParseException(
                        'Bind name collides with method parameter for ' . $method . ': ' . implode(', ', $collisions)
                    );
                }
            }
            $statementParamRoots = [];
            foreach ($statementParams as $param) {
                [$root, $property] = $this->splitPropertyPath($param, 'SQL placeholder');
                if ($bulkParam !== null) {
                    if ($root === $bulkParam) {
                        if ($property === null) {
                            throw new MapperParseException(
                                "Placeholder '#{{$param}}' cannot reference bulkParam directly; use item fields"
                            );
                        }
                        if (str_contains($property, '.')) {
                            throw new MapperParseException(
                                "Nested bulk placeholder '{$param}' is not supported in {$interfaceFqcn}"
                            );
                        }
                        if (!$this->isValidIdentifier($property)) {
                            throw new MapperParseException("Invalid bulk placeholder '{$param}' in {$interfaceFqcn}");
                        }
                        continue;
                    }
                    if ($property === null && !in_array($root, $allowed, true)) {
                        if (!$this->isValidIdentifier($root)) {
                            throw new MapperParseException("Invalid bulk placeholder '{$param}' in {$interfaceFqcn}");
                        }
                        continue;
                    }
                    if ($property !== null && !in_array($root, $allowed, true)) {
                        throw new MapperParseException(
                            "Bulk placeholder '{$param}' must reference method parameter or bulk item field in {$interfaceFqcn}"
                        );
                    }
                }
                if ($property !== null) {
                    if (!in_array($root, $allowed, true)) {
                        throw new MapperParseException("Unknown parameter '{$root}' for method {$method} in {$interfaceFqcn}");
                    }
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isObjectParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for SQL placeholder '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $statementParamRoots[] = $root;
                    continue;
                }

                if (in_array($root, $allowed, true)) {
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isAllowedScalarParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for SQL placeholder '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $statementParamRoots[] = $root;
                    continue;
                }

                if ($bulkParam !== null) {
                    if (!$this->isValidIdentifier($root)) {
                        throw new MapperParseException("Invalid bulk placeholder '{$param}' in {$interfaceFqcn}");
                    }
                    continue;
                }

                if ($objectParams === []) {
                    throw new MapperParseException("Unknown parameter '{$param}' for method {$method} in {$interfaceFqcn}");
                }
                if (count($objectParams) > 1) {
                    throw new MapperParseException(
                        "Ambiguous property '{$param}' for SQL placeholder in {$interfaceFqcn}; use param.property"
                    );
                }
                $statementParamRoots[] = $objectParams[0];
            }

            $criteriaId = $statement->getCriteriaId();
            $criteriaParamName = null;
            if ($criteriaId !== null) {
                $criteriaClass = $mapper->getNamespace() . '\\' . $criteriaId;
                $foundCriteriaParam = false;
                foreach ($paramTypes as $paramName => $typeInfo) {
                    $type = $typeInfo['type'] ?? null;
                    if ($type === null) {
                        continue;
                    }
                    if (ltrim($type, '\\') === ltrim($criteriaClass, '\\')) {
                        $foundCriteriaParam = true;
                        $criteriaParamName = $paramName;
                        break;
                    }
                }
                if (!$foundCriteriaParam) {
                    throw new MapperParseException(
                        "criteria '{$criteriaId}' requires parameter of type '{$criteriaClass}'"
                    );
                }
            }

            $projectionId = $statement->getProjectionId();
            $projectionParamName = null;
            if ($projectionId !== null) {
                $projectionClass = $mapper->getNamespace() . '\\' . $projectionId;
                $foundProjectionParam = false;
                foreach ($paramTypes as $paramName => $typeInfo) {
                    $type = $typeInfo['type'] ?? null;
                    if ($type === null) {
                        continue;
                    }
                    if (ltrim($type, '\\') === ltrim($projectionClass, '\\')) {
                        $foundProjectionParam = true;
                        $projectionParamName = $paramName;
                        break;
                    }
                }
                if (!$foundProjectionParam) {
                    throw new MapperParseException(
                        "projection '{$projectionId}' requires parameter of type '{$projectionClass}'"
                    );
                }
            }

            $paginationId = $statement->getPaginationId();
            $paginationParamName = null;
            if ($paginationId !== null) {
                $paginationClass = $mapper->getNamespace() . '\\' . $paginationId;
                $foundPaginationParam = false;
                foreach ($paramTypes as $paramName => $typeInfo) {
                    $type = $typeInfo['type'] ?? null;
                    if ($type === null) {
                        continue;
                    }
                    if (ltrim($type, '\\') === ltrim($paginationClass, '\\')) {
                        $foundPaginationParam = true;
                        $paginationParamName = $paramName;
                        break;
                    }
                }
                if (!$foundPaginationParam) {
                    throw new MapperParseException(
                        "pagination '{$paginationId}' requires parameter of type '{$paginationClass}'"
                    );
                }
            }
            $withDeletedParam = $statement->getWithDeletedParam();
            if ($withDeletedParam !== null) {
                if (!in_array($withDeletedParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$withDeletedParam}' for withDeletedParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$withDeletedParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$withDeletedParam}' in {$interfaceFqcn}"
                    );
                }
                $type = strtolower((string)($typeInfo['type'] ?? ''));
                if ($type !== 'bool' && $type !== 'boolean') {
                    throw new MapperParseException(
                        "withDeletedParam '{$withDeletedParam}' must be bool in {$interfaceFqcn}"
                    );
                }
            }
            $policyScopeParamRoots = [];
            $policyScopeParam = $statement->getPolicyScopeParam();
            if ($policyScopeParam !== null) {
                if (!in_array($policyScopeParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$policyScopeParam}' for policyScopeParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$policyScopeParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$policyScopeParam}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isPolicyScopeProviderType($typeInfo)) {
                    throw new MapperParseException(
                        "policyScopeParam '{$policyScopeParam}' must implement \\Archetype\\Policy\\PolicyScopeProvider in {$interfaceFqcn}"
                    );
                }
                $policyScopeParamRoots[] = $policyScopeParam;
            }
            $tenantParamRoots = [];
            $tenantParam = $statement->getTenantParam();
            if ($tenantParam !== null) {
                if (!in_array($tenantParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$tenantParam}' for tenantParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$tenantParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$tenantParam}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "tenantParam '{$tenantParam}' must be scalar in {$interfaceFqcn}"
                    );
                }
                $tenantParamRoots[] = $tenantParam;
            }
            $auditBindParamRoots = [];
            foreach ($statement->getAuditBindParams() as $auditBindParam) {
                if (!in_array($auditBindParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$auditBindParam}' for auditActorParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$auditBindParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$auditBindParam}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "auditActorParam '{$auditBindParam}' must be scalar in {$interfaceFqcn}"
                    );
                }
                $auditBindParamRoots[] = $auditBindParam;
            }
            if ($bindNames !== [] && $statement->isDynamic()) {
                $this->validateBindExpressions($statement, $allowed, $paramTypes, $method, $interfaceFqcn);
            }
            $bindParamRoots = [];
            foreach ($statement->getBindParams() as $param) {
                if (in_array($param, $bindNames, true)) {
                    continue;
                }
                [$root, $property] = $this->splitPropertyPath($param, 'bind');
                if ($property !== null) {
                    if (!in_array($root, $allowed, true)) {
                        throw new MapperParseException("Unknown parameter '{$root}' for bind in {$interfaceFqcn}");
                    }
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isObjectParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for bind '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $bindParamRoots[] = $root;
                    continue;
                }

                if (!in_array($root, $allowed, true)) {
                    throw new MapperParseException("Unknown parameter '{$param}' for bind in {$interfaceFqcn}");
                }
                $typeInfo = $paramTypes[$root] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "Unsupported parameter type for bind '{$param}' in {$interfaceFqcn}"
                    );
                }
                $bindParamRoots[] = $root;
            }

            $selectKey = $statement->getSelectKey();
            $selectKeyParams = $selectKey ? array_merge($selectKey->getParams(), $selectKey->getTextParams()) : [];
            $keyFromParam = $selectKey?->getKeyFromParam();
            $testParams = $statement->getTestParams();
            $foreachCollections = $statement->getForeachCollections();
            $bindParams = $bindParamRoots;
            $keyParam = null;
            if ($selectKey !== null && $selectKey->getKeyProperty() !== null) {
                [$keyParam, $keyProperty] = $this->resolveKeyPropertyTarget(
                    $selectKey->getKeyProperty(),
                    $paramTypes,
                    [...$statementParams, ...$selectKeyParams]
                );
                $selectKey = new SelectKeyIr(
                    $selectKey->getSql(),
                    $selectKey->getOrder(),
                    $selectKey->getResultType(),
                    $selectKey->getParams(),
                    $selectKey->getTextParams(),
                    $keyProperty,
                    $keyParam,
                    $selectKey->getKeyFromParam()
                );
                $statement->setSelectKey($selectKey);
            }
            $selectKeyParamRoots = [];
            foreach ($selectKeyParams as $param) {
                [$root, $property] = $this->splitPropertyPath($param, 'selectKey placeholder');
                if ($property !== null) {
                    if (!in_array($root, $allowed, true)) {
                        throw new MapperParseException("Unknown parameter '{$root}' for selectKey in {$interfaceFqcn}");
                    }
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isObjectParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for selectKey placeholder '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $selectKeyParamRoots[] = $root;
                    continue;
                }

                if (!in_array($root, $allowed, true)) {
                    throw new MapperParseException("Unknown parameter '{$param}' for selectKey in {$interfaceFqcn}");
                }
                $typeInfo = $paramTypes[$root] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "Unsupported parameter type for selectKey placeholder '{$param}' in {$interfaceFqcn}"
                    );
                }
                $selectKeyParamRoots[] = $root;
            }

            $testParamRoots = [];
            foreach ($testParams as $param) {
                [$root, $property] = $this->splitPropertyPath($param, 'test expression');
                if ($property !== null) {
                    if (!in_array($root, $allowed, true)) {
                        throw new MapperParseException(
                            "Unknown parameter '{$root}' for test expression in {$interfaceFqcn}"
                        );
                    }
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isObjectOrArrayParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for test expression '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $testParamRoots[] = $root;
                    continue;
                }
                if (!in_array($root, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$param}' for test expression in {$interfaceFqcn}"
                    );
                }
                $testParamRoots[] = $root;
            }

            foreach ($foreachCollections as $param) {
                if (!in_array($param, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$param}' for foreach collection in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$param] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$param}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                    throw new MapperParseException(
                        "Unsupported parameter type for foreach collection '{$param}' in {$interfaceFqcn}"
                    );
                }
            }

            if ($keyFromParam !== null) {
                if (!in_array($keyFromParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$keyFromParam}' for selectKey keyFromParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$keyFromParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$keyFromParam}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "Unsupported parameter type for selectKey keyFromParam '{$keyFromParam}' in {$interfaceFqcn}"
                    );
                }
            }

            $writeMapId = $statement->getWriteMapId();
            if ($writeMapId !== null) {
                $writeMap = $mapper->getWriteMap($writeMapId);
                if ($writeMap === null) {
                    throw new MapperParseException("Unknown writeMap id: {$writeMapId}");
                }
                $targetType = $this->normalizeClassName($writeMap->getType());
                $candidates = [];
                foreach ($paramTypes as $paramName => $typeInfo) {
                    if ($typeInfo['type'] === null || $typeInfo['builtin']) {
                        continue;
                    }
                    if ($this->normalizeClassName($typeInfo['type']) === $targetType) {
                        $candidates[] = $paramName;
                    }
                }
                $writeParam = $statement->getWriteParam();
                if ($writeParam !== null) {
                    if (!in_array($writeParam, $allowed, true)) {
                        throw new MapperParseException("Unknown parameter '{$writeParam}' for writeMap in {$interfaceFqcn}");
                    }
                    if (!in_array($writeParam, $candidates, true)) {
                        throw new MapperParseException(
                            "writeParam '{$writeParam}' does not match writeMap type '{$writeMap->getType()}'"
                        );
                    }
                } else {
                    if ($candidates === []) {
                        throw new MapperParseException(
                            "writeMap '{$writeMapId}' requires parameter of type '{$writeMap->getType()}'"
                        );
                    }
                    if (count($candidates) > 1) {
                        throw new MapperParseException(
                            "writeMap '{$writeMapId}' is ambiguous; use writeParam"
                        );
                    }
                    $statement->setWriteParam($candidates[0]);
                }
            }

            $assignToParam = $statement->getAssignToParam();
            if ($assignToParam !== null) {
                if (!in_array($assignToParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$assignToParam}' for assignToParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$assignToParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException("Missing type info for parameter '{$assignToParam}' in {$interfaceFqcn}");
                }
                if (!$this->isObjectParamType($typeInfo)) {
                    throw new MapperParseException(
                        "assignToParam '{$assignToParam}' must reference an object parameter in {$interfaceFqcn}"
                    );
                }

                $returnType = $info['returnType'];
                if ($returnType !== null && $returnType !== 'mixed' && $returnType !== 'void') {
                    if ($this->isBuiltinType($returnType)) {
                        throw new MapperParseException(
                            "Unsupported return type '{$returnType}' with assignToParam in {$interfaceFqcn}"
                        );
                    }
                    if ($typeInfo['type'] === null || $typeInfo['builtin']) {
                        throw new MapperParseException(
                            "assignToParam '{$assignToParam}' requires class-typed parameter in {$interfaceFqcn}"
                        );
                    }
                    if ($this->normalizeClassName($typeInfo['type']) !== $this->normalizeClassName($returnType)) {
                        throw new MapperParseException(
                            "Return type '{$returnType}' does not match assignToParam '{$assignToParam}' in {$interfaceFqcn}"
                        );
                    }
                }
            }

            $used = array_values(array_unique([
                ...$statementParamRoots,
                ...$selectKeyParamRoots,
                ...$testParamRoots,
                ...$foreachCollections,
                ...$bindParams,
                ...$policyScopeParamRoots,
                ...$tenantParamRoots,
                ...$auditBindParamRoots,
            ]));
            if ($writeMapId !== null && $statement->getWriteParam() !== null) {
                $used[] = $statement->getWriteParam();
            }
            if ($assignToParam !== null) {
                $used[] = $assignToParam;
            }
            if ($criteriaParamName !== null) {
                $used[] = $criteriaParamName;
            }
            if ($projectionParamName !== null) {
                $used[] = $projectionParamName;
            }
            if ($paginationParamName !== null) {
                $used[] = $paginationParamName;
            }
            if ($bulkParam !== null) {
                $used[] = $bulkParam;
            }
            if ($withDeletedParam !== null) {
                $used[] = $withDeletedParam;
            }
            $used = array_values(array_unique($used));
            if ($keyFromParam !== null) {
                $used[] = $keyFromParam;
            }
            $extra = array_values(array_diff($allowed, $used));
            if ($keyParam !== null) {
                $extra = array_values(array_diff($extra, [$keyParam]));
            }
            if ($selectKey !== null && $selectKey->getKeyProperty() !== null) {
                $extra = $this->filterUnusedObjectParams($extra, $paramTypes);
            }
            if ($extra !== []) {
                throw new MapperParseException(
                    'Interface parameters not used in SQL for ' . $method . ': ' . implode(', ', $extra)
                );
            }
            $statement->setReturnType($info['returnType'], $info['returnAllowsNull']);
            $statement->setParamOrder($allowed);
        }

        return $methodParams;
    }


    private function validateBindExpressions(
        StatementIr $statement,
        array $methodParams,
        array $paramTypes,
        string $method,
        string $interfaceFqcn
    ): void {
        $nodes = $statement->getSqlNodes();
        if ($nodes === null) {
            return;
        }
        $bindNames = $statement->getBindNames();
        if ($bindNames === []) {
            return;
        }

        $methodParamSet = array_fill_keys($methodParams, true);
        $bindNameSet = array_fill_keys($bindNames, true);
        $seen = [];
        $this->validateBindNodes(
            $nodes,
            $methodParamSet,
            $paramTypes,
            $bindNameSet,
            $seen,
            [],
            [],
            $method,
            $interfaceFqcn
        );
    }


    private function validateBindNodes(
        array $nodes,
        array $methodParams,
        array $paramTypes,
        array $bindNames,
        array &$seen,
        array $availableBinds,
        array $locals,
        string $method,
        string $interfaceFqcn
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlBindNode) {
                $name = $node->getName();
                if (isset($seen[$name])) {
                    throw new MapperParseException("Duplicate <bind> name: {$name}");
                }
                foreach ($node->getExpr()->getParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    [$root, $property] = $this->splitPropertyPath($param, 'bind');
                    if ($property !== null) {
                        if (isset($methodParams[$root])) {
                            $typeInfo = $paramTypes[$root] ?? null;
                            if ($typeInfo === null) {
                                throw new MapperParseException(
                                    "Missing type info for parameter '{$root}' in {$interfaceFqcn}"
                                );
                            }
                            if (!$this->isObjectParamType($typeInfo)) {
                                throw new MapperParseException(
                                    "Unsupported parameter type for bind '{$param}' in {$interfaceFqcn}"
                                );
                            }
                            continue;
                        }
                        throw new MapperParseException("Unknown parameter '{$root}' for bind in {$interfaceFqcn}");
                    }
                    if (isset($methodParams[$root])) {
                        $typeInfo = $paramTypes[$root] ?? null;
                        if ($typeInfo === null) {
                            throw new MapperParseException(
                                "Missing type info for parameter '{$root}' in {$interfaceFqcn}"
                            );
                        }
                        if (!$this->isAllowedScalarParamType($typeInfo)) {
                            throw new MapperParseException(
                                "Unsupported parameter type for bind '{$param}' in {$interfaceFqcn}"
                            );
                        }
                        continue;
                    }
                    if (isset($availableBinds[$root])) {
                        continue;
                    }
                    if (isset($bindNames[$root])) {
                        throw new MapperParseException(
                            "Bind '{$root}' used before definition in {$method}"
                        );
                    }
                    throw new MapperParseException("Unknown parameter '{$param}' for bind in {$interfaceFqcn}");
                }
                $seen[$name] = true;
                $availableBinds[$name] = true;
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlTextNode) {
                $nodeParams = array_merge($node->getParams(), $node->getTextParams());
                foreach ($nodeParams as $param) {
                    if ($this->isLocalParam($param, $locals)
                        || isset($methodParams[$param])
                        || isset($availableBinds[$param])
                    ) {
                        continue;
                    }
                    if (isset($bindNames[$param])) {
                        throw new MapperParseException(
                            "Bind '{$param}' used before definition in {$method}"
                        );
                    }
                }
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlIfNode) {
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $locals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    $this->validateBindNodes(
                        $when->getChildren(),
                        $methodParams,
                        $paramTypes,
                        $bindNames,
                        $seen,
                        $availableBinds,
                        $locals,
                        $method,
                        $interfaceFqcn
                    );
                }
                $otherwise = $node->getOtherwise();
                if ($otherwise !== null) {
                    $this->validateBindNodes(
                        $otherwise,
                        $methodParams,
                        $paramTypes,
                        $bindNames,
                        $seen,
                        $availableBinds,
                        $locals,
                        $method,
                        $interfaceFqcn
                    );
                }
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlWhereNode) {
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $locals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlSetNode) {
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $locals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlTrimNode) {
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $locals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlForeachNode) {
                $nextLocals = $locals;
                $nextLocals[$node->getItem()] = 'item';
                if ($node->getIndex() !== null) {
                    $nextLocals[$node->getIndex()] = 'index';
                }
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $nextLocals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
        }
    }


    private function isAllowedScalarParamType(array $typeInfo): bool
    {
        $type = $typeInfo['type'];
        $builtin = $typeInfo['builtin'];

        if ($type === null) {
            return true;
        }
        if (!$builtin) {
            return false;
        }
        return in_array($type, ['int', 'float', 'string', 'bool', 'null'], true);
    }


    private function collectObjectParamNames(array $paramTypes): array
    {
        $names = [];
        foreach ($paramTypes as $name => $info) {
            if ($this->isObjectParamType($info)) {
                $names[] = $name;
            }
        }
        return $names;
    }


    private function isObjectOrArrayParamType(array $typeInfo): bool
    {
        if ($this->isObjectParamType($typeInfo)) {
            return true;
        }
        if (!$typeInfo['builtin']) {
            return false;
        }
        return in_array($typeInfo['type'], ['array', 'iterable'], true);
    }


    private function isPolicyScopeProviderType(array $typeInfo): bool
    {
        $type = $typeInfo['type'] ?? null;
        if ($type === null || ($typeInfo['builtin'] ?? false)) {
            return false;
        }
        $normalized = ltrim($type, '\\');
        if ($normalized === 'Archetype\\Policy\\PolicyScopeProvider') {
            return true;
        }
        if (!class_exists($normalized) && !interface_exists($normalized)) {
            return false;
        }
        return is_subclass_of($normalized, 'Archetype\\Policy\\PolicyScopeProvider');
    }


    private function resolveKeyPropertyTarget(
        string $raw,
        array $paramTypes,
        array $placeholderParams
    ): array {
        $raw = trim($raw);
        if ($raw === '') {
            throw new MapperParseException('selectKey keyProperty is empty');
        }

        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MapperParseException("Unsupported keyProperty path: {$raw}");
        }

        if (count($parts) === 2) {
            [$paramName, $property] = $parts;
            if (!$this->isValidIdentifier($paramName) || !$this->isValidIdentifier($property)) {
                throw new MapperParseException("Invalid keyProperty: {$raw}");
            }
        } else {
            $paramName = null;
            $property = $parts[0];
            if (!$this->isValidIdentifier($property)) {
                throw new MapperParseException("Invalid keyProperty: {$raw}");
            }
        }

        if ($paramName === null) {
            $objectParams = [];
            foreach ($paramTypes as $name => $info) {
                if ($this->isObjectParamType($info)) {
                    $objectParams[] = $name;
                }
            }
            if (count($objectParams) === 1) {
                $paramName = $objectParams[0];
            } elseif ($objectParams === []) {
                throw new MapperParseException("keyProperty '{$raw}' requires an object parameter");
            } else {
                throw new MapperParseException("Ambiguous keyProperty '{$raw}'; use param.property");
            }
        }

        $typeInfo = $paramTypes[$paramName] ?? null;
        if ($typeInfo === null || !$this->isObjectParamType($typeInfo)) {
            throw new MapperParseException("keyProperty '{$raw}' must reference an object parameter");
        }

        if (in_array($paramName, $placeholderParams, true)) {
            throw new MapperParseException(
                "Object parameter '{$paramName}' cannot be used in SQL placeholders"
            );
        }

        return [$paramName, $property];
    }


    private function filterUnusedObjectParams(array $extra, array $paramTypes): array
    {
        $remaining = [];
        foreach ($extra as $name) {
            $info = $paramTypes[$name] ?? null;
            if ($info === null) {
                $remaining[] = $name;
                continue;
            }
            if ($this->isObjectParamType($info)) {
                continue;
            }
            $remaining[] = $name;
        }
        return $remaining;
    }
}
