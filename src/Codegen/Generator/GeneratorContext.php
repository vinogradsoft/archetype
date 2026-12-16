<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\InsertKeyPlanner;
use Archetype\Codegen\Generator\Planner\MappedReadPlanner;
use Archetype\Codegen\Ir\EmbeddableMapIr;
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
        if (strcasecmp($interfaceShort, $repoShort) === 0) {
            $repoShort .= 'Impl';
        }
        $namespace = $mapper->getNamespace();
        return $namespace . '\\' . $repoShort;
    }

    /**
     * Include implicit policy keys before allocating names for dotted paths.
     * @return list<string>
     */
    public function sqlPlaceholders(StatementIr $statement): array
    {
        $params = $statement->getParamNames();
        $tenant = $statement->getTenantParam();
        if ($tenant !== null) {
            $params[] = $tenant;
        }
        return array_values(array_unique([...$params, ...$statement->getAuditBindParams()]));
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

    public function relationHydrator(string $id): string
    {
        return 'hydrate' . ucfirst($id) . 'Result';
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
        // PHP also accepts indented labels and labels followed by punctuation.
        // Keep the delimiter out of the body without duplicating the PHP lexer.
        $label = 'SQL';
        if (str_contains($sql, $label)) {
            $label .= '_' . strtoupper(substr(sha1($sql), 0, 12));
            while (str_contains($sql, $label)) {
                $label .= '_';
            }
        }

        // A final CR would otherwise be swallowed together with the closing LF.
        $end = str_ends_with($sql, "\r") ? "\r\n" : "\n";
        return "<<<'{$label}'\n{$sql}{$end}{$label}";
    }

    /** @param array<array-key, mixed> $value */
    public function renderArrayLiteral(array $value, int $indent): string
    {
        return $this->exportArrayLiteral($value, $indent);
    }

    /** @param array<array-key, mixed> $value */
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

    public function renderMappedRead(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr $map,
        string $object,
        string $property,
        bool $typeKnown = true
    ): string {
        $plan = MappedReadPlanner::plan($mapper, $map, $property, $typeKnown);
        return match ($plan['access']) {
            'getter' => $object . '->' . $this->getterName($property, $plan['getter']) . '()',
            'property' => "({$object}->{$property} ?? null)",
            'reflection' => $this->renderReflectionReadExpr($object, $property),
        };
    }

    public function renderReflectionReadExpr(string $object, string $property): string
    {
        return '\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey('
            . $object . ', ' . var_export($property, true) . ')';
    }

    /**
     * A returned row assigns its own fields during hydration. Scalar inserts
     * also need the assignment itself, using the mapper's key access policy.
     *
     * @return list<string>
     */
    public function renderKeyAssignment(
        MapperIr $mapper,
        StatementIr $statement,
        ?string $type,
        string $object,
        string $property,
        ?string $value,
        ?ResultMapIr $map = null
    ): array {
        if ($type === null) {
            throw new \RuntimeException("Missing key target type for {$statement->getId()}");
        }
        $map ??= $mapper->findResultMapByType($type);
        $plan = InsertKeyPlanner::plan($this, $mapper, $map, $type, $property, $value === null);
        $setter = $plan['setter'];
        $client = var_export($statement->getClient(), true);
        $name = var_export($property, true);
        $helper = '\\Archetype\\Codegen\\Runtime\\MapperHelper';
        $args = "\$this->dataAccess->transactionExecutor({$client}), {$object}, {$name}";
        if ($plan['rollbackGetter'] !== null) {
            $args .= ', ' . var_export($plan['rollbackGetter'], true) . ', ' . var_export($setter, true);
        }
        $lines = ["{$helper}::trackKey({$args});"];
        if ($value !== null) {
            $lines[] = $setter !== null
                ? "{$object}->{$setter}({$value});"
                : "{$helper}::assignKey({$object}, {$name}, {$value});";
            if ($plan['verify']) {
                $actual = match (true) {
                    $plan['rollbackGetter'] !== null => "{$object}->{$plan['rollbackGetter']}()",
                    $map !== null => $this->renderMappedRead($mapper, $map, $object, $property),
                    default => $this->renderReflectionReadExpr($object, $property),
                };
                array_push($lines, ...$this->renderIdentityCheck($value, $actual, $property));
            }
        }
        return $lines;
    }

    /** @return list<string> */
    public function renderIdentityCheck(string $source, string $result, string $property, bool $conversion = false): array
    {
        // Conversions use locals. A mapped getter, by contrast, must only run once.
        $guard = $conversion ? "{$result} !== {$source} && !is_object({$result}) && " : "!is_object({$source}) && ";
        $key = '\\Archetype\\Mapper\\IdentityKey::encode';
        $action = $conversion ? 'Conversion' : 'Assignment';
        return [
            "if ({$guard}{$key}({$result}) !== {$key}({$source})) {",
            "    throw new \\UnexpectedValueException('{$action} changes identity for {$property}');",
            '}',
        ];
    }

    /** @return list<string> */
    public function renderIdentityKeyLines(MapperIr $mapper, ResultMapIr $map, string $entity): array
    {
        $lines = [];
        $parts = [];
        foreach ($map->getIdProperties() as $index => $property) {
            $var = '$__keyPart' . $index;
            $lines[] = $var . ' = ' . $this->renderMappedRead($mapper, $map, $entity, $property) . ';';
            $parts[] = $var;
        }
        if ($parts !== []) {
            $lines[] = '$__key = ' . $this->renderKeyExpr($parts) . ';';
        }
        return $lines;
    }

    /**
     * @param string[] $columns
     */
    public function renderInlineKeyExpr(string $rowVar, array $columns, string $prefix): string
    {
        $parts = [];
        foreach ($columns as $column) {
            $name = var_export($prefix . $column, true);
            $part = "{$rowVar}[{$name}]";
            $error = var_export('Missing column: ' . $prefix . $column, true);
            // Only check for a missing alias when the fast path has no usable key.
            $absent = "(array_key_exists({$name}, {$rowVar}) ? null : throw new \\RuntimeException({$error}))";
            if (count($columns) === 1) {
                return $this->renderScalarKey($part, "isset({$part})", $absent);
            }
            $parts[] = "{$part} ?? {$absent}";
        }
        return $this->renderKeyExpr($parts);
    }

    /** @param list<string> $parts PHP expressions in ID column order. */
    public function renderKeyExpr(array $parts): string
    {
        if ($parts === []) {
            return 'null';
        }
        if (count($parts) === 1) {
            $part = $parts[0];
            return $this->renderScalarKey($part, "{$part} !== null", 'null');
        }
        return '\\Archetype\\Mapper\\IdentityKey::encode([' . implode(', ', $parts) . '])';
    }

    private function renderScalarKey(string $part, string $present, string $absent): string
    {
        return "({$present} && {$part} !== '' && {$part} !== 0) ? ((string){$part}) : {$absent}";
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
        $type = $method->getReturnType() ?? $method->getTentativeReturnType();
        if ($type === null) {
            return '';
        }
        return ': ' . $this->formatReflectionType($type, $method->getDeclaringClass());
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
            $parts[] = $this->formatReflectionType($type, $param->getDeclaringClass());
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
        $scope = $param->getDeclaringClass();
        $constant = $param->getDefaultValueConstantName();
        if ($constant !== null) {
            if (str_contains($constant, '::')) {
                [$class, $member] = explode('::', $constant, 2);
                $class = $this->resolveClassName($class, $scope);
                $ref = new \ReflectionClassConstant($class, $member);
                if ($ref->isPrivate()) {
                    throw new \RuntimeException("Cannot reference private default constant {$class}::{$member} in generated code");
                }
                return '\\' . $class . '::' . $member;
            }
            if (defined($constant)) {
                return '\\' . $constant;
            }
        }

        $value = $param->getDefaultValue();
        if ($constant !== null) {
            // PHP resolved the default from the global namespace, e.g. PHP_INT_MAX.
            return '\\' . $this->classShortName($constant);
        }
        $this->validateDefaultValue($value, $param);
        return var_export($value, true);
    }

    private function validateDefaultValue(mixed $value, \ReflectionParameter $param): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->validateDefaultValue($item, $param);
            }
        } elseif (is_object($value) && !$value instanceof \UnitEnum) {
            $owner = $param->getDeclaringClass()?->getName() ?? '';
            $method = $param->getDeclaringFunction()->getName();
            throw new \RuntimeException("Unsupported object default for {$owner}::{$method}(\${$param->getName()})");
        }
    }

    /** @param \ReflectionClass<object>|null $scope */
    private function resolveClassName(string $name, ?\ReflectionClass $scope): string
    {
        if ($scope !== null && strtolower($name) === 'self') {
            return $scope->getName();
        }
        if ($scope !== null && strtolower($name) === 'parent' && ($parent = $scope->getParentClass())) {
            return $parent->getName();
        }
        return ltrim($name, '\\');
    }

    /** @param \ReflectionClass<object>|null $scope */
    private function formatReflectionType(\ReflectionType $type, ?\ReflectionClass $scope): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $this->resolveClassName($type->getName(), $scope);
            $base = $type->isBuiltin() || $name === 'static' ? $name : '\\' . $name;
            return $type->allowsNull() && $name !== 'mixed' && $name !== 'null' ? '?' . $base : $base;
        }

        if ($type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType) {
            $parts = [];
            foreach ($type->getTypes() as $member) {
                $part = $this->formatReflectionType($member, $scope);
                $parts[] = $member instanceof \ReflectionIntersectionType ? "({$part})" : $part;
            }
            return implode($type instanceof \ReflectionUnionType ? '|' : '&', $parts);
        }

        throw new \RuntimeException('Unsupported reflection type');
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
