<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class SelectMethodRenderer
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly RelationCodeRenderer $relationRenderer
    ) {
    }

    public function render(
        StatementIr $statement,
        MapperIr $mapper,
        string $methodName,
        string $signature,
        string $args,
        string $returnDecl
    ): string {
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
        $entityCacheLookupKeyExpr = $this->renderEntityCacheLookupKeyExpr($statement, $this->context->getInterfaceMethod($mapper, $methodName), $resultMap);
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
}
