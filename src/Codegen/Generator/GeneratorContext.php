<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class GeneratorContext
{
    /** @var array<string, array<string, \ReflectionMethod>> */
    private array $interfaceMethodCache = [];

    public function baseNameFromNamespace(string $namespace): string
    {
        $namespace = trim($namespace, '\\');
        if ($namespace === '') {
            throw new \RuntimeException('Empty namespace');
        }
        $parts = explode('\\', $namespace);
        return end($parts) ?: '';
    }

    public function classShortName(string $fqcn): string
    {
        $fqcn = trim($fqcn, '\\');
        $parts = explode('\\', $fqcn);
        return end($parts) ?: '';
    }

    public function namespaceOf(string $fqcn): string
    {
        $fqcn = ltrim($fqcn, '\\');
        $pos = strrpos($fqcn, '\\');
        if ($pos === false) {
            return '';
        }
        return substr($fqcn, 0, $pos);
    }

    public function classNameOf(string $fqcn): string
    {
        $fqcn = ltrim($fqcn, '\\');
        $pos = strrpos($fqcn, '\\');
        if ($pos === false) {
            return $fqcn;
        }
        return substr($fqcn, $pos + 1);
    }

    public function studly(string $value): string
    {
        $value = str_replace(['-', '_'], ' ', $value);
        $value = ucwords($value);
        return str_replace(' ', '', $value);
    }

    public function lazyClassName(string $parentType, string $property): string
    {
        $namespace = $this->namespaceOf($parentType);
        $class = $this->studly($property) . 'Lazy';
        return $namespace !== '' ? $namespace . '\\' . $class : $class;
    }

    public function lazyLoaderMethod(string $property): string
    {
        return 'load' . $this->studly($property);
    }

    public function getterName(string $property, ?string $override = null): string
    {
        return $override ?? 'get' . $this->studly($property);
    }

    public function setterName(string $property, ?string $override = null): string
    {
        return $override ?? 'set' . $this->studly($property);
    }

    public function selectKeyMethodName(string $statementId): string
    {
        return '__selectKeyFor' . ucfirst($statementId);
    }

    public function psr0Path(string $fqcn): string
    {
        $fqcn = ltrim($fqcn, '\\');
        $parts = explode('\\', $fqcn);
        $class = array_pop($parts);
        $classPath = str_replace('_', '/', $class);
        $nsPath = $parts ? implode('/', $parts) : '';
        $path = $nsPath !== '' ? $nsPath . '/' . $classPath : $classPath;
        return $path . '.php';
    }

    public function repositoryClassName(MapperIr $mapper, string $baseName): ?string
    {
        $interface = $mapper->getInterface();
        if ($interface === null) {
            return null;
        }
        $interfaceShort = $this->classNameOf($interface);
        $repoShort = $baseName . 'Repository';
        if ($interfaceShort === $repoShort) {
            $repoShort .= 'Impl';
        }
        $namespace = $mapper->getNamespace();
        return $namespace . '\\' . $repoShort;
    }

    /** @return string[] */
    public function orderedParams(StatementIr $statement): array
    {
        $order = $statement->getParamOrder();
        if ($order !== null) {
            return $order;
        }
        $seen = [];
        $ordered = [];
        $names = [];
        foreach ($statement->getParams() as $param) {
            $names[] = $param->getName();
        }
        foreach ($statement->getTextParams() as $param) {
            $names[] = $param;
        }
        foreach ($statement->getTestParams() as $param) {
            $names[] = $param;
        }
        foreach ($statement->getForeachCollections() as $param) {
            $names[] = $param;
        }
        foreach ($statement->getBindParams() as $param) {
            $names[] = $param;
        }
        if ($statement->getBulkParam() !== null) {
            $names[] = $statement->getBulkParam();
        }
        foreach ($names as $name) {
            $root = $this->rootParamName($name);
            if (isset($seen[$root])) {
                continue;
            }
            $seen[$root] = true;
            $ordered[] = $root;
        }
        return $ordered;
    }

    /** @return string[] */
    public function statementParamNames(StatementIr $statement): array
    {
        $seen = [];
        $ordered = [];
        foreach ($statement->getParams() as $param) {
            $name = $param->getName();
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $ordered[] = $name;
        }
        return $ordered;
    }

    public function rootParamName(string $name): string
    {
        $pos = strpos($name, '.');
        if ($pos === false) {
            return $name;
        }
        return substr($name, 0, $pos);
    }

    /**
     * @param string[] $params
     */
    public function renderParamSignature(array $params): string
    {
        if ($params === []) {
            return '';
        }
        $items = [];
        foreach ($params as $name) {
            $items[] = 'mixed $' . $name;
        }
        return implode(', ', $items);
    }

    /**
     * @param string[] $params
     */
    public function renderArgsList(array $params): string
    {
        if ($params === []) {
            return '';
        }
        $items = [];
        foreach ($params as $name) {
            $items[] = '$' . $name;
        }
        return implode(', ', $items);
    }

    /**
     * @param string[] $items
     */
    public function renderArgsListFromStrings(array $items): string
    {
        if ($items === []) {
            return '';
        }
        return implode(', ', $items);
    }

    public function renderArgsListFromReflection(\ReflectionMethod $method): string
    {
        $args = [];
        foreach ($method->getParameters() as $param) {
            $args[] = $param->isVariadic() ? '...' . '$' . $param->getName() : '$' . $param->getName();
        }
        return $this->renderArgsListFromStrings($args);
    }

    /**
     * @return string[]
     */
    public function resultMapIdColumns(ResultMapIr $resultMap): array
    {
        $columns = [];
        foreach ($resultMap->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                $columns[] = $field->getColumn();
            }
        }
        return $columns;
    }

    /**
     * @return string[]
     */
    public function resultMapIdProperties(ResultMapIr $resultMap): array
    {
        $properties = [];
        foreach ($resultMap->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                $properties[] = $field->getProperty();
            }
        }
        return $properties;
    }

    public function identityTypeLiteral(ResultMapIr $resultMap): string
    {
        return var_export(ltrim($resultMap->getIdentityType(), '\\'), true);
    }

    public function buildMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'buildFor' . $short;
    }

    public function hydrateMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'hydrateFor' . $short;
    }

    public function insertGraphMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'insert' . $short . 'Graph';
    }

    public function updateSelfMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'update' . $short . 'Self';
    }

    public function updateGraphMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'update' . $short . 'Graph';
    }

    public function updateGraphFieldsMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'update' . $short . 'GraphFields';
    }

    public function updateFieldsMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'update' . $short . 'Fields';
    }

    public function supportsUpdateFieldsMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'supportsUpdate' . $short . 'Fields';
    }

    public function updateFieldsAllowlistMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'update' . $short . 'FieldsAllowlist';
    }

    public function deleteGraphMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'delete' . $short . 'Graph';
    }

    public function orphanRemovalMethodName(ResultMapIr $resultMap, string $property): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'delete' . $short . $this->studly($property) . 'Orphans';
    }

    public function orphanRemovalByOwnerMethodName(ResultMapIr $resultMap, string $property): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'delete' . $short . $this->studly($property) . 'OrphansByOwner';
    }

    public function attachMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'attach' . $short;
    }

    public function mergeMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'merge' . $short;
    }

    public function snapshotMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'snapshot' . $short;
    }

    public function persistMissingIdMethodName(ResultMapIr $resultMap): string
    {
        $short = $this->classShortName($resultMap->getType());
        return 'persist' . $short . 'MissingId';
    }

    /**
     * @param string[] $lines
     */
    public function indentLines(array $lines, int $spaces): string
    {
        $pad = str_repeat(' ', $spaces);
        return implode("\n", array_map(static fn(string $line): string => $pad . $line, $lines));
    }

    public function renderSqlNowdoc(string $sql): string
    {
        // Keep generated code readable, but avoid delimiter collisions that can break PHP output.
        // If SQL contains a standalone line equal to the nowdoc label, the nowdoc would terminate early.
        $label = 'SQL';
        if (preg_match('/^' . preg_quote($label, '/') . '$/m', $sql) === 1) {
            $base = 'SQL_' . strtoupper(substr(sha1($sql), 0, 12));
            $label = $base;
            $i = 0;
            while (preg_match('/^' . preg_quote($label, '/') . '$/m', $sql) === 1) {
                $i++;
                $label = $base . '_' . $i;
            }
        }

        return "<<<'{$label}'\n{$sql}\n{$label}";
    }

    public function renderClientCall(string $kind, string $bind, bool $stream = false): string
    {
        if ($stream && $kind !== StatementIr::KIND_SELECT) {
            throw new \RuntimeException('Streaming is supported only for select statements');
        }
        $method = match ($kind) {
            StatementIr::KIND_SELECT => $stream ? 'selectStream' : 'select',
            StatementIr::KIND_INSERT => 'insert',
            StatementIr::KIND_UPDATE => 'update',
            StatementIr::KIND_DELETE => 'delete',
            default => throw new \RuntimeException("Unsupported statement kind: {$kind}"),
        };

        if ($bind === 'null') {
            return "return \$client->{$method}(\$sql);";
        }
        return "return \$client->{$method}(\$sql, {$bind});";
    }

    public function renderArrayLiteral(array $value, int $indent): string
    {
        return $this->exportArrayLiteral($value, $indent);
    }

    private function exportArrayLiteral(array $value, int $indent): string
    {
        if ($value === []) {
            return '[]';
        }
        $pad = str_repeat(' ', $indent);
        $innerPad = str_repeat(' ', $indent + 4);
        $lines = ['['];
        foreach ($value as $key => $val) {
            $keyExpr = is_int($key) ? (string)$key : var_export((string)$key, true);
            if (is_array($val)) {
                $valExpr = $this->exportArrayLiteral($val, $indent + 4);
            } else {
                $valExpr = var_export($val, true);
            }
            $lines[] = $innerPad . $keyExpr . ' => ' . $valExpr . ',';
        }
        $lines[] = $pad . ']';
        return implode("\n", $lines);
    }

    /**
     * @param string[] $values
     */
    public function renderStringArray(array $values): string
    {
        $items = array_map(
            static fn(string $value): string => var_export($value, true),
            $values
        );
        return '[' . implode(', ', $items) . ']';
    }

    /**
     * @param string[] $columns
     */
    public function renderInlineKeyExpr(string $rowVar, array $columns, string $prefix): string
    {
        if ($columns === []) {
            return 'null';
        }
        $keys = array_map(
            static fn(string $column): string => var_export($prefix . $column, true),
            $columns
        );
        $checks = array_map(
            static fn(string $key): string => "isset({$rowVar}[{$key}]) && {$rowVar}[{$key}] !== '' && {$rowVar}[{$key}] !== 0",
            $keys
        );
        $parts = array_map(
            static fn(string $key): string => "(string){$rowVar}[{$key}]",
            $keys
        );
        $checkExpr = implode(' && ', $checks);
        $concatExpr = implode(" . '|' . ", $parts);
        return "({$checkExpr}) ? ({$concatExpr}) : null";
    }

    public function renderScalarCastExpr(string $valueExpr, string $type): string
    {
        return match ($type) {
            'int' => "(int)({$valueExpr})",
            'float' => "(float)({$valueExpr})",
            'string' => "(string)({$valueExpr})",
            'bool' => "(bool)({$valueExpr})",
            default => $valueExpr,
        };
    }

    public function renderReturnDecl(StatementIr $statement): string
    {
        $type = $statement->getReturnType();
        $allowsNull = $statement->returnAllowsNull();
        $decl = $this->formatReturnType($type, $allowsNull);
        return $decl !== '' ? ': ' . $decl : '';
    }

    public function formatReturnType(?string $type, bool $allowsNull): string
    {
        $type = $type ?? 'mixed';

        if ($type === 'self' || $type === 'static') {
            throw new \RuntimeException("Unsupported return type: {$type}");
        }

        if ($type === 'mixed' || $type === 'void' || $type === 'null') {
            return $type;
        }

        $isBuiltin = $this->isBuiltinType($type);
        $base = $isBuiltin ? $type : '\\' . ltrim($type, '\\');
        $nullable = $allowsNull && $type !== 'null';

        return $nullable ? '?' . $base : $base;
    }

    public function isBuiltinType(string $type): bool
    {
        return in_array($type, [
            'int',
            'float',
            'string',
            'bool',
            'array',
            'iterable',
            'mixed',
            'void',
            'object',
            'callable',
            'null',
        ], true);
    }

    public function renderReflectionReturnDecl(\ReflectionMethod $method): string
    {
        $type = $method->getReturnType();
        if ($type === null) {
            return '';
        }
        return ': ' . $this->formatReflectionType($type);
    }

    public function isVoidReturn(\ReflectionMethod $method): bool
    {
        $type = $method->getReturnType();
        return $type instanceof \ReflectionNamedType && $type->getName() === 'void';
    }

    public function renderReflectionParam(\ReflectionParameter $param): string
    {
        $parts = [];
        $type = $param->getType();
        if ($type !== null) {
            $parts[] = $this->formatReflectionType($type);
        }
        $byRef = $param->isPassedByReference() ? '&' : '';
        $variadic = $param->isVariadic() ? '...' : '';
        $code = implode(' ', $parts);
        if ($code !== '') {
            $code .= ' ';
        }
        $code .= $byRef . $variadic . '$' . $param->getName();

        if (!$param->isVariadic() && $param->isDefaultValueAvailable()) {
            $code .= ' = ' . $this->formatDefaultValue($param);
        }

        return $code;
    }

    private function formatDefaultValue(\ReflectionParameter $param): string
    {
        if ($param->isDefaultValueConstant()) {
            return $param->getDefaultValueConstantName();
        }
        return var_export($param->getDefaultValue(), true);
    }

    public function formatReflectionType(\ReflectionType $type): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            $base = $this->formatTypeName($name);
            if ($type->allowsNull() && $name !== 'mixed' && $name !== 'null') {
                return '?' . $base;
            }
            return $base;
        }

        if ($type instanceof \ReflectionUnionType) {
            $parts = [];
            foreach ($type->getTypes() as $t) {
                if ($t instanceof \ReflectionNamedType) {
                    $parts[] = $this->formatTypeName($t->getName());
                }
            }
            $parts = array_values(array_unique($parts));
            return implode('|', $parts);
        }

        if ($type instanceof \ReflectionIntersectionType) {
            $parts = [];
            foreach ($type->getTypes() as $t) {
                if ($t instanceof \ReflectionNamedType) {
                    $parts[] = $this->formatTypeName($t->getName());
                }
            }
            $parts = array_values(array_unique($parts));
            return implode('&', $parts);
        }

        throw new \RuntimeException('Unsupported reflection type');
    }

    private function formatTypeName(string $name): string
    {
        if (in_array($name, ['self', 'static', 'parent'], true)) {
            return $name;
        }
        if ($this->isBuiltinType($name)) {
            return $name;
        }
        return '\\' . ltrim($name, '\\');
    }

    public function renderReflectionSignature(\ReflectionMethod $method): string
    {
        $params = [];
        foreach ($method->getParameters() as $param) {
            $params[] = $this->renderReflectionParam($param);
        }
        return implode(', ', $params);
    }

    public function getInterfaceMethod(MapperIr $mapper, string $method): ?\ReflectionMethod
    {
        $interface = $mapper->getInterface();
        if ($interface === null) {
            return null;
        }
        if (!interface_exists($interface)) {
            throw new \RuntimeException("Interface not found: {$interface}");
        }
        if (!isset($this->interfaceMethodCache[$interface])) {
            $ref = new \ReflectionClass($interface);
            if (!$ref->isInterface()) {
                throw new \RuntimeException("Not an interface: {$interface}");
            }
            $map = [];
            foreach ($ref->getMethods() as $m) {
                $map[$m->getName()] = $m;
            }
            $this->interfaceMethodCache[$interface] = $map;
        }
        return $this->interfaceMethodCache[$interface][$method] ?? null;
    }
}
