<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;

final class MapperMethodRenderer
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly RelationCodeRenderer $relationRenderer
    ) {}

    public function render(StatementIr $statement, MapperIr $mapper): string
    {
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

        if ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getReturning() !== null) {
            $body = $this->renderInsertReturningBody($statement, $methodName, $args, $mapper, $method);
        } elseif ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getSelectKey() !== null) {
            $body = $this->renderInsertSelectKeyBody($statement, $methodName, $args, $mapper, $method);
        } else {
            $body = $this->renderDmlBody($statement, $methodName, $args);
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

    private function renderDmlBody(StatementIr $statement, string $methodName, string $args): string
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $allowsNull = $statement->returnAllowsNull();
        $allowsNullLiteral = $allowsNull ? 'true' : 'false';
        $kind = $statement->getKind();

        if ($type === 'void') {
            return "        \$this->dataAccess->{$methodName}({$args});\n        return;";
        }

        $resultLine = "        \$result = \$this->dataAccess->{$methodName}({$args});";

        if ($type === 'mixed' || $type === 'array' || $type === 'iterable') {
            return $resultLine . "\n        return \$result;";
        }

        if ($type === 'null') {
            return $resultLine . "\n        return null;";
        }

        if (!$this->context->isBuiltinType($type)) {
            throw new \RuntimeException("Unsupported return type for {$kind}: {$type}");
        }

        if ($type === 'bool') {
            return $resultLine . "\n        return ((int)(\$result['rowCount'] ?? 0)) > 0;";
        }

        if (!in_array($type, ['int', 'float', 'string'], true)) {
            throw new \RuntimeException("Unsupported return type for {$kind}: {$type}");
        }

        $isInsert = $kind === StatementIr::KIND_INSERT;
        if ($isInsert) {
            if ($allowsNull) {
                return $resultLine
                    . "\n        if (array_key_exists('lastInsertId', \$result) && \$result['lastInsertId'] !== null) {"
                    . "\n            return ({$type})\$result['lastInsertId'];"
                    . "\n        }"
                    . "\n        return null;";
            }
            return $resultLine . "\n        return ({$type})(\$result['lastInsertId'] ?? 0);";
        }

        $rowCountExpr = "\$result['rowCount'] ?? 0";
        return $resultLine . "\n        return ({$type})({$rowCountExpr});";
    }

    private function renderInsertReturningBody(
        StatementIr $statement,
        string $methodName,
        string $args,
        MapperIr $mapper,
        ?\ReflectionMethod $method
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
                    $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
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
                $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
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
            $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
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
        $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";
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
        ?\ReflectionMethod $method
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
            $lines[] = "        \$this->dataAccess->{$methodName}({$args});";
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
            $lines[] = "        \$result = \$this->dataAccess->{$methodName}({$args});";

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
        $lines[] = "        \$this->dataAccess->{$methodName}({$args});";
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
