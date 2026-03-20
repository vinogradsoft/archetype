<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\CollectionKeyColumnCandidates;
use Archetype\Codegen\Generator\CollectionKeyMutationDetector;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\ResultMapTokenPropertyResolver;
use Archetype\Codegen\Generator\StatementPatternSql;
use Archetype\Codegen\Generator\WriteMapPropertyMatcher;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

final class MapperMethodRenderer
{
    private readonly L2CollectionCachePlanner $collectionCachePlanner;
    private readonly L2CacheSyncRenderer $l2CacheSyncRenderer;
    private int $embeddableCounter = 0;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly RelationCodeRenderer $relationRenderer
    ) {
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
        $this->l2CacheSyncRenderer = new L2CacheSyncRenderer();
    }

    public function render(StatementIr $statement, MapperIr $mapper): string
    {
        $this->embeddableCounter = 0;
        $methodName = $statement->getId();
        $params = $this->context->orderedParams($statement);
        $method = $this->context->getInterfaceMethod($mapper, $methodName);
        $signature = $method ? $this->context->renderReflectionSignature($method) : $this->context->renderParamSignature($params);
        $args = $method ? $this->context->renderArgsListFromReflection($method) : $this->context->renderArgsList($params);

        $returnDecl = $this->context->renderReturnDecl($statement);
        if ($statement->getKind() === StatementIr::KIND_SELECT) {
            $resultMapId = $statement->getResultMapId();
            if ($resultMapId === null) {
                return $this->renderSelectScalarMethod($statement, $signature, $args, $returnDecl);
            }
            $resultMap = $mapper->getResultMap($resultMapId);
            if ($resultMap === null) {
                throw new \RuntimeException("Unknown resultMap id: {$resultMapId}");
            }
            $builder = $this->context->buildMethodName($resultMap);
            $returnType = $statement->getReturnType();
            $returnAllowsNull = $statement->returnAllowsNull();
            if ($returnType === 'void') {
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$this->dataAccess->{$methodName}({$args});
                return;
            }
PHP;
            }
            if (in_array($returnType, ['int', 'float', 'string', 'bool'], true)) {
                throw new \RuntimeException("Unsupported select return type: {$returnType}");
            }
            if ($this->relationRenderer->resultMapHasRelations($resultMap)) {
                return $this->relationRenderer->renderSelectWithRelations(
                    $statement,
                    $mapper,
                    $resultMap,
                    $signature,
                    $args,
                    $returnDecl
                );
            }
            $idColumns = $this->context->resultMapIdColumns($resultMap);
            $keyExpr = $this->context->renderInlineKeyExpr('$row', $idColumns, '');
            $typeLiteral = $this->context->identityTypeLiteral($resultMap);
            $snapshotMethod = $resultMap->hasDiscriminator()
                ? 'snapshotEntity'
                : $this->context->snapshotMethodName($resultMap);
            $stream = $statement->isStream();
            $identityEnabled = $idColumns !== []
                && !$statement->isReadOnly()
                && !$statement->isNoIdentity();
            $entityCacheLookupKeyExpr = $this->renderEntityCacheLookupKeyExpr($statement, $method, $resultMap);
            $entityCacheEnabled = $identityEnabled && $entityCacheLookupKeyExpr !== null;

            if ($stream) {
                if (!$identityEnabled) {
                    return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        return (function () use (\$data): iterable {
            foreach (\$data as \$row) {
                yield \$this->objectConstructor->{$builder}(\$row);
            }
        })();
    }
PHP;
                }
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        return (function () use (\$data): iterable {
            foreach (\$data as \$row) {
                \$__key = {$keyExpr};
                if (\$__key !== null) {
                    \$__existing = \$this->identityGet({$typeLiteral}, \$__key);
                    if (\$__existing !== null) {
                        yield \$__existing;
                        continue;
                    }
                }
                \$__entity = \$this->objectConstructor->{$builder}(\$row);
                \$this->identityPut({$typeLiteral}, \$__key, \$__entity);
                \$this->snapshotPut({$typeLiteral}, \$__key, \$this->{$snapshotMethod}(\$__entity));
                yield \$__entity;
            }
        })();
    }
PHP;
            }

            $isCollection = $returnType === 'array' || $returnType === 'iterable';
            if ($isCollection) {
                if (!$identityEnabled) {
                    return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$items = [];
        foreach (\$data as \$row) {
            \$items[] = \$this->objectConstructor->{$builder}(\$row);
        }
        return \$items;
    }
PHP;
                }
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$items = [];
        foreach (\$data as \$row) {
            \$__key = {$keyExpr};
            if (\$__key !== null) {
                \$__existing = \$this->identityGet({$typeLiteral}, \$__key);
                if (\$__existing !== null) {
                    \$items[] = \$__existing;
                    continue;
                }
            }
            \$__entity = \$this->objectConstructor->{$builder}(\$row);
            \$this->identityPut({$typeLiteral}, \$__key, \$__entity);
            \$this->snapshotPut({$typeLiteral}, \$__key, \$this->{$snapshotMethod}(\$__entity));
            \$items[] = \$__entity;
        }
        return \$items;
    }
PHP;
            }
            $nullBlock = $returnAllowsNull
                ? "        if (\$row === null) {\n            return null;\n        }"
                : "        if (\$row === null) {\n            throw new \\RuntimeException('No rows returned for {$methodName}');\n        }";
            if (!$identityEnabled) {
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$row = \$data[0] ?? null;
{$nullBlock}
        return \$this->objectConstructor->{$builder}(\$row);
    }
PHP;
            }
            if (!$entityCacheEnabled) {
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$row = \$data[0] ?? null;
{$nullBlock}
        \$__key = {$keyExpr};
        if (\$__key !== null) {
            \$__existing = \$this->identityGet({$typeLiteral}, \$__key);
            if (\$__existing !== null) {
                return \$__existing;
            }
        }
        \$__entity = \$this->objectConstructor->{$builder}(\$row);
        \$this->identityPut({$typeLiteral}, \$__key, \$__entity);
        \$this->snapshotPut({$typeLiteral}, \$__key, \$this->{$snapshotMethod}(\$__entity));
        return \$__entity;
    }
PHP;
            }
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$__lookupKey = {$entityCacheLookupKeyExpr};
        if (\$__lookupKey !== null) {
            \$__existing = \$this->identityGet({$typeLiteral}, \$__lookupKey);
            if (\$__existing !== null) {
                return \$__existing;
            }
            \$__cachedRow = \$this->l2EntityCacheLoadRow({$typeLiteral}, \$__lookupKey);
            if (\$__cachedRow !== null) {
                \$__entity = \$this->objectConstructor->{$builder}(\$__cachedRow);
                \$this->identityPut({$typeLiteral}, \$__lookupKey, \$__entity);
                \$this->snapshotPut({$typeLiteral}, \$__lookupKey, \$this->{$snapshotMethod}(\$__entity));
                return \$__entity;
            }
        }
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$row = \$data[0] ?? null;
{$nullBlock}
        \$__key = {$keyExpr};
        if (\$__key !== null) {
            \$__existing = \$this->identityGet({$typeLiteral}, \$__key);
            if (\$__existing !== null) {
                return \$__existing;
            }
        }
        \$__entity = \$this->objectConstructor->{$builder}(\$row);
        \$this->identityPut({$typeLiteral}, \$__key, \$__entity);
        \$this->snapshotPut({$typeLiteral}, \$__key, \$this->{$snapshotMethod}(\$__entity));
        if (\$__key !== null) {
            \$this->l2EntityCacheStoreRow({$typeLiteral}, \$__key, \$row);
        }
        return \$__entity;
    }
PHP;
        }

        [$beforeWrite, $afterWrite] = $this->renderCollectionCacheSyncMutationParts($statement, $mapper);
        if ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getReturning() !== null) {
            $body = $this->renderInsertReturningBody(
                $statement,
                $methodName,
                $args,
                $mapper,
                $method,
                $beforeWrite,
                $afterWrite
            );
        } elseif ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getSelectKey() !== null) {
            $body = $this->renderInsertSelectKeyBody(
                $statement,
                $methodName,
                $args,
                $mapper,
                $method,
                $beforeWrite,
                $afterWrite
            );
        } else {
            $body = $this->renderDmlBody($statement, $methodName, $args, $beforeWrite, $afterWrite);
        }
        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
{$body}
    }
PHP;
    }

    private function renderSelectScalarMethod(
        StatementIr $statement,
        string $signature,
        string $args,
        string $returnDecl
    ): string {
        $methodName = $statement->getId();
        $returnType = $statement->getReturnType() ?? 'mixed';
        $returnAllowsNull = $statement->returnAllowsNull();
        $resultType = $statement->getSelectResultType() ?? 'mixed';
        $isStream = $statement->isStream();
        $castExpr = $this->context->renderScalarCastExpr('$value', $resultType);

        if ($returnType === 'void') {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$this->dataAccess->{$methodName}({$args});
        return;
    }
PHP;
        }

        $isCollection = $returnType === 'array' || $returnType === 'iterable';
        if ($resultType === 'array' && $returnType === 'mixed') {
            $isCollection = true;
        }
        if ($isCollection) {
            if ($isStream) {
                if ($resultType === 'array') {
                    return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        return \$this->dataAccess->{$methodName}({$args});
    }
PHP;
                }
                $nullValueBlock = $returnAllowsNull
                    ? "                if (\$value === null) {\n                    yield null;\n                    continue;\n                }"
                    : "                if (\$value === null) {\n                    throw new \\RuntimeException('Null value returned for {$methodName}');\n                }";
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        return (function () use (\$data): iterable {
            foreach (\$data as \$row) {
                \$value = is_array(\$row) ? reset(\$row) : \$row;
{$nullValueBlock}
                yield {$castExpr};
            }
        })();
    }
PHP;
            }
            if ($resultType === 'array') {
                return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        return \$this->dataAccess->{$methodName}({$args});
    }
PHP;
            }
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$items = [];
        foreach (\$data as \$row) {
            \$value = is_array(\$row) ? reset(\$row) : \$row;
            if (\$value === null) {
                \$items[] = null;
                continue;
            }
            \$items[] = {$castExpr};
        }
        return \$items;
    }
PHP;
        }

        $nullBlock = $returnAllowsNull
            ? "        if (\$row === null) {\n            return null;\n        }"
            : "        if (\$row === null) {\n            throw new \\RuntimeException('No rows returned for {$methodName}');\n        }";

        if ($resultType === 'array') {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$row = \$data[0] ?? null;
{$nullBlock}
        return \$row;
    }
PHP;
        }

        $nullValueBlock = $returnAllowsNull
            ? "        if (\$value === null) {\n            return null;\n        }"
            : "        if (\$value === null) {\n            throw new \\RuntimeException('Null value returned for {$methodName}');\n        }";

        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$data = \$this->dataAccess->{$methodName}({$args});
        \$row = \$data[0] ?? null;
{$nullBlock}
        \$value = is_array(\$row) ? reset(\$row) : \$row;
{$nullValueBlock}
        return {$castExpr};
    }
PHP;
    }

    private function renderEntityCacheLookupKeyExpr(
        StatementIr $statement,
        ?\ReflectionMethod $method,
        ResultMapIr $resultMap
    ): ?string {
        if (!$resultMap->hasCache()) {
            return null;
        }
        if (!$this->statementSupportsEntityCacheLookup($statement)) {
            return null;
        }

        $idColumns = $this->context->resultMapIdColumns($resultMap);
        if ($idColumns === []) {
            return null;
        }
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        $paramNames = $this->methodParamNames($statement, $method);
        if (count($paramNames) !== count($idColumns)) {
            return null;
        }

        $available = array_fill_keys($paramNames, true);
        $used = [];
        $checks = [];
        $parts = [];
        $mappedParams = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            $candidates = [];
            if ($property !== null) {
                $candidates[] = $property;
            }
            $candidates[] = $column;
            $match = null;
            foreach (array_values(array_unique($candidates)) as $candidate) {
                if (isset($available[$candidate])) {
                    $match = $candidate;
                    break;
                }
            }
            if ($match === null || isset($used[$match])) {
                return null;
            }
            $used[$match] = true;
            $mappedParams[$idx] = $match;
            $var = '$' . $match;
            $checks[] = "{$var} !== null && {$var} !== '' && {$var} !== 0";
            $parts[] = "(string){$var}";
        }
        if (count($used) !== count($available)) {
            return null;
        }

        foreach ($idColumns as $idx => $column) {
            $param = $mappedParams[$idx] ?? null;
            if ($param === null) {
                return null;
            }
            $columnPattern = preg_quote($column, '/');
            $paramPattern = preg_quote($param, '/');
            $pattern = '/\b' . $columnPattern . '\b\s*=\s*(?:#\{' . $paramPattern . '\}|:' . $paramPattern . '\b)/i';
            if (preg_match($pattern, $statement->getSql()) !== 1) {
                return null;
            }
        }

        $checkExpr = implode(' && ', $checks);
        $concatExpr = implode(" . '|' . ", $parts);
        return "({$checkExpr}) ? ({$concatExpr}) : null";
    }

    /**
     * @return string[]
     */
    private function methodParamNames(StatementIr $statement, ?\ReflectionMethod $method): array
    {
        if ($method !== null) {
            $names = [];
            foreach ($method->getParameters() as $param) {
                if ($param->isVariadic()) {
                    return [];
                }
                $names[] = $param->getName();
            }
            return $names;
        }
        return $this->context->orderedParams($statement);
    }

    private function statementSupportsEntityCacheLookup(StatementIr $statement): bool
    {
        if ($statement->isDynamic()) {
            return false;
        }
        if ($statement->getCriteriaId() !== null || $statement->getProjectionId() !== null || $statement->getPaginationId() !== null) {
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
     * @param string[] $beforeWrite
     * @param string[] $afterWrite
     */
    private function renderDmlBody(
        StatementIr $statement,
        string $methodName,
        string $args,
        array $beforeWrite = [],
        array $afterWrite = []
    ): string
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $allowsNull = $statement->returnAllowsNull();
        $kind = $statement->getKind();

        if ($type === 'void') {
            $lines = array_map(static fn(string $line): string => '        ' . $line, $beforeWrite);
            $lines[] = "        \$this->dataAccess->{$methodName}({$args});";
            $lines = array_merge($lines, $afterWrite);
            $lines[] = '        return;';
            return $this->joinLines($lines);
        }

        $lines = array_map(static fn(string $line): string => '        ' . $line, $beforeWrite);
        $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
        $lines = array_merge($lines, $afterWrite);

        if ($type === 'mixed' || $type === 'array' || $type === 'iterable') {
            $lines[] = '        return $result;';
            return $this->joinLines($lines);
        }

        if ($type === 'null') {
            $lines[] = '        return null;';
            return $this->joinLines($lines);
        }

        if (!$this->context->isBuiltinType($type)) {
            throw new \RuntimeException("Unsupported return type for {$kind}: {$type}");
        }

        if ($type === 'bool') {
            $lines[] = "        return ((int)(\$result['rowCount'] ?? 0)) > 0;";
            return $this->joinLines($lines);
        }

        if (!in_array($type, ['int', 'float', 'string'], true)) {
            throw new \RuntimeException("Unsupported return type for {$kind}: {$type}");
        }

        $isInsert = $kind === StatementIr::KIND_INSERT;
        if ($isInsert) {
            if ($allowsNull) {
                $lines[] = "        if (array_key_exists('lastInsertId', \$result) && \$result['lastInsertId'] !== null) {";
                $lines[] = "            return ({$type})\$result['lastInsertId'];";
                $lines[] = '        }';
                $lines[] = '        return null;';
                return $this->joinLines($lines);
            }
            $lines[] = "        return ({$type})(\$result['lastInsertId'] ?? 0);";
            return $this->joinLines($lines);
        }

        $rowCountExpr = "\$result['rowCount'] ?? 0";
        $lines[] = "        return ({$type})({$rowCountExpr});";
        return $this->joinLines($lines);
    }

    private function renderInsertReturningBody(
        StatementIr $statement,
        string $methodName,
        string $args,
        MapperIr $mapper,
        ?\ReflectionMethod $method,
        array $beforeWrite = [],
        array $afterWrite = []
    ): string {
        $type = $statement->getReturnType() ?? 'mixed';
        $allowsNull = $statement->returnAllowsNull();

        if ($statement->getReturning() === '*') {
            $resultMapId = $statement->getResultMapId();
            if ($resultMapId !== null) {
                $resultMap = $mapper->getResultMap($resultMapId);
                if ($resultMap === null) {
                    throw new \RuntimeException("Unknown resultMap id: {$resultMapId}");
                }
                $assignToParam = $statement->getAssignToParam();
                if ($assignToParam !== null) {
                    $hydrator = $this->context->hydrateMethodName($resultMap);
                    $lines = [];
                    foreach ($beforeWrite as $line) {
                        $lines[] = '        ' . $line;
                    }
                    $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
                    $lines = array_merge($lines, $afterWrite);
                    $lines[] = "        \$data = \$result['rows'] ?? \$result['data'] ?? null;";
                    $lines[] = "        \$rows = is_array(\$data) ? \$data : [];";
                    $lines[] = "        \$row = \$rows[0] ?? null;";
                    if ($allowsNull) {
                        $lines[] = "        if (\$row === null) {";
                        if ($type === 'void') {
                            $lines[] = "            return;";
                        } else {
                            $lines[] = "            return null;";
                        }
                        $lines[] = "        }";
                    } else {
                        $lines[] = "        if (\$row === null) {";
                        $lines[] = "            throw new \\RuntimeException('No rows returned for {$methodName}');";
                        $lines[] = "        }";
                    }
                    $lines[] = "        \$this->objectConstructor->{$hydrator}(\${$assignToParam}, \$row);";
                    if ($type === 'void') {
                        $lines[] = "        return;";
                    } else {
                        $lines[] = "        return \${$assignToParam};";
                    }
                    return $this->joinLines($lines);
                }

                $builder = $this->context->buildMethodName($resultMap);
                $isCollection = $type === 'array' || $type === 'iterable';

                $lines = [];
                foreach ($beforeWrite as $line) {
                    $lines[] = '        ' . $line;
                }
                $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
                $lines = array_merge($lines, $afterWrite);
                $lines[] = "        \$data = \$result['rows'] ?? \$result['data'] ?? null;";
                $lines[] = "        \$rows = is_array(\$data) ? \$data : [];";

                if ($isCollection) {
                    $lines[] = "        \$items = [];";
                    $lines[] = "        foreach (\$rows as \$row) {";
                    $lines[] = "            \$items[] = \$this->objectConstructor->{$builder}(\$row);";
                    $lines[] = "        }";
                    $lines[] = "        return \$items;";
                    return $this->joinLines($lines);
                }

                if ($allowsNull) {
                    $lines[] = "        \$row = \$rows[0] ?? null;";
                    $lines[] = "        if (\$row === null) {";
                    $lines[] = "            return null;";
                    $lines[] = "        }";
                    $lines[] = "        return \$this->objectConstructor->{$builder}(\$row);";
                    return $this->joinLines($lines);
                }

                $lines[] = "        \$row = \$rows[0] ?? null;";
                $lines[] = "        if (\$row === null) {";
                $lines[] = "            throw new \\RuntimeException('No rows returned for {$methodName}');";
                $lines[] = "        }";
                $lines[] = "        return \$this->objectConstructor->{$builder}(\$row);";
                return $this->joinLines($lines);
            }

            $lines = [];
            foreach ($beforeWrite as $line) {
                $lines[] = '        ' . $line;
            }
            $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
            $lines = array_merge($lines, $afterWrite);
            $lines[] = "        \$data = \$result['rows'] ?? \$result['data'] ?? null;";
            $lines[] = "        \$rows = is_array(\$data) ? \$data : [];";

            if ($type === 'iterable') {
                $lines[] = "        return \$rows;";
                return $this->joinLines($lines);
            }

            if ($allowsNull) {
                $lines[] = "        \$row = \$rows[0] ?? null;";
                $lines[] = "        if (\$row === null) {";
                $lines[] = "            return null;";
                $lines[] = "        }";
                $lines[] = "        return \$row;";
                return $this->joinLines($lines);
            }

            $lines[] = "        \$row = \$rows[0] ?? null;";
            $lines[] = "        if (\$row === null) {";
            $lines[] = "            throw new \\RuntimeException('No rows returned for {$methodName}');";
            $lines[] = "        }";
            $lines[] = "        return \$row;";
            return $this->joinLines($lines);
        }

        $selectKey = $statement->getSelectKey();
        $keyParam = $selectKey?->getKeyParam();
        $keyProperty = $selectKey?->getKeyProperty();
        $assignAccess = $keyParam !== null
            ? $this->resolveAssignAccessForParam($mapper, $method, $keyParam)
            : null;

        $lines = [];
        foreach ($beforeWrite as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
        $lines = array_merge($lines, $afterWrite);
        $lines[] = "        \$data = \$result['rows'] ?? \$result['data'] ?? null;";
        $lines[] = "        \$row = is_array(\$data) ? (\$data[0] ?? null) : \$data;";
        if ($allowsNull) {
            $lines[] = "        if (\$row === null) {";
            $lines[] = "            return null;";
            $lines[] = "        }";
        } else {
            $lines[] = "        if (\$row === null) {";
            $lines[] = "            throw new \\RuntimeException('No rows returned for {$methodName}');";
            $lines[] = "        }";
        }
        $lines[] = "        \$value = is_array(\$row) ? reset(\$row) : \$row;";
        if ($allowsNull) {
            $lines[] = "        if (\$value === null) {";
            $lines[] = "            return null;";
            $lines[] = "        }";
        }

        if ($type === 'mixed') {
            if ($keyParam !== null && $keyProperty !== null) {
                $lines[] = "        " . $this->renderAssignLine("\${$keyParam}", $keyProperty, '$value', $assignAccess);
            }
            $lines[] = "        return \$value;";
            return $this->joinLines($lines);
        }

        if ($type === 'null') {
            $lines[] = "        return null;";
            return $this->joinLines($lines);
        }

        if ($type === 'void') {
            $lines[] = "        return;";
            return $this->joinLines($lines);
        }

        if (!$this->context->isBuiltinType($type)) {
            throw new \RuntimeException("Unsupported returning return type: {$type}");
        }

        if (!in_array($type, ['int', 'string', 'float'], true)) {
            throw new \RuntimeException("Unsupported returning return type: {$type}");
        }

        $lines[] = "        \$cast = ({$type})\$value;";
        if ($keyParam !== null && $keyProperty !== null) {
            $lines[] = "        " . $this->renderAssignLine("\${$keyParam}", $keyProperty, '$cast', $assignAccess);
        }
        $lines[] = "        return \$cast;";
        return $this->joinLines($lines);
    }

    private function renderInsertSelectKeyBody(
        StatementIr $statement,
        string $methodName,
        string $args,
        MapperIr $mapper,
        ?\ReflectionMethod $method,
        array $beforeWrite = [],
        array $afterWrite = []
    ): string
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $allowsNull = $statement->returnAllowsNull();

        $selectKeyMethod = $this->context->selectKeyMethodName($methodName);
        $selectKey = $statement->getSelectKey();
        if ($selectKey === null) {
            throw new \RuntimeException("Missing selectKey for {$methodName}");
        }
        $keyParam = $selectKey->getKeyParam();
        $keyProperty = $selectKey->getKeyProperty();
        $assignAccess = $keyParam !== null
            ? $this->resolveAssignAccessForParam($mapper, $method, $keyParam)
            : null;
        $keyFromParam = $selectKey->getKeyFromParam();

        if ($keyFromParam !== null) {
            $lines = [];
            foreach ($beforeWrite as $line) {
                $lines[] = '        ' . $line;
            }
            $lines[] = "        \$this->dataAccess->{$methodName}({$args});";
            $lines = array_merge($lines, $afterWrite);
            $lines[] = "        \$value = \${$keyFromParam};";
            $lines[] = "        if (\$value === null) {";
            if ($allowsNull) {
                $lines[] = "            return null;";
            } else {
                $lines[] = "            throw new \\RuntimeException('Key value is null for {$keyFromParam}');";
            }
            $lines[] = "        }";

            if ($type === 'mixed') {
                if ($keyParam !== null && $keyProperty !== null) {
                    $lines[] = "        " . $this->renderAssignLine("\${$keyParam}", $keyProperty, '$value', $assignAccess);
                }
                $lines[] = "        return \$value;";
                return $this->joinLines($lines);
            }

            if ($type === 'null') {
                $lines[] = "        return null;";
                return $this->joinLines($lines);
            }

            if (!$this->context->isBuiltinType($type)) {
                throw new \RuntimeException("Unsupported selectKey return type: {$type}");
            }

            if (!in_array($type, ['int', 'string', 'float'], true)) {
                throw new \RuntimeException("Unsupported selectKey return type: {$type}");
            }

            $lines[] = "        \$cast = ({$type})\$value;";
            if ($keyParam !== null && $keyProperty !== null) {
                $lines[] = "        " . $this->renderAssignLine("\${$keyParam}", $keyProperty, '$cast', $assignAccess);
            }
            $lines[] = "        return \$cast;";
            return $this->joinLines($lines);
        }

        if ($selectKey->getSql() === '') {
            $lines = [];
            foreach ($beforeWrite as $line) {
                $lines[] = '        ' . $line;
            }
            $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
            $lines = array_merge($lines, $afterWrite);

            if ($allowsNull) {
                $lines[] = "        \$value = null;";
                $lines[] = "        if (array_key_exists('lastInsertId', \$result) && \$result['lastInsertId'] !== null) {";
                $lines[] = "            \$value = \$result['lastInsertId'];";
                $lines[] = "        }";
                $lines[] = "        if (\$value === null) {";
                $lines[] = "            return null;";
                $lines[] = "        }";
            } else {
                $lines[] = "        \$value = \$result['lastInsertId'] ?? 0;";
            }

            if ($type === 'mixed') {
                if ($keyParam !== null && $keyProperty !== null) {
                    $lines[] = "        " . $this->renderAssignLine("\${$keyParam}", $keyProperty, '$value', $assignAccess);
                }
                $lines[] = "        return \$value;";
                return $this->joinLines($lines);
            }

            if ($type === 'null') {
                $lines[] = "        return null;";
                return $this->joinLines($lines);
            }

            if (!$this->context->isBuiltinType($type)) {
                throw new \RuntimeException("Unsupported selectKey return type: {$type}");
            }

            if (!in_array($type, ['int', 'string', 'float'], true)) {
                throw new \RuntimeException("Unsupported selectKey return type: {$type}");
            }

            $lines[] = "        \$cast = ({$type})\$value;";
            if ($keyParam !== null && $keyProperty !== null) {
                $lines[] = "        " . $this->renderAssignLine("\${$keyParam}", $keyProperty, '$cast', $assignAccess);
            }
            $lines[] = "        return \$cast;";
            return $this->joinLines($lines);
        }

        $lines = [];
        foreach ($beforeWrite as $line) {
            $lines[] = '        ' . $line;
        }
        $lines[] = "        \$this->dataAccess->{$methodName}({$args});";
        $lines = array_merge($lines, $afterWrite);
        $lines[] = "        \$data = \$this->dataAccess->{$selectKeyMethod}({$args});";
        $lines[] = "        \$row = \$data[0] ?? null;";
        if ($allowsNull) {
            $lines[] = "        if (\$row === null) {";
            $lines[] = "            return null;";
            $lines[] = "        }";
        } else {
            $lines[] = "        if (\$row === null) {";
            $lines[] = "            throw new \\RuntimeException('No rows returned for {$selectKeyMethod}');";
            $lines[] = "        }";
        }
        $lines[] = "        \$value = is_array(\$row) ? reset(\$row) : \$row;";
        if ($allowsNull) {
            $lines[] = "        if (\$value === null) {";
            $lines[] = "            return null;";
            $lines[] = "        }";
        }

        if ($type === 'mixed') {
            if ($keyParam !== null && $keyProperty !== null) {
                $lines[] = "        " . $this->renderAssignLine("\${$keyParam}", $keyProperty, '$value', $assignAccess);
            }
            $lines[] = "        return \$value;";
            return $this->joinLines($lines);
        }

        if ($type === 'null') {
            $lines[] = "        return null;";
            return $this->joinLines($lines);
        }

        if (!$this->context->isBuiltinType($type)) {
            throw new \RuntimeException("Unsupported selectKey return type: {$type}");
        }

        if (!in_array($type, ['int', 'string', 'float'], true)) {
            throw new \RuntimeException("Unsupported selectKey return type: {$type}");
        }

        $lines[] = "        \$cast = ({$type})\$value;";
        if ($keyParam !== null && $keyProperty !== null) {
            $lines[] = "        " . $this->renderAssignLine("\${$keyParam}", $keyProperty, '$cast', $assignAccess);
        }
        $lines[] = "        return \$cast;";
        return $this->joinLines($lines);
    }

    /**
     * @return array{0:string[],1:string[]}
     */
    private function renderCollectionCacheSyncMutationParts(StatementIr $statement, MapperIr $mapper): array
    {
        [$ownerSetup, $ownerAction, $ownerCaptureVars] = $this->renderOwnerCrudCollectionCacheActions(
            $statement,
            $mapper
        );
        [$relationSetup, $relationAction, $relationCaptureVars] = $this->renderRelationMutationCollectionCacheActions(
            $statement,
            $mapper
        );
        [$targetSetup, $targetAction, $targetCaptureVars] = $this->renderTargetCrudCollectionCacheActions(
            $statement,
            $mapper
        );

        $setup = array_merge($ownerSetup, $relationSetup, $targetSetup);
        $action = array_merge($ownerAction, $relationAction, $targetAction);
        $captureVars = array_merge($ownerCaptureVars, $relationCaptureVars, $targetCaptureVars);

        if ($action === []) {
            return [[], []];
        }

        $captureVars = array_values(array_unique($captureVars));

        return [
            $setup,
            $this->l2CacheSyncRenderer->renderSyncAction([], $action, $captureVars, $statement->getClient()),
        ];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderOwnerCrudCollectionCacheActions(StatementIr $statement, MapperIr $mapper): array
    {
        $plans = $this->collectionCachePlanner->buildOwnerCrudRelationConfigsByStatementId($mapper)[$statement->getId()] ?? [];
        if ($plans === []) {
            return [[], [], []];
        }

        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 1500;

        foreach ($plans as $plan) {
            $counter++;
            $relationId = $plan['relationId'];
            $relationIdLiteral = var_export($relationId, true);
            $ownerMapId = $plan['ownerMapId'];
            $ownerMap = $mapper->getResultMap($ownerMapId);
            if ($ownerMap === null) {
                throw new \RuntimeException("Unknown owner resultMap id: {$ownerMapId}");
            }

            $paramOrder = is_array($plan['paramOrder'] ?? null) ? $plan['paramOrder'] : [];
            $paramColumns = is_array($plan['paramColumns'] ?? null) ? $plan['paramColumns'] : [];
            $ownerProperties = $plan['ownerProperties'] ?? null;
            $ownerLookup = is_array($plan['ownerLookup'] ?? null) ? $plan['ownerLookup'] : null;
            if ($paramOrder === [] || !is_array($ownerProperties) || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'owner CRUD relation config');
            }
            $currentKeyStableExpr = $this->renderOwnerCrudCurrentKeyStableExpr(
                $mapper,
                $statement,
                $ownerMap,
                $paramOrder,
                $paramColumns,
                $ownerProperties
            );

            $currentResolved = $this->resolveCollectionCacheResultMapArgVars(
                $mapper,
                $statement,
                $ownerMap,
                $paramOrder,
                $ownerProperties,
                '$__colCacheOwnerArg',
                $counter
            );
            $snapshotResolved = $this->resolveResultMapSnapshotVar($mapper, $statement, $ownerMap, $counter);
            $oldResolved = null;
            $whereOldResolved = null;
            $lookupOldResolved = null;
            if ($snapshotResolved !== null) {
                [$snapshotSetup, $snapshotVar, $snapshotCaptureVars] = $snapshotResolved;
                $setup = array_merge($setup, $snapshotSetup);
                $captureVars = array_merge($captureVars, $snapshotCaptureVars);
                $oldResolved = $this->resolveCollectionCacheSnapshotArgVars(
                    $paramOrder,
                    $ownerProperties,
                    $paramColumns,
                    $snapshotVar,
                    '$__colCacheOwnerOldArg',
                    $counter
                );
            }
            if (in_array($kind = $statement->getKind(), [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                $whereOldResolved = $this->resolveResultMapWhereOldArgVars(
                    $mapper,
                    $statement,
                    $ownerMap,
                    $paramOrder,
                    $paramColumns,
                    $ownerProperties,
                    '$__colCacheOwnerWhereArg',
                    $counter
                );
                $lookupOldResolved = $this->resolveResultMapLookupOldArgVars(
                    $mapper,
                    $statement,
                    $ownerMap,
                    $ownerLookup,
                    $paramOrder,
                    $paramColumns,
                    $ownerProperties,
                    '$__colCacheOwnerLookupOldArg',
                    $counter
                );
            }

            if ($kind === StatementIr::KIND_INSERT) {
                if ($currentResolved === null) {
                    $this->failCollectionCacheMutation($relationId, 'owner insert key recovery');
                }
                [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                $setup = array_merge($setup, $currentSetup);
                $captureVars = array_merge($captureVars, $currentCaptureVars);
                $action = array_merge(
                    $action,
                    $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral,
                        $paramOrder,
                        $currentArgVars,
                        $counter
                    )
                );
                continue;
            }

            if ($kind === StatementIr::KIND_UPDATE) {
                if ($currentResolved !== null && $snapshotResolved !== null && $oldResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $currentSetup, $oldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $oldCaptureVars);
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    if ($whereOldResolved !== null) {
                        [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                        $setup = array_merge($setup, $whereOldSetup);
                        $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $whereOldArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    } elseif ($lookupOldResolved !== null) {
                        [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                        $setup = array_merge($setup, $lookupOldSetup);
                        $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $lookupOldArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    } else {
                        $setup = array_merge(
                            $setup,
                            $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral, $snapshotVar)
                        );
                        foreach ($this->renderOwnerCrudSnapshotMissFallbackAction(
                            $currentKeyStableExpr,
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral,
                        $paramOrder,
                        $currentArgVars,
                        $oldArgVars,
                        $counter,
                        4
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                    continue;
                }

                if ($currentResolved !== null && $whereOldResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $currentSetup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $whereOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $whereOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($currentResolved !== null && $lookupOldResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $currentSetup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $lookupOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $lookupOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($currentResolved === null || $currentKeyStableExpr === null) {
                    $this->failCollectionCacheMutation($relationId, 'owner update without deterministic current key');
                }
                [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                $setup = array_merge($setup, $currentSetup);
                $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral));
                $captureVars = array_merge($captureVars, $currentCaptureVars);
                $action = array_merge($action, $this->renderOwnerCrudCurrentKeyAction(
                    $currentKeyStableExpr,
                    $relationIdLiteral,
                    $paramOrder,
                    $currentArgVars,
                    $counter
                ));
                continue;
            }

            if ($kind === StatementIr::KIND_DELETE) {
                if ($currentResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    $setup = array_merge($setup, $currentSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars);
                }
                if ($oldResolved !== null) {
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $oldSetup);
                    $captureVars = array_merge($captureVars, $oldCaptureVars);
                }

                if ($currentResolved !== null && $snapshotResolved !== null && $oldResolved !== null) {
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    if ($whereOldResolved !== null) {
                        [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                        $setup = array_merge($setup, $whereOldSetup);
                        $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $whereOldArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    } elseif ($lookupOldResolved !== null) {
                        [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                        $setup = array_merge($setup, $lookupOldSetup);
                        $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $lookupOldArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    } else {
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral,
                        $paramOrder,
                        $currentArgVars,
                        $oldArgVars,
                        $counter,
                        4
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                    continue;
                }

                if ($currentResolved !== null && $whereOldResolved !== null) {
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $whereOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($currentResolved !== null && $lookupOldResolved !== null) {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $lookupOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($currentResolved !== null) {
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($whereOldResolved !== null) {
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $whereOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($lookupOldResolved !== null) {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $lookupOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($snapshotResolved !== null && $oldResolved !== null) {
                    $this->failCollectionCacheMutation($relationId, 'owner delete snapshot miss without deterministic current key');
                }
            }

            $this->failCollectionCacheMutation($relationId, 'owner CRUD fallback');
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderRelationMutationCollectionCacheActions(StatementIr $statement, MapperIr $mapper): array
    {
        $plans = $this->collectionCachePlanner->buildMutationRelationConfigsByStatementId($mapper)[$statement->getId()] ?? [];
        if ($plans === []) {
            return [[], [], []];
        }

        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 0;
        $normalizedBatchParams = [];

        foreach ($plans as $plan) {
            $counter++;
            $relationId = $plan['relationId'];
            $relationIdLiteral = var_export($relationId, true);
            $ownerMapId = $plan['ownerMapId'];
            $ownerMap = $mapper->getResultMap($ownerMapId);
            if ($ownerMap === null) {
                throw new \RuntimeException("Unknown owner resultMap id: {$ownerMapId}");
            }

            $paramOrder = is_array($plan['paramOrder'] ?? null) ? $plan['paramOrder'] : [];
            $paramColumns = is_array($plan['paramColumns'] ?? null) ? $plan['paramColumns'] : [];
            $ownerProperties = $plan['ownerProperties'] ?? null;
            $targetProperties = $plan['targetProperties'] ?? null;
            $mutationType = is_string($plan['mutationType'] ?? null) ? $plan['mutationType'] : '';
            $batchParam = is_string($plan['batchParam'] ?? null) ? $plan['batchParam'] : '';
            if ($paramOrder === [] || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'relation mutation param mapping');
            }

            if ($batchParam !== '') {
                if (!isset($normalizedBatchParams[$batchParam])) {
                    $setup = array_merge($setup, $this->renderIterableParamSnapshotSetup($batchParam, $counter));
                    $normalizedBatchParams[$batchParam] = true;
                }

                [$batchSetup, $batchAction, $batchCaptureVars] = $this->renderBatchRelationMutationCollectionCacheAction(
                        $mapper,
                        $statement,
                        $plan,
                        $relationIdLiteral,
                        $counter
                    );
                $setup = array_merge($setup, $batchSetup);
                $action = array_merge($action, $batchAction);
                $captureVars = array_merge($captureVars, $batchCaptureVars);
                continue;
            }

            $resolved = is_array($ownerProperties)
                ? $this->resolveCollectionCacheResultMapArgVars(
                    $mapper,
                    $statement,
                    $ownerMap,
                    $paramOrder,
                    $ownerProperties,
                    '$__colCacheArg',
                    $counter
                )
                : null;

            if ($resolved === null) {
                $targetMapId = is_string($plan['targetMapId'] ?? null) ? $plan['targetMapId'] : '';
                $targetMap = $targetMapId !== '' ? $mapper->getResultMap($targetMapId) : null;
                if ($targetMapId !== '' && $targetMap === null) {
                    throw new \RuntimeException("Unknown target resultMap id: {$targetMapId}");
                }

                if ($targetMap !== null && is_array($targetProperties)) {
                    $resolved = $this->resolveCollectionCacheResultMapArgVars(
                        $mapper,
                        $statement,
                        $targetMap,
                        $paramOrder,
                        $targetProperties,
                        '$__colCacheTargetArg',
                        $counter
                    );
                }

                if (
                    $resolved === null
                    && $targetMap !== null
                    && $mutationType !== 'link'
                ) {
                    $resolved = $this->resolveResultMapLookupOldArgVars(
                        $mapper,
                        $statement,
                        $targetMap,
                        is_array($plan['targetLookup'] ?? null) ? $plan['targetLookup'] : null,
                        $paramOrder,
                        $paramColumns,
                        is_array($targetProperties) ? $targetProperties : null,
                        '$__colCacheTargetLookupOldArg',
                        $counter
                    );
                }
            }

            if ($resolved === null) {
                $this->failCollectionCacheMutation($relationId, "relation mutation '{$mutationType}' key recovery");
            }

            [$relationSetup, $argVars, $relationCaptureVars] = $resolved;
            $setup = array_merge($setup, $relationSetup);
            $captureVars = array_merge($captureVars, $relationCaptureVars);
            $action = array_merge(
                $action,
                $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                    $relationIdLiteral,
                    $paramOrder,
                    $argVars,
                    $counter
                )
            );
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderTargetCrudCollectionCacheActions(StatementIr $statement, MapperIr $mapper): array
    {
        $plans = $this->collectionCachePlanner->buildTargetCrudRelationConfigsByStatementId($mapper)[$statement->getId()] ?? [];
        if ($plans === []) {
            return [[], [], []];
        }

        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 2000;

        foreach ($plans as $plan) {
            $counter++;
            $relationId = $plan['relationId'];
            $relationIdLiteral = var_export($relationId, true);
            $targetMapId = $plan['targetMapId'];
            $targetMap = $mapper->getResultMap($targetMapId);
            if ($targetMap === null) {
                throw new \RuntimeException("Unknown target resultMap id: {$targetMapId}");
            }

            $paramOrder = is_array($plan['paramOrder'] ?? null) ? $plan['paramOrder'] : [];
            $paramColumns = is_array($plan['paramColumns'] ?? null) ? $plan['paramColumns'] : [];
            $targetProperties = $plan['targetProperties'] ?? null;
            if ($paramOrder === [] || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'target CRUD relation config');
            }
            $currentKeyStableExpr = $this->renderTargetCrudCurrentKeyStableExpr(
                $mapper,
                $statement,
                $targetMap,
                $paramOrder,
                $paramColumns,
                $targetProperties
            );

            $currentResolved = $this->resolveTargetCrudCollectionCacheArgVars(
                $mapper,
                $statement,
                $targetMap,
                $paramOrder,
                $targetProperties,
                $paramColumns,
                '$__colCacheTargetArg',
                $counter
            );
            $whereOldResolved = null;
            $lookupOldResolved = null;
            if (in_array($kind = $statement->getKind(), [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                $whereOldResolved = $this->resolveResultMapWhereOldArgVars(
                    $mapper,
                    $statement,
                    $targetMap,
                    $paramOrder,
                    $paramColumns,
                    $targetProperties,
                    '$__colCacheTargetWhereArg',
                    $counter
                );
                $lookupOldResolved = $this->resolveResultMapLookupOldArgVars(
                    $mapper,
                    $statement,
                    $targetMap,
                    is_array($plan['targetLookup'] ?? null) ? $plan['targetLookup'] : null,
                    $paramOrder,
                    $paramColumns,
                    is_array($targetProperties) ? $targetProperties : null,
                    '$__colCacheTargetLookupOldArg',
                    $counter
                );
            }
            $snapshotResolved = $this->resolveResultMapSnapshotVar($mapper, $statement, $targetMap, $counter);
            $oldResolved = null;
            if ($snapshotResolved !== null && is_array($targetProperties)) {
                [$snapshotSetup, $snapshotVar, $snapshotCaptureVars] = $snapshotResolved;
                $setup = array_merge($setup, $snapshotSetup);
                $captureVars = array_merge($captureVars, $snapshotCaptureVars);
                $oldResolved = $this->resolveCollectionCacheSnapshotArgVars(
                    $paramOrder,
                    $targetProperties,
                    $paramColumns,
                    $snapshotVar,
                    '$__colCacheTargetOldArg',
                    $counter
                );
            }

            if ($kind === StatementIr::KIND_INSERT) {
                if ($currentResolved === null) {
                    $this->failCollectionCacheMutation($relationId, 'target insert key recovery');
                }
                [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                $setup = array_merge($setup, $currentSetup);
                $captureVars = array_merge($captureVars, $currentCaptureVars);
                $action = array_merge(
                    $action,
                    $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral,
                        $paramOrder,
                        $currentArgVars,
                        $counter
                    )
                );
                continue;
            }

            if ($kind === StatementIr::KIND_UPDATE) {
                if ($currentResolved !== null && $snapshotResolved !== null && $oldResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $currentSetup, $oldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $oldCaptureVars);
                    if ($whereOldResolved !== null) {
                        [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                        $setup = array_merge($setup, $whereOldSetup);
                        $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    } elseif ($lookupOldResolved !== null) {
                        [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                        $setup = array_merge($setup, $lookupOldSetup);
                        $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    }
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    if ($whereOldResolved !== null) {
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $whereOldArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    } elseif ($lookupOldResolved !== null) {
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $lookupOldArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    } else {
                        $setup = array_merge(
                            $setup,
                            $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral, $snapshotVar)
                        );
                        foreach ($this->renderTargetCrudSnapshotMissFallbackAction(
                            $currentKeyStableExpr,
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral,
                        $paramOrder,
                        $currentArgVars,
                        $oldArgVars,
                        $counter,
                        4
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                    continue;
                }

                if ($currentResolved !== null && $whereOldResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $currentSetup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $whereOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $whereOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($currentResolved !== null && $lookupOldResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $currentSetup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars, $lookupOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $lookupOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($currentResolved === null || $currentKeyStableExpr === null) {
                    $this->failCollectionCacheMutation($relationId, 'target update without deterministic current key');
                }
                [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                $setup = array_merge($setup, $currentSetup);
                $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral));
                $captureVars = array_merge($captureVars, $currentCaptureVars);
                $action = array_merge($action, $this->renderTargetCrudCurrentKeyAction(
                    $currentKeyStableExpr,
                    $relationIdLiteral,
                    $paramOrder,
                    $currentArgVars,
                    $counter
                ));
                continue;
            }

            if ($kind === StatementIr::KIND_DELETE) {
                if ($currentResolved !== null) {
                    [$currentSetup, $currentArgVars, $currentCaptureVars] = $currentResolved;
                    $setup = array_merge($setup, $currentSetup);
                    $captureVars = array_merge($captureVars, $currentCaptureVars);
                }
                if ($oldResolved !== null) {
                    [$oldSetup, $oldArgVars, $oldCaptureVars] = $oldResolved;
                    $setup = array_merge($setup, $oldSetup);
                    $captureVars = array_merge($captureVars, $oldCaptureVars);
                }

                if ($currentResolved !== null && $snapshotResolved !== null && $oldResolved !== null) {
                    $action[] = "if (!is_array({$snapshotVar})) {";
                    if ($whereOldResolved !== null) {
                        [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                        $setup = array_merge($setup, $whereOldSetup);
                        $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $whereOldArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    } elseif ($lookupOldResolved !== null) {
                        [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                        $setup = array_merge($setup, $lookupOldSetup);
                        $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $lookupOldArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    } else {
                        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $counter,
                            4
                        ) as $line) {
                            $action[] = $line;
                        }
                    }
                    $action[] = '} else {';
                    foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                        $relationIdLiteral,
                        $paramOrder,
                        $currentArgVars,
                        $oldArgVars,
                        $counter,
                        4
                    ) as $line) {
                        $action[] = $line;
                    }
                    $action[] = '}';
                    continue;
                }

                if ($currentResolved !== null && $whereOldResolved !== null) {
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $whereOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($currentResolved !== null && $lookupOldResolved !== null) {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $lookupOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($currentResolved !== null) {
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $currentArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($lookupOldResolved !== null) {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $lookupOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($whereOldResolved !== null) {
                    [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                    $setup = array_merge($setup, $whereOldSetup);
                    $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $whereOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }

                if ($snapshotResolved !== null && $oldResolved !== null) {
                    $this->failCollectionCacheMutation($relationId, 'target delete snapshot miss without deterministic fallback key');
                }
            }

            $this->failCollectionCacheMutation($relationId, 'target CRUD fallback');
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @param array{
     *   relationId:string,
     *   ownerMapId:string,
     *   targetMapId:string,
     *   mutationType:string,
     *   batchParam:?string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>,
     *   ownerProperties:?array<string, string>,
     *   targetProperties:?array<string, string>,
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * } $plan
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderBatchRelationMutationCollectionCacheAction(
        MapperIr $mapper,
        StatementIr $statement,
        array $plan,
        string $relationIdLiteral,
        int $counter
    ): array {
        $relationId = stripslashes(trim($relationIdLiteral, "'"));
        $batchParam = is_string($plan['batchParam'] ?? null) ? $plan['batchParam'] : '';
        $targetMapId = is_string($plan['targetMapId'] ?? null) ? $plan['targetMapId'] : '';
        $targetMap = $targetMapId !== '' ? $mapper->getResultMap($targetMapId) : null;
        if ($batchParam === '' || $targetMap === null) {
            throw new \RuntimeException(
                "Cached collection relation '{$relationId}' requires deterministic batch invalidation metadata."
            );
        }

        $paramOrder = is_array($plan['paramOrder'] ?? null) ? $plan['paramOrder'] : [];
        $paramColumns = is_array($plan['paramColumns'] ?? null) ? $plan['paramColumns'] : [];
        $targetProperties = $plan['targetProperties'] ?? null;
        $mutationType = is_string($plan['mutationType'] ?? null) ? $plan['mutationType'] : '';
        $batchParamVar = '$' . $batchParam;
        $itemVar = '$__colCacheBatchItem' . $counter;
        $fallbackVar = '$__colCacheBatchFallback' . $counter;
        $itemHasNullVar = '$__colCacheBatchHasNull' . $counter;
        $keysVar = '$__colCacheBatchKeys' . $counter;
        $oldKeysVar = '$__colCacheBatchOldKeys' . $counter;
        $resolvedKeyVar = '$__colCacheBatchResolvedKey' . $counter;
        $resolvedOldKeyVar = '$__colCacheBatchResolvedOldKey' . $counter;
        $stableCurrentKey = $mutationType === 'update_batch'
            ? $this->renderBatchRelationMutationStableCurrentKeyExpr(
                $mapper,
                $statement,
                $targetMap,
                $paramColumns,
                is_array($targetProperties) ? $targetProperties : null
            )
            : null;

        $currentResolved = is_array($targetProperties)
            ? $this->resolveCollectionCacheResultMapArgVarsFromObjectVar(
                $mapper,
                $targetMap,
                $paramOrder,
                $targetProperties,
                $itemVar,
                '$__colCacheBatchTargetArg',
                $counter
            )
            : null;

        $lookupResolved = null;
        if ($mutationType !== 'link' && $mutationType !== 'insert_batch') {
            $lookupResolved = $this->resolveResultMapLookupOldArgVarsFromObjectVar(
                $mapper,
                $statement,
                $targetMap,
                is_array($plan['targetLookup'] ?? null) ? $plan['targetLookup'] : null,
                $paramOrder,
                $paramColumns,
                is_array($targetProperties) ? $targetProperties : null,
                $itemVar,
                '$__colCacheBatchTargetLookupArg',
                $counter
            );
        }

        $resolved = $currentResolved ?? $lookupResolved;
        if ($resolved === null) {
            throw new \RuntimeException(
                "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' is missing deterministic key recovery."
            );
        }

        $setup = [];
        $setup[] = "{$fallbackVar} = false;";
        $setup[] = "{$keysVar} = [];";
        if ($mutationType === 'update_batch') {
            $setup[] = "{$oldKeysVar} = [];";
        }
        $setup[] = "foreach ({$batchParamVar} as {$itemVar}) {";
        if ($mutationType === 'update_batch') {
            if ($currentResolved !== null && $lookupResolved !== null) {
                [$currentItemSetup, $currentArgVars] = $currentResolved;
                [$lookupItemSetup, $lookupArgVars] = $lookupResolved;
                foreach ($currentItemSetup as $line) {
                    $setup[] = '    ' . $line;
                }
                foreach ($lookupItemSetup as $line) {
                    $setup[] = '    ' . $line;
                }
                $setup[] = "    {$itemHasNullVar} = false;";
                foreach ($paramOrder as $paramName) {
                    $currentArgVar = $currentArgVars[$paramName] ?? null;
                    $lookupArgVar = $lookupArgVars[$paramName] ?? null;
                    if (!is_string($currentArgVar) || $currentArgVar === '' || !is_string($lookupArgVar) || $lookupArgVar === '') {
                        throw new \RuntimeException(
                            "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' requires deterministic old/new key args."
                        );
                    }
                    $setup[] = "    if ({$currentArgVar} === null || {$lookupArgVar} === null) {";
                    $setup[] = "        {$itemHasNullVar} = true;";
                    $setup[] = '    }';
                }
                $setup[] = "    if ({$itemHasNullVar}) {";
                $setup[] = "        {$fallbackVar} = true;";
                $setup[] = '        break;';
                $setup[] = '    }';
                foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                    $relationIdLiteral,
                    $keysVar,
                    $resolvedKeyVar,
                    $paramOrder,
                    $currentArgVars,
                    $counter,
                    4
                ) as $line) {
                    $setup[] = $line;
                }
                foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                    $relationIdLiteral,
                    $oldKeysVar,
                    $resolvedOldKeyVar,
                    $paramOrder,
                    $lookupArgVars,
                    $counter + 10000,
                    4
                ) as $line) {
                    $setup[] = $line;
                }
            } elseif ($stableCurrentKey === 'true' && $currentResolved !== null) {
                [$itemSetup, $argVars] = $currentResolved;
                foreach ($itemSetup as $line) {
                    $setup[] = '    ' . $line;
                }
                $setup[] = "    {$itemHasNullVar} = false;";
                foreach ($paramOrder as $paramName) {
                    $argVar = $argVars[$paramName] ?? null;
                    if (!is_string($argVar) || $argVar === '') {
                        throw new \RuntimeException(
                            "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' requires deterministic current-key args."
                        );
                    }
                    $setup[] = "    if ({$argVar} === null) {";
                    $setup[] = "        {$itemHasNullVar} = true;";
                    $setup[] = '    }';
                }
                $setup[] = "    if ({$itemHasNullVar}) {";
                $setup[] = "        {$fallbackVar} = true;";
                $setup[] = '        break;';
                $setup[] = '    }';
                foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                    $relationIdLiteral,
                    $keysVar,
                    $resolvedKeyVar,
                    $paramOrder,
                    $argVars,
                    $counter,
                    4
                ) as $line) {
                    $setup[] = $line;
                }
            } elseif ($stableCurrentKey === 'true' && $lookupResolved !== null) {
                [$itemSetup, $argVars] = $lookupResolved;
                foreach ($itemSetup as $line) {
                    $setup[] = '    ' . $line;
                }
                $setup[] = "    {$itemHasNullVar} = false;";
                foreach ($paramOrder as $paramName) {
                    $argVar = $argVars[$paramName] ?? null;
                    if (!is_string($argVar) || $argVar === '') {
                        throw new \RuntimeException(
                            "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' requires deterministic lookup-key args."
                        );
                    }
                    $setup[] = "    if ({$argVar} === null) {";
                    $setup[] = "        {$itemHasNullVar} = true;";
                    $setup[] = '    }';
                }
                $setup[] = "    if ({$itemHasNullVar}) {";
                $setup[] = "        {$fallbackVar} = true;";
                $setup[] = '        break;';
                $setup[] = '    }';
                foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                    $relationIdLiteral,
                    $keysVar,
                    $resolvedKeyVar,
                    $paramOrder,
                    $argVars,
                    $counter,
                    4
                ) as $line) {
                    $setup[] = $line;
                }
            } else {
                throw new \RuntimeException(
                    "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' cannot prove deterministic invalidation."
                );
            }
        } else {
            [$itemSetup, $argVars] = $resolved;
            foreach ($itemSetup as $line) {
                $setup[] = '    ' . $line;
            }
            $setup[] = "    {$itemHasNullVar} = false;";
            foreach ($paramOrder as $paramName) {
                $argVar = $argVars[$paramName] ?? null;
                if (!is_string($argVar) || $argVar === '') {
                    throw new \RuntimeException(
                        "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' requires deterministic current-key args."
                    );
                }
                $setup[] = "    if ({$argVar} === null) {";
                $setup[] = "        {$itemHasNullVar} = true;";
                $setup[] = '    }';
            }
            $setup[] = "    if ({$itemHasNullVar}) {";
            $setup[] = "        {$fallbackVar} = true;";
            $setup[] = '        break;';
            $setup[] = '    }';
            foreach ($this->renderBatchCollectionCacheKeySetCaptureSetup(
                $relationIdLiteral,
                $keysVar,
                $resolvedKeyVar,
                $paramOrder,
                $argVars,
                $counter,
                4
            ) as $line) {
                $setup[] = $line;
            }
        }
        $setup[] = '}';

        $action = [];
        $action[] = "if ({$fallbackVar}) {";
        $action[] = "    throw new \\RuntimeException('Cached collection relation {$relationId} batch mutation {$mutationType} requires non-null deterministic key values.');";
        $action[] = '} else {';
        $action[] = "    foreach (array_keys({$keysVar}) as {$resolvedKeyVar}) {";
        $action[] = "        \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$resolvedKeyVar});";
        $action[] = '    }';
        if ($mutationType === 'update_batch') {
            $action[] = "    foreach (array_keys({$oldKeysVar}) as {$resolvedOldKeyVar}) {";
            $action[] = "        if (!isset({$keysVar}[{$resolvedOldKeyVar}])) {";
            $action[] = "            \$this->l2CollectionCacheEvict({$relationIdLiteral}, {$resolvedOldKeyVar});";
            $action[] = '        }';
            $action[] = '    }';
        }
        $action[] = '}';

        $captureVars = [$fallbackVar, $keysVar];
        if ($mutationType === 'update_batch') {
            $captureVars[] = $oldKeysVar;
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @return string[]
     */
    private function renderIterableParamSnapshotSetup(string $paramName, int $counter): array
    {
        $paramVar = '$' . $paramName;
        $snapshotVar = '$__colCacheBatchItems' . $counter;
        $sourceVar = '$__colCacheBatchSource' . $counter;

        return [
            "{$snapshotVar} = [];",
            "if (is_iterable({$paramVar})) {",
            "    foreach ({$paramVar} as {$sourceVar}) {",
            "        {$snapshotVar}[] = {$sourceVar};",
            '    }',
            '}',
            "{$paramVar} = {$snapshotVar};",
        ];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderBatchCollectionCacheKeySetCaptureSetup(
        string $relationIdLiteral,
        string $keysVar,
        string $keyVar,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        $pad = str_repeat(' ', $indent);
        $paramsVar = '$__colCacheParams' . $counter;
        $lines = [];
        $lines[] = "{$pad}{$paramsVar} = [];";
        foreach ($paramOrder as $paramName) {
            $argVar = $argVars[$paramName];
            $paramNameLiteral = var_export($paramName, true);
            $lines[] = "{$pad}{$paramsVar}[{$paramNameLiteral}] = {$argVar};";
        }
        $lines[] = "{$pad}{$keyVar} = \$this->l2CollectionCacheKey({$relationIdLiteral}, {$paramsVar});";
        $lines[] = "{$pad}if ({$keyVar} !== null) {";
        $lines[] = "{$pad}    {$keysVar}[{$keyVar}] = true;";
        $lines[] = "{$pad}}";

        return $lines;
    }

    /**
     * @param string[] $paramColumns
     */
    private function renderBatchRelationMutationStableCurrentKeyExpr(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramColumns,
        ?array $targetProperties
    ): ?string {
        if (!$statement->isDynamic()) {
            return $this->statementMutatesCollectionKey(
                $mapper,
                $statement,
                $resultMap,
                $paramColumns,
                $targetProperties
            ) ? null : 'true';
        }

        return null;
    }

    /**
     * @param array{
     *   statementId:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>
     * }|null $targetLookup
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveResultMapLookupOldArgVars(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        ?array $targetLookup,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
        string $varPrefix,
        int $counter
    ): ?array {
        if ($targetLookup === null) {
            return null;
        }

        $lookupStatementId = is_string($targetLookup['statementId'] ?? null) ? $targetLookup['statementId'] : '';
        $lookupParamOrder = is_array($targetLookup['paramOrder'] ?? null) ? $targetLookup['paramOrder'] : [];
        $lookupParamColumns = is_array($targetLookup['paramColumns'] ?? null) ? $targetLookup['paramColumns'] : [];
        if ($lookupStatementId === '' || $lookupParamOrder === [] || $lookupParamColumns === []) {
            return null;
        }

        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        $columnToProperty = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }
            $columnToProperty[$column] = $property;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));

        $setup = [];
        $captureVars = [];
        $lookupArgVars = [];

        foreach ($lookupParamOrder as $idx => $lookupParamName) {
            $idColumn = $lookupParamColumns[$lookupParamName] ?? null;
            if (!is_string($idColumn) || $idColumn === '') {
                return null;
            }

            $property = $columnToProperty[$idColumn] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $expr = $this->resolveCollectionCacheResultMapParamExpr(
                $mapper,
                $statementParams,
                $resultMap,
                $paramTypes,
                $objectParam,
                $lookupParamName,
                $property
            );
            if ($expr === null) {
                return null;
            }

            $lookupArgVar = '$__targetLookupArg' . $counter . '_' . $idx;
            $setup[] = "{$lookupArgVar} = {$expr};";
            $lookupArgVars[] = $lookupArgVar;
        }

        $lookupHasNullVar = '$__targetLookupHasNull' . $counter;
        $lookupRowsVar = '$__targetLookupRows' . $counter;
        $lookupRowVar = '$__targetLookupRow' . $counter;
        $setup[] = "{$lookupHasNullVar} = false;";
        foreach ($lookupArgVars as $lookupArgVar) {
            $setup[] = "if ({$lookupArgVar} === null) {";
            $setup[] = "    {$lookupHasNullVar} = true;";
            $setup[] = '}';
        }
        $setup[] = "{$lookupRowVar} = null;";
        $setup[] = "if (!{$lookupHasNullVar}) {";
        $setup[] = "    {$lookupRowsVar} = \$this->dataAccess->{$lookupStatementId}(" . implode(', ', $lookupArgVars) . ');';
        $setup[] = "    {$lookupRowVar} = is_array({$lookupRowsVar}) ? ({$lookupRowsVar}[0] ?? null) : null;";
        $setup[] = '}';

        $argVars = [];
        foreach ($paramOrder as $idx => $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            $setup[] = "{$argVar} = " . $this->renderLookupRowValueExpr(
                $mapper,
                $statement,
                $resultMap,
                $lookupRowVar,
                $column,
                is_string($property) ? $property : null
            ) . ';';
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * @param array{
     *   statementId:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>
     * }|null $targetLookup
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @return array{0:string[],1:array<string, string>}|null
     */
    private function resolveResultMapLookupOldArgVarsFromObjectVar(
        MapperIr $mapper,
        ?StatementIr $statement,
        ResultMapIr $resultMap,
        ?array $targetLookup,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
        string $objectVar,
        string $varPrefix,
        int $counter
    ): ?array {
        if ($targetLookup === null) {
            return null;
        }

        $lookupStatementId = is_string($targetLookup['statementId'] ?? null) ? $targetLookup['statementId'] : '';
        $lookupParamOrder = is_array($targetLookup['paramOrder'] ?? null) ? $targetLookup['paramOrder'] : [];
        $lookupParamColumns = is_array($targetLookup['paramColumns'] ?? null) ? $targetLookup['paramColumns'] : [];
        if ($lookupStatementId === '' || $lookupParamOrder === [] || $lookupParamColumns === []) {
            return null;
        }

        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        $columnToProperty = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }
            $columnToProperty[$column] = $property;
        }

        $setup = [];
        $lookupArgVars = [];

        foreach ($lookupParamOrder as $idx => $lookupParamName) {
            $idColumn = $lookupParamColumns[$lookupParamName] ?? null;
            if (!is_string($idColumn) || $idColumn === '') {
                return null;
            }

            $property = $columnToProperty[$idColumn] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, $objectVar, $property);
            if ($expr === null) {
                return null;
            }

            $lookupArgVar = '$__targetLookupArg' . $counter . '_' . $idx;
            $setup[] = "{$lookupArgVar} = is_object({$objectVar}) ? ({$expr}) : null;";
            $lookupArgVars[] = $lookupArgVar;
        }

        $lookupHasNullVar = '$__targetLookupHasNull' . $counter;
        $lookupRowsVar = '$__targetLookupRows' . $counter;
        $lookupRowVar = '$__targetLookupRow' . $counter;
        $setup[] = "{$lookupHasNullVar} = false;";
        foreach ($lookupArgVars as $lookupArgVar) {
            $setup[] = "if ({$lookupArgVar} === null) {";
            $setup[] = "    {$lookupHasNullVar} = true;";
            $setup[] = '}';
        }
        $setup[] = "{$lookupRowVar} = null;";
        $setup[] = "if (!{$lookupHasNullVar}) {";
        $setup[] = "    {$lookupRowsVar} = \$this->dataAccess->{$lookupStatementId}(" . implode(', ', $lookupArgVars) . ');';
        $setup[] = "    {$lookupRowVar} = is_array({$lookupRowsVar}) ? ({$lookupRowsVar}[0] ?? null) : null;";
        $setup[] = '}';

        $argVars = [];
        foreach ($paramOrder as $idx => $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            $setup[] = "{$argVar} = " . $this->renderLookupRowValueExpr(
                $mapper,
                $statement,
                $resultMap,
                $lookupRowVar,
                $column,
                is_string($property) ? $property : null
            ) . ';';
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars];
    }

    private function renderLookupRowValueExpr(
        MapperIr $mapper,
        ?StatementIr $statement,
        ResultMapIr $resultMap,
        string $lookupRowVar,
        string $column,
        ?string $property = null
    ): string {
        $writeMapColumns = $statement !== null
            ? $this->writeMapColumnsForResultMap($mapper, $statement, $resultMap)
            : [];
        $candidates = CollectionKeyColumnCandidates::forProperty(
            $mapper,
            $resultMap,
            $column,
            $property,
            $writeMapColumns
        );
        $expr = 'null';
        foreach (array_reverse($candidates) as $candidate) {
            $candidateLiteral = var_export($candidate, true);
            $expr = "is_array({$lookupRowVar}) && array_key_exists({$candidateLiteral}, {$lookupRowVar}) ? {$lookupRowVar}[{$candidateLiteral}] : ({$expr})";
        }

        return $expr;
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $properties
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveCollectionCacheResultMapArgVars(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $properties,
        string $varPrefix,
        int $counter
    ): ?array {
        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));

        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach ($paramOrder as $idx => $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $expr = $this->resolveCollectionCacheResultMapParamExpr(
                $mapper,
                $statementParams,
                $resultMap,
                $paramTypes,
                $objectParam,
                $paramName,
                $property
            );
            if ($expr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$expr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $properties
     * @return array{0:string[],1:array<string, string>}|null
     */
    private function resolveCollectionCacheResultMapArgVarsFromObjectVar(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $properties,
        string $objectVar,
        string $varPrefix,
        int $counter
    ): ?array {
        $setup = [];
        $argVars = [];

        foreach ($paramOrder as $idx => $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, $objectVar, $property);
            if ($expr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = is_object({$objectVar}) ? ({$expr}) : null;";
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveResultMapWhereOldArgVars(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
        string $varPrefix,
        int $counter
    ): ?array {
        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach ($paramOrder as $idx => $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $expr = null;
            foreach ($this->findWhereParamTokens($mapper, $statement, $resultMap, $column, is_string($property) ? $property : null) as $token) {
                if (is_string($property) && $property !== '' && $this->isCurrentPropertyWhereToken($token, $property)) {
                    continue;
                }
                $expr = $this->resolveStatementParamTokenExpr($mapper, $statement, $resultMap, $token);
                if ($expr !== null) {
                    break;
                }
            }
            if ($expr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$expr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string>|null $properties
     * @param array<string, string> $paramColumns
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveTargetCrudCollectionCacheArgVars(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        ?array $properties,
        array $paramColumns,
        string $varPrefix,
        int $counter
    ): ?array {
        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
        $writeMapMatches = $writeMap !== null
            && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\');

        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach ($paramOrder as $idx => $paramName) {
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $expr = null;
            if (is_string($property) && $property !== '') {
                $expr = $this->resolveCollectionCacheResultMapParamExpr(
                    $mapper,
                    $statementParams,
                    $resultMap,
                    $paramTypes,
                    $objectParam,
                    $paramName,
                    $property
                );
            }
            if ($expr === null) {
                $expr = $this->resolveTargetCrudStatementParamExpr(
                    $statementParams,
                    $paramTypes,
                    $objectParam,
                    $column,
                    $paramName,
                    $writeMapMatches ? $writeMapColumns : [],
                    is_string($property) ? $property : null
                );
            }
            if ($expr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$expr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * @param string[] $statementParams
     * @param array<string, ?string> $paramTypes
     */
    private function resolveCollectionCacheResultMapParamExpr(
        MapperIr $mapper,
        array $statementParams,
        ResultMapIr $resultMap,
        array $paramTypes,
        ?string $objectParam,
        string $paramName,
        string $property
    ): ?string {
        $expr = null;
        if (in_array($paramName, $statementParams, true)) {
            $expr = $this->resolveDirectResultMapParamExpr($mapper, $resultMap, $paramName, $property, $paramTypes);
        }
        if ($expr === null && !str_contains($property, '.') && in_array($property, $statementParams, true)) {
            $expr = $this->resolveDirectResultMapParamExpr($mapper, $resultMap, $property, $property, $paramTypes);
        }
        if ($expr === null && $objectParam !== null) {
            $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, '$' . $objectParam, $property);
        }

        return $expr;
    }

    /**
     * @param string[] $statementParams
     * @param array<string, ?string> $paramTypes
     * @param array<string, array{property:string, write:string}> $writeMapColumns
     */
    private function resolveTargetCrudStatementParamExpr(
        array $statementParams,
        array $paramTypes,
        ?string $objectParam,
        string $column,
        string $paramName,
        array $writeMapColumns,
        ?string $property = null
    ): ?string {
        if (in_array($paramName, $statementParams, true) && ($paramTypes[$paramName] ?? null) === null) {
            return '$' . $paramName;
        }
        if (in_array($column, $statementParams, true) && ($paramTypes[$column] ?? null) === null) {
            return '$' . $column;
        }

        $writeProperty = $property;
        if (!is_string($writeProperty) || $writeProperty === '') {
            $writeProperty = WriteMapPropertyMatcher::propertyForToken($writeMapColumns, $column);
        }
        if (!is_string($writeProperty) || $writeProperty === '') {
            return null;
        }

        if (!str_contains($writeProperty, '.') && in_array($writeProperty, $statementParams, true) && ($paramTypes[$writeProperty] ?? null) === null) {
            return '$' . $writeProperty;
        }

        if ($objectParam === null) {
            return null;
        }

        return $this->renderWriteMapObjectReadExpr('$' . $objectParam, $writeProperty);
    }

    private function resolveStatementParamTokenExpr(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $token
    ): ?string {
        $root = $this->context->rootParamName($token);
        if (!in_array($token, $this->context->statementParamNames($statement), true)) {
            return null;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $typeName = $paramTypes[$root] ?? null;
        if ($root === $token) {
            if (array_key_exists($root, $paramTypes)) {
                return $typeName === null ? '$' . $root : null;
            }

            $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));
            if ($objectParam === null) {
                return null;
            }

            $writeMap = $this->resolveWriteMap($mapper, $statement);
            $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
            $writeProperty = WriteMapPropertyMatcher::propertyForToken($writeMapColumns, $token);
            if (!is_string($writeProperty) || $writeProperty === '') {
                return null;
            }

            return $this->renderWriteMapObjectReadExpr('$' . $objectParam, $writeProperty);
        }

        $property = substr($token, strlen($root) + 1);
        if ($property === '') {
            return null;
        }
        if ($typeName === ltrim($resultMap->getType(), '\\')) {
            $property = $this->normalizeStatementObjectTokenProperty($mapper, $statement, $resultMap, $property);
            if ($property === null) {
                return null;
            }
            return $this->renderResultMapObjectReadExpr($mapper, $resultMap, '$' . $root, $property);
        }

        $property = $this->normalizeStatementTokenProperty($mapper, $statement, $resultMap, $property);
        if ($property === null) {
            return null;
        }

        return $this->renderWriteMapObjectReadExpr('$' . $root, $property);
    }

    /**
     * @return string[]
     */
    private function findWhereParamTokens(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $column,
        ?string $property = null
    ): array
    {
        $where = StatementPatternSql::extractWhereClause($statement);
        if ($where === null) {
            return [];
        }

        $tokens = [];
        foreach ($this->whereTokenCandidates($mapper, $statement, $resultMap, $column, $property) as $candidate) {
            $pattern = '/\b' . preg_quote($candidate, '/') . '\b\s*=\s*(?:#\{([^}]+)\}|:([A-Za-z_][A-Za-z0-9_.]*))/i';
            if (preg_match_all($pattern, $where, $matches, \PREG_SET_ORDER) < 1) {
                continue;
            }

            foreach ($matches as $match) {
                $token = $match[1] !== '' ? $match[1] : ($match[2] ?? '');
                if ($token === '' || isset($tokens[$token])) {
                    continue;
                }
                $tokens[$token] = true;
            }
        }

        return array_keys($tokens);
    }

    /**
     * @return string[]
     */
    private function whereTokenCandidates(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $column,
        ?string $property = null
    ): array
    {
        $candidates = [];
        foreach ([$column, $property] as $candidate) {
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }
            $candidates[$candidate] = true;
            if (str_contains($candidate, '.')) {
                $tail = substr($candidate, strrpos($candidate, '.') + 1);
                if ($tail !== '') {
                    $candidates[$tail] = true;
                }
            }
        }

        if (is_string($property) && $property !== '') {
            $writeMap = $this->resolveWriteMap($mapper, $statement);
            if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\')) {
                foreach (WriteMapPropertyMatcher::columnsForProperty($this->writeMapColumnPlan($mapper, $writeMap), $property) as $candidate) {
                    if ($candidate !== '') {
                        $candidates[$candidate] = true;
                    }
                }
            }
        }

        return array_keys($candidates);
    }

    private function isCurrentPropertyWhereToken(string $token, string $property): bool
    {
        if ($token === $property) {
            return true;
        }

        $root = $this->context->rootParamName($token);
        if ($root === $token) {
            return false;
        }

        return substr($token, strlen($root) + 1) === $property;
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string> $ownerProperties
     */
    private function renderOwnerCrudCurrentKeyStableExpr(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        array $ownerProperties
    ): ?string {
        if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
            return null;
        }

        if (!$statement->isDynamic()) {
            return $this->statementMutatesCollectionKey(
                $mapper,
                $statement,
                $resultMap,
                $paramColumns,
                $ownerProperties
            ) ? null : 'true';
        }

        if (!in_array('fields', $this->context->orderedParams($statement), true)) {
            return null;
        }

        $guardNames = [];
        foreach ($paramOrder as $paramName) {
            $guardNames[$paramName] = true;

            $column = $paramColumns[$paramName] ?? null;
            if (is_string($column) && $column !== '') {
                $guardNames[$column] = true;
            }

            $property = $ownerProperties[$paramName] ?? null;
            if (is_string($property) && $property !== '') {
                $guardNames[$property] = true;
            }
        }
        if ($guardNames === []) {
            return null;
        }

        return implode(' && ', array_map(
            static fn(string $name): string => '!array_key_exists(' . var_export($name, true) . ', $fields)',
            array_keys($guardNames)
        ));
    }

    /**
     * @param array<string, string> $paramColumns
     */
    private function statementMutatesCollectionKey(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramColumns,
        ?array $properties = null
    ): bool
    {
        return CollectionKeyMutationDetector::statementMutates(
            $statement,
            $paramColumns,
            $properties,
            $this->writeMapColumnsForResultMap($mapper, $statement, $resultMap)
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderOwnerCrudCurrentKeyAction(
        string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        return $this->renderGuardedCurrentKeyAction(
            $stableExpr,
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $indent
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderOwnerCrudSnapshotMissFallbackAction(
        ?string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        if ($stableExpr === null) {
            $this->failCollectionCacheMutation(
                $this->relationIdFromLiteral($relationIdLiteral),
                'owner snapshot miss fallback'
            );
        }

        return $this->renderOwnerCrudCurrentKeyAction(
            $stableExpr,
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $indent
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $targetProperties
     */
    private function renderTargetCrudCurrentKeyStableExpr(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $targetProperties
    ): ?string
    {
        if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
            return null;
        }

        if (!$statement->isDynamic()) {
            return $this->statementMutatesCollectionKey(
                $mapper,
                $statement,
                $resultMap,
                $paramColumns,
                $targetProperties
            ) ? null : 'true';
        }

        if (!in_array('fields', $this->context->orderedParams($statement), true)) {
            return null;
        }

        $guardNames = $this->targetCrudUpdateGuardNames($mapper, $statement, $resultMap, $paramOrder, $paramColumns, $targetProperties);
        if ($guardNames === []) {
            return null;
        }

        return implode(' && ', array_map(
            static fn(string $name): string => '!array_key_exists(' . var_export($name, true) . ', $fields)',
            $guardNames
        ));
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $targetProperties
     * @return string[]
     */
    private function targetCrudUpdateGuardNames(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $targetProperties
    ): array {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = [];
        if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\')) {
            $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
        }

        $names = [];
        foreach ($paramOrder as $paramName) {
            $names[$paramName] = true;

            $column = $paramColumns[$paramName] ?? null;
            if (is_string($column) && $column !== '') {
                $names[$column] = true;
                $writeProperty = $writeMapColumns[$column]['property'] ?? null;
                if (is_string($writeProperty) && $writeProperty !== '') {
                    $names[$writeProperty] = true;
                }
            }

            $property = is_array($targetProperties) ? ($targetProperties[$paramName] ?? null) : null;
            if (is_string($property) && $property !== '') {
                $names[$property] = true;
            }
        }

        return array_values(array_keys($names));
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderTargetCrudCurrentKeyAction(
        string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        return $this->renderGuardedCurrentKeyAction(
            $stableExpr,
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $indent
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderTargetCrudSnapshotMissFallbackAction(
        ?string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        if ($stableExpr === null) {
            $this->failCollectionCacheMutation(
                $this->relationIdFromLiteral($relationIdLiteral),
                'target snapshot miss fallback'
            );
        }

        return $this->renderTargetCrudCurrentKeyAction(
            $stableExpr,
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $indent
        );
    }

    private function relationIdFromLiteral(string $relationIdLiteral): string
    {
        return stripslashes(trim($relationIdLiteral, "'"));
    }

    /**
     * @return string[]
     */
    private function renderDynamicFieldsMutationGuardSetup(
        ?string $stableExpr,
        string $relationIdLiteral,
        ?string $snapshotVar = null
    ): array {
        if ($stableExpr === null || $stableExpr === 'true') {
            return [];
        }

        $relationId = $this->relationIdFromLiteral($relationIdLiteral);
        $message = var_export(
            "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.",
            true
        );

        if ($snapshotVar !== null) {
            return [
                "if (!is_array({$snapshotVar}) && !({$stableExpr})) {",
                "    throw new \\RuntimeException({$message});",
                '}',
            ];
        }

        return [
            "if (!({$stableExpr})) {",
            "    throw new \\RuntimeException({$message});",
            '}',
        ];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderGuardedCurrentKeyAction(
        string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        if ($stableExpr === 'true') {
            return $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                $relationIdLiteral,
                $paramOrder,
                $argVars,
                $counter,
                $indent
            );
        }

        $lines = [];
        $pad = str_repeat(' ', $indent);
        $runtimeIndent = $indent + 4;
        $runtimePad = str_repeat(' ', $runtimeIndent);
        $relationId = $this->relationIdFromLiteral($relationIdLiteral);

        $lines[] = "{$pad}if ({$stableExpr}) {";
        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $runtimeIndent
        ) as $line) {
            $lines[] = $line;
        }
        $lines[] = "{$pad}} else {";
        $lines[] = "{$runtimePad}throw new \\RuntimeException(" . var_export(
            "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.",
            true
        ) . ');';
        $lines[] = "{$pad}}";

        return $lines;
    }

    private function failCollectionCacheMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}."
        );
    }

    /**
     * @param array<string, ?string> $paramTypes
     */
    private function resolveDirectResultMapParamExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $paramName,
        string $property,
        array $paramTypes
    ): ?string {
        $typeName = $paramTypes[$paramName] ?? null;
        if ($typeName === null) {
            return '$' . $paramName;
        }

        if ($typeName !== ltrim($resultMap->getType(), '\\')) {
            return null;
        }

        return $this->renderResultMapObjectReadExpr($mapper, $resultMap, '$' . $paramName, $property);
    }

    private function renderResultMapObjectReadExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $objectVar,
        string $property
    ): ?string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $embeddable = $resultMap->findEmbeddable($root);
            if ($embeddable === null) {
                return null;
            }

            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                return null;
            }

            $rootExpr = $this->renderResultMapObjectReadExprSingle($mapper, $resultMap, $objectVar, $root);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $tempVar, $child);

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        return $this->renderResultMapObjectReadExprSingle($mapper, $resultMap, $objectVar, $property);
    }

    private function renderResultMapObjectReadExprSingle(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $objectVar,
        string $property
    ): string {
        $field = $this->findField($resultMap, $property);
        $access = $field?->getReadAccess()
            ?? $resultMap->getReadAccess()
            ?? $mapper->getReadAccess();
        if ($access === 'getter') {
            $method = $this->context->getterName($property, $field?->getGetter());
            return "{$objectVar}->{$method}()";
        }

        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$objectVar}, {$propExpr})";
    }

    private function renderEmbeddableObjectReadExpr(
        MapperIr $mapper,
        EmbeddableMapIr $embeddableMap,
        string $objectVar,
        string $property
    ): string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $rootExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $objectVar, $root);
            $childExpr = $this->renderEmbeddableObjectReadExpr($mapper, $embeddableMap, $tempVar, $child);

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        $field = $this->findEmbeddableField($embeddableMap, $property);
        $access = $field?->getReadAccess()
            ?? $embeddableMap->getReadAccess()
            ?? $mapper->getReadAccess();
        if ($access === 'getter') {
            $method = $this->context->getterName($property, $field?->getGetter());
            return "{$objectVar}->{$method}()";
        }

        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$objectVar}, {$propExpr})";
    }

    /**
     * @return array<string, ?string>
     */
    private function resolveMethodParamTypes(MapperIr $mapper, StatementIr $statement): array
    {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            return [];
        }

        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramType = $param->getType();
            if (!$paramType instanceof \ReflectionNamedType || $paramType->isBuiltin()) {
                $paramTypes[$param->getName()] = null;
                continue;
            }
            $paramTypes[$param->getName()] = ltrim($paramType->getName(), '\\');
        }

        return $paramTypes;
    }

    /**
     * @param array<string, ?string> $paramTypes
     */
    private function resolveTypedObjectParamName(array $paramTypes, string $normalizedType): ?string
    {
        foreach ($paramTypes as $name => $typeName) {
            if ($typeName === $normalizedType) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return array{0:string[],1:string,2:string[]}|null
     */
    private function resolveResultMapSnapshotVar(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        int $counter
    ): ?array {
        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));
        $setup = [];
        $checks = [];
        $parts = [];

        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $expr = null;
            if ($objectParam !== null) {
                $expr = $this->renderResultMapObjectReadExpr($mapper, $resultMap, '$' . $objectParam, $property);
            }
            if ($expr === null) {
                foreach (array_values(array_unique([$property, $column])) as $candidate) {
                    if (!in_array($candidate, $statementParams, true)) {
                        continue;
                    }
                    $expr = $this->resolveDirectResultMapParamExpr(
                        $mapper,
                        $resultMap,
                        $candidate,
                        $property,
                        $paramTypes
                    );
                    if ($expr !== null) {
                        break;
                    }
                }
            }
            if ($expr === null) {
                return null;
            }

            $valueVar = '$__targetKeyPart' . $counter . '_' . $idx;
            $setup[] = "{$valueVar} = {$expr};";
            $checks[] = "{$valueVar} !== null && {$valueVar} !== '' && {$valueVar} !== 0";
            $parts[] = "(string){$valueVar}";
        }

        $checkExpr = implode(' && ', $checks);
        $concatExpr = implode(" . '|' . ", $parts);
        $keyVar = '$__targetKey' . $counter;
        $snapshotVar = '$__targetSnapshot' . $counter;
        $typeLiteral = var_export(ltrim($resultMap->getType(), '\\'), true);
        $setup[] = "{$keyVar} = ({$checkExpr}) ? ({$concatExpr}) : null;";
        $setup[] = "{$snapshotVar} = {$keyVar} !== null ? \$this->snapshotGet({$typeLiteral}, {$keyVar}) : null;";

        return [$setup, $snapshotVar, [$snapshotVar]];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $properties
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveCollectionCacheSnapshotArgVars(
        array $paramOrder,
        array $properties,
        array $paramColumns,
        string $snapshotVar,
        string $varPrefix,
        int $counter
    ): ?array {
        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach ($paramOrder as $idx => $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $snapshotExpr = $this->renderSnapshotLookupExpr($property, $column, $snapshotVar);
            if ($snapshotExpr === null) {
                return null;
            }

            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$snapshotExpr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    private function renderWriteMapObjectReadExpr(string $objectVar, string $property): ?string
    {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $rootExpr = $this->renderWriteMapObjectReadExpr($objectVar, $root);
            if ($rootExpr === null) {
                return null;
            }

            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->renderWriteMapObjectReadExpr($tempVar, $child);
            if ($childExpr === null) {
                return null;
            }

            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }

        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$objectVar}, {$propExpr})";
    }

    private function renderSnapshotLookupExpr(string $property, string $column, string $snapshotVar): ?string
    {
        $candidates = [];
        if ($property !== '' && !str_contains($property, '.')) {
            $candidates[] = $property;
        }
        if ($column !== '' && !in_array($column, $candidates, true)) {
            $candidates[] = $column;
        }
        if ($candidates === []) {
            return null;
        }

        $expr = 'null';
        for ($idx = count($candidates) - 1; $idx >= 0; $idx--) {
            $keyExpr = var_export($candidates[$idx], true);
            $expr = "(is_array({$snapshotVar}) && array_key_exists({$keyExpr}, {$snapshotVar}) ? {$snapshotVar}[{$keyExpr}] : {$expr})";
        }

        return $expr;
    }

    private function normalizeStatementTokenProperty(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $property
    ): ?string {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = [];
        if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\')) {
            $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
        }

        return ResultMapTokenPropertyResolver::normalize($resultMap, $writeMapColumns, $property);
    }

    private function normalizeStatementObjectTokenProperty(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $property
    ): ?string {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = [];
        if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\')) {
            $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
        }

        return ResultMapTokenPropertyResolver::normalizeOrOriginal($resultMap, $writeMapColumns, $property);
    }

    /**
     * @return array<string, array{property:string, write:string}>
     */
    private function writeMapColumnPlan(MapperIr $mapper, ?WriteMapIr $writeMap): array
    {
        if ($writeMap === null) {
            return [];
        }

        $map = [];
        foreach ($writeMap->getFields() as $field) {
            $map[$field->getColumn()] = [
                'property' => $field->getProperty(),
                'write' => $field->getWrite(),
            ];
        }
        foreach ($writeMap->getEmbeddables() as $embeddable) {
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $map[$prefix . $field->getColumn()] = [
                    'property' => $embeddable->getProperty() . '.' . $field->getProperty(),
                    'write' => $embeddable->getWrite(),
                ];
            }
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function writeMapColumnsForResultMap(MapperIr $mapper, StatementIr $statement, ResultMapIr $resultMap): array
    {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        if ($writeMap === null || $this->normalizeClassName($writeMap->getType()) !== ltrim($resultMap->getType(), '\\')) {
            return [];
        }

        return $this->writeMapColumnPlan($mapper, $writeMap);
    }

    private function resolveWriteMap(MapperIr $mapper, StatementIr $statement): ?WriteMapIr
    {
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null) {
            return null;
        }

        return $mapper->getWriteMap($writeMapId);
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }

    private function findField(ResultMapIr $resultMap, string $property): ?FieldMapIr
    {
        foreach ($resultMap->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return $field;
            }
        }

        return null;
    }

    private function findEmbeddableField(EmbeddableMapIr $embeddableMap, string $property): ?FieldMapIr
    {
        foreach ($embeddableMap->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return $field;
            }
        }

        return null;
    }

    private function joinLines(array $lines): string
    {
        return CodeWriter::fromLines($lines);
    }

    private function resolveAssignAccessForParam(
        MapperIr $mapper,
        ?\ReflectionMethod $method,
        string $paramName
    ): ?string {
        if ($method === null) {
            return $mapper->getAssignAccess();
        }
        foreach ($method->getParameters() as $param) {
            if ($param->getName() !== $paramName) {
                continue;
            }
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                return $mapper->getAssignAccess();
            }
            $map = $mapper->findResultMapByType($type->getName());
            return $map?->getAssignAccess() ?? $mapper->getAssignAccess();
        }
        return $mapper->getAssignAccess();
    }

    private function renderAssignLine(
        string $objVar,
        string $property,
        string $valueExpr,
        ?string $assignAccess
    ): string {
        if ($assignAccess === 'setter') {
            $method = $this->context->setterName($property);
            return "{$objVar}->{$method}({$valueExpr});";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$objVar}, {$propExpr}, {$valueExpr});";
    }
}
