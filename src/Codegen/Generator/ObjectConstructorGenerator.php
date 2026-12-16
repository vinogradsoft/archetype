<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Mapper\MappedProperty;

final class ObjectConstructorGenerator
{

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates
    )
    {
    }

    public function render(MapperIr $mapper, string $objectConstructorClass): string
    {
        $namespace = $this->context->namespaceOf($objectConstructorClass);
        $class = $this->context->classNameOf($objectConstructorClass);

        $properties = [];
        $methods = [];
        $methodNames = [];

        foreach ($mapper->getEmbeddableMaps() as $embeddableMap) {
            $methodName = $this->embeddableBuildMethodName($embeddableMap);
            if (isset($methodNames[$methodName])) {
                throw new \RuntimeException("Duplicate object constructor method: {$methodName}");
            }
            $methodNames[$methodName] = true;
            $constructorMode = $this->resolveEmbeddableConstructorMode($mapper, $embeddableMap);
            $constructorProps = null;
            if ($constructorMode === 'auto') {
                $constructorProps = $this->buildAutoConstructorParamsEmbeddable($embeddableMap);
            } elseif ($constructorMode === 'explicit') {
                $constructorProps = $this->buildExplicitConstructorParamsEmbeddable($embeddableMap);
            }
            $methods[] = $this->renderEmbeddableBuildMethod($mapper, $embeddableMap, $methodName, $constructorProps);
        }

        foreach ($mapper->getResultMaps() as $resultMap) {
            $methodName = $this->context->buildMethodName($resultMap);
            if (isset($methodNames[$methodName])) {
                throw new \RuntimeException("Duplicate object constructor method: {$methodName}");
            }
            $methodNames[$methodName] = true;
            $short = $this->context->classShortName($resultMap->getType());
            $constructorMode = $this->resolveConstructorMode($mapper, $resultMap);
            $constructorProps = null;
            if ($constructorMode === 'auto') {
                $constructorProps = $this->buildAutoConstructorParams($resultMap);
            } elseif ($constructorMode === 'explicit') {
                $constructorProps = $this->buildExplicitConstructorParams($resultMap);
            }
            if ($constructorProps !== null) {
                $properties[] = "    private static ?\\Closure \$builder{$short} = null;";
            } else {
                $properties[] = "    private static ?\\ReflectionClass \$ref{$short} = null;";
            }
            $properties[] = "    private static ?\\Closure \$hydrator{$short} = null;";
            if ($constructorProps === null) {
                $methods[] = $this->renderObjectConstructorRefMethod($resultMap, $short);
            } else {
                $methods[] = $this->renderObjectConstructorBuilderMethod($mapper, $resultMap, $short, $constructorProps);
            }
            $methods[] = $this->renderObjectConstructorHydratorMethod($mapper, $resultMap, $short);
            $methods[] = $this->renderObjectConstructorMethod($mapper, $resultMap, $methodName, $short, $constructorProps !== null);
            $methods[] = $this->renderObjectConstructorHydrateMethod($mapper, $resultMap, $short);
        }

        $bodyWriter = new CodeWriter();
        if ($properties !== []) {
            $bodyWriter->addLines($properties);
            $bodyWriter->blank();
            $bodyWriter->blank();
        }
        $hasMethod = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasMethod ? 2 : 0);
            $hasMethod = true;
        }
        $body = $bodyWriter->toString();

        return $this->templates->render('object_constructor.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'body' => $body,
        ]);
    }

    private function renderObjectConstructorMethod(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $methodName,
        string $short,
        bool $useBuilder
    ): string {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        if (!$resultMap->hasDiscriminator()) {
            if ($useBuilder) {
                return <<<PHP
    public function {$methodName}(array \$row, string \$prefix = ''): {$type}
    {
        return (\$this->builder{$short}())(\$row, \$prefix);
    }
PHP;
            }
            return <<<PHP
    public function {$methodName}(array \$row, string \$prefix = ''): {$type}
    {
        \$ref = \$this->ref{$short}();
        \$obj = \$ref->newInstanceWithoutConstructor();
        (\$this->hydrator{$short}())(\$obj, \$row, \$prefix);
        return \$obj;
    }
PHP;
        }

        $lines = $this->renderDiscriminatorCases($mapper, $resultMap, hydrate: false);
        if ($resultMap->getDiscriminatorDefault() === ResultMapIr::DISCRIMINATOR_DEFAULT_BASE) {
            if ($useBuilder) {
                $lines[] = "return (\$this->builder{$short}())(\$row, \$prefix);";
            } else {
                $lines[] = "\$ref = \$this->ref{$short}();";
                $lines[] = "\$obj = \$ref->newInstanceWithoutConstructor();";
                $lines[] = "(\$this->hydrator{$short}())(\$obj, \$row, \$prefix);";
                $lines[] = "return \$obj;";
            }
        } else {
            $lines[] = "throw new \\RuntimeException('Unknown discriminator value for {$methodName}: ' . (string)\$__disc);";
        }
        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}(array \$row, string \$prefix = ''): {$type}
    {
{$body}
    }
PHP;
    }

    private function renderObjectConstructorHydrateMethod(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $short
    ): string {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        $methodName = $this->context->hydrateMethodName($resultMap);
        if (!$resultMap->hasDiscriminator()) {
            return <<<PHP
    public function {$methodName}({$type} \$obj, array \$row, string \$prefix = ''): void
    {
        (\$this->hydrator{$short}())(\$obj, \$row, \$prefix);
    }
PHP;
        }

        $lines = $this->renderDiscriminatorCases($mapper, $resultMap, hydrate: true);
        if ($resultMap->getDiscriminatorDefault() === ResultMapIr::DISCRIMINATOR_DEFAULT_BASE) {
            $lines[] = "if (\$obj::class !== {$type}::class) {";
            $lines[] = "    throw new \\LogicException('Cannot change the discriminator type of ' . \$obj::class);";
            $lines[] = "}";
            $lines[] = "(\$this->hydrator{$short}())(\$obj, \$row, \$prefix);";
        } else {
            $lines[] = "throw new \\RuntimeException('Unknown discriminator value for {$methodName}: ' . (string)\$__disc);";
        }
        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$type} \$obj, array \$row, string \$prefix = ''): void
    {
{$body}
    }
PHP;
    }

    /** @return list<string> */
    private function renderDiscriminatorCases(MapperIr $mapper, ResultMapIr $map, bool $hydrate): array
    {
        $column = var_export($map->getDiscriminatorColumn(), true);
        $lines = [
            "\$__discKey = \$prefix . {$column};",
            'if (!array_key_exists($__discKey, $row)) {',
            "    throw new \\RuntimeException('Missing column: ' . \$__discKey);",
            '}',
            '$__disc = $row[$__discKey];',
        ];
        foreach ($map->getDiscriminatorCases() as $value => $targetId) {
            $target = $mapper->getResultMap($targetId)
                ?? throw new \LogicException("Unknown discriminator resultMap id: {$targetId}");
            // PHP converts canonical decimal array keys to integers, PDO may return either form.
            $condition = '$__disc === ' . var_export((string)$value, true);
            if (is_int($value)) {
                $condition .= ' || $__disc === ' . var_export($value, true);
            }
            $lines[] = "if ({$condition}) {";
            if ($hydrate) {
                $type = '\\' . ltrim($target->getType(), '\\');
                $method = $this->context->hydrateMethodName($target);
                $lines[] = "    if (\$obj::class !== {$type}::class) {";
                $lines[] = "        throw new \\LogicException('Cannot change the discriminator type of ' . \$obj::class);";
                $lines[] = "    }";
                $lines[] = "    \$this->{$method}(\$obj, \$row, \$prefix);";
                $lines[] = "    return;";
            } else {
                $method = $this->context->buildMethodName($target);
                $lines[] = "    return \$this->{$method}(\$row, \$prefix);";
            }
            $lines[] = "}";
        }
        return $lines;
    }

    private function renderObjectConstructorRefMethod(ResultMapIr $resultMap, string $short): string
    {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        return <<<PHP
    private function ref{$short}(): \\ReflectionClass
    {
        return self::\$ref{$short} ??= new \\ReflectionClass({$type}::class);
    }
PHP;
    }

    /**
     * @param string[] $constructorProps
     */
    private function renderObjectConstructorBuilderMethod(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $short,
        array $constructorProps
    ): string {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        $constructorPropSet = array_fill_keys($constructorProps, true);
        $lines = $this->renderFieldValues($resultMap);
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($map === null) {
                continue;
            }
            $property = $embeddable->getProperty();
            $valueVar = $this->fieldValueVar($property);
            $method = $this->embeddableBuildMethodName($map);
            $prefixExpr = $this->renderEmbeddablePrefixExpr($embeddable->getColumnPrefix());
            $lines[] = "{$valueVar} = self::{$method}(\$row, {$prefixExpr});";
        }
        $args = [];
        foreach ($constructorProps as $property) {
            $args[] = $this->fieldValueVar($property);
        }
        $argsExpr = implode(', ', $args);
        $lines[] = "\$obj = new {$type}({$argsExpr});";
        foreach ($resultMap->getFields() as $field) {
            $property = $field->getProperty();
            if (isset($constructorPropSet[$property])) {
                continue;
            }
            $writeAccess = $this->resolveWriteAccess($mapper, $resultMap, $field);
            $valueVar = $this->fieldValueVar($property);
            if ($writeAccess === 'setter') {
                $setter = $this->context->setterName($property, $field->getSetter());
                $lines[] = "\$obj->{$setter}({$valueVar});";
            } else {
                $propExpr = var_export($property, true);
                $lines[] = "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, {$propExpr}, {$valueVar});";
            }
        }
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $property = $embeddable->getProperty();
            if (isset($constructorPropSet[$property])) {
                continue;
            }
            $writeAccess = $this->resolveEmbeddableWriteAccessForProperty($mapper, $resultMap);
            $valueVar = $this->fieldValueVar($property);
            if ($writeAccess === 'setter') {
                $setter = $this->context->setterName($property, null);
                $lines[] = "\$obj->{$setter}({$valueVar});";
            } else {
                $propExpr = var_export($property, true);
                $lines[] = "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, {$propExpr}, {$valueVar});";
            }
        }
        array_push($lines, ...$this->renderAssignedIds($mapper, $resultMap, $constructorPropSet));
        $lines[] = 'return $obj;';
        $bodyWriter = new CodeWriter(4, 12);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();
        return <<<PHP
    private function builder{$short}(): \\Closure
    {
        return self::\$builder{$short} ??= static function (array \$row, string \$prefix): {$type} {
{$body}
        };
    }
PHP;
    }

    private function renderObjectConstructorHydratorMethod(MapperIr $mapper, ResultMapIr $resultMap, string $short): string
    {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        $reads = $this->renderFieldValues($resultMap);
        $fields = [];
        foreach ($resultMap->getFields() as $field) {
            $property = $field->getProperty();
            $setter = $this->resolveWriteAccess($mapper, $resultMap, $field) === 'setter'
                ? $this->context->setterName($property, $field->getSetter())
                : null;
            $fields[] = [$property, $setter];
        }
        $builders = [];
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($map === null) {
                continue;
            }
            $property = $embeddable->getProperty();
            $method = $this->embeddableBuildMethodName($map);
            $prefixExpr = $this->renderEmbeddablePrefixExpr($embeddable->getColumnPrefix());
            $builders[$method] = '$' . $method;
            $setter = $this->resolveEmbeddableWriteAccessForProperty($mapper, $resultMap) === 'setter'
                ? $this->context->setterName($property, null)
                : null;
            $reads[] = $this->fieldValueVar($property) . ' = $' . $method . '($row, ' . $prefixExpr . ');';
            $fields[] = [$property, $setter];
        }

        // A late conversion or readonly conflict must not leave a partially refreshed object.
        $readonly = [];
        $assignments = [];
        $class = class_exists($type) ? new \ReflectionClass($type) : null;
        foreach ($fields as [$property, $setter]) {
            $value = $this->fieldValueVar($property);
            $prop = $class === null ? null : MappedProperty::find($class, $property);
            $owner = $prop?->getDeclaringClass()->getName();
            $privateParent = $owner !== $class?->getName() && ($prop?->isPrivate() || $prop?->isPrivateSet());
            $assign = match (true) {
                $setter !== null => "\$obj->{$setter}({$value});",
                $privateParent => "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, '{$property}', {$value});",
                default => "\$obj->{$property} = {$value};",
            };
            if (!$prop?->isReadOnly()) {
                $assignments[] = $assign;
                continue;
            }
            $reads[] = "static \$slot_{$property} = new \\ReflectionProperty(\\{$owner}::class, '{$property}');";
            $reads[] = "\$initialized_{$property} = \$slot_{$property}->isInitialized(\$obj);";
            $reads[] = "if (\$initialized_{$property} && \$slot_{$property}->getValue(\$obj) !== {$value}) {";
            $reads[] = "    throw new \\LogicException('Cannot refresh readonly property ' . \$obj::class . '::\${$property}');";
            $reads[] = "}";
            $readonly[] = "if (!\$initialized_{$property}) {";
            $readonly[] = "    {$assign}";
            $readonly[] = "}";
        }
        $writer = new CodeWriter(baseIndent: 12);
        $writer->addLines($reads);
        $writer->addLines($readonly);
        $writer->addLines($assignments);
        $writer->addLines($this->renderAssignedIds($mapper, $resultMap));
        $body = $writer->toString();
        $setup = '';
        $use = '';
        $assignment = '??=';
        if ($builders !== []) {
            // Binding changes the closure's class scope to the entity. Capture private builders first.
            $setup = "        if (self::\$hydrator{$short} !== null) {\n            return self::\$hydrator{$short};\n        }\n";
            foreach ($builders as $method => $variable) {
                $setup .= "        {$variable} = self::{$method}(...);\n";
            }
            $use = ' use (' . implode(', ', $builders) . ')';
            $assignment = '=';
        }
        return <<<PHP
    private function hydrator{$short}(): \\Closure
    {
{$setup}        return self::\$hydrator{$short} {$assignment} \\Closure::bind(
            static function (object \$obj, array \$row, string \$prefix){$use}: void {
{$body}
            },
            null,
            {$type}::class
        );
    }
PHP;
    }

    /**
     * @param string[]|null $constructorProps
     */
    private function renderEmbeddableBuildMethod(
        MapperIr $mapper,
        EmbeddableMapIr $map,
        string $methodName,
        ?array $constructorProps
    ): string {
        $type = '\\' . ltrim($map->getType(), '\\');
        $constructorPropSet = $constructorProps !== null ? array_fill_keys($constructorProps, true) : [];
        $lines = $this->renderFieldValues($map);

        if ($constructorProps !== null) {
            $args = [];
            foreach ($constructorProps as $property) {
                $args[] = $this->fieldValueVar($property);
            }
            $argsExpr = implode(', ', $args);
            $lines[] = "\$obj = new {$type}({$argsExpr});";
            foreach ($map->getFields() as $field) {
                $property = $field->getProperty();
                if (isset($constructorPropSet[$property])) {
                    continue;
                }
                $writeAccess = $this->resolveEmbeddableWriteAccess($mapper, $map, $field);
                $valueVar = $this->fieldValueVar($property);
                if ($writeAccess === 'setter') {
                    $setter = $this->context->setterName($property, $field->getSetter());
                    $lines[] = "\$obj->{$setter}({$valueVar});";
                } else {
                    $propExpr = var_export($property, true);
                    $lines[] = "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, {$propExpr}, {$valueVar});";
                }
            }
        } else {
            $lines[] = "static \$ref = new \\ReflectionClass({$type}::class);";
            $lines[] = "\$obj = \$ref->newInstanceWithoutConstructor();";
            foreach ($map->getFields() as $field) {
                $property = $field->getProperty();
                $writeAccess = $this->resolveEmbeddableWriteAccess($mapper, $map, $field);
                $valueVar = $this->fieldValueVar($property);
                if ($writeAccess === 'setter') {
                    $setter = $this->context->setterName($property, $field->getSetter());
                    $lines[] = "\$obj->{$setter}({$valueVar});";
                } else {
                    $propExpr = var_export($property, true);
                    $lines[] = "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, {$propExpr}, {$valueVar});";
                }
            }
        }
        $lines[] = 'return $obj;';
        $bodyWriter = new CodeWriter(4, 8);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();

        return <<<PHP
    private static function {$methodName}(array \$row, string \$prefix): ?{$type}
    {
{$body}
    }
PHP;
    }

    private function resolveWriteAccess(MapperIr $mapper, ResultMapIr $resultMap, FieldMapIr $field): ?string
    {
        $access = $field->getWriteAccess()
            ?? $resultMap->getWriteAccess()
            ?? $mapper->getWriteAccess();
        if ($access === 'mixed') {
            return null;
        }
        return $access;
    }

    private function resolveEmbeddableWriteAccess(MapperIr $mapper, EmbeddableMapIr $map, FieldMapIr $field): ?string
    {
        $access = $field->getWriteAccess()
            ?? $map->getWriteAccess()
            ?? $mapper->getWriteAccess();
        if ($access === 'mixed') {
            return null;
        }
        return $access;
    }

    private function resolveEmbeddableWriteAccessForProperty(MapperIr $mapper, ResultMapIr $resultMap): ?string
    {
        $access = $resultMap->getWriteAccess()
            ?? $mapper->getWriteAccess();
        if ($access === 'mixed') {
            return null;
        }
        return $access;
    }

    private function resolveConstructorMode(MapperIr $mapper, ResultMapIr $resultMap): ?string
    {
        $mode = $resultMap->getConstructorMode() ?? $mapper->getConstructorMode();
        if ($mode === 'none') {
            return null;
        }
        return $mode;
    }

    private function resolveEmbeddableConstructorMode(MapperIr $mapper, EmbeddableMapIr $map): ?string
    {
        $mode = $map->getConstructorMode() ?? $mapper->getConstructorMode();
        if ($mode === 'none') {
            return null;
        }
        return $mode;
    }

    /**
     * @return string[]
     */
    private function buildAutoConstructorParams(ResultMapIr $resultMap): array
    {
        $type = ltrim($resultMap->getType(), '\\');
        if (!class_exists($type)) {
            throw new \RuntimeException("Constructor mode requires existing class: {$type}");
        }
        $ref = new \ReflectionClass($type);
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            return [];
        }
        if (!$ctor->isPublic()) {
            throw new \RuntimeException("Constructor is not public for {$type}");
        }
        $fieldSet = [];
        foreach ($resultMap->getFields() as $field) {
            $fieldSet[$field->getProperty()] = true;
        }
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $fieldSet[$embeddable->getProperty()] = true;
        }
        $params = [];
        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            if (!isset($fieldSet[$name])) {
                throw new \RuntimeException("Constructor param '{$name}' not found in resultMap '{$resultMap->getId()}'");
            }
            $params[] = $name;
        }
        return $params;
    }

    /**
     * @return string[]
     */
    private function buildAutoConstructorParamsEmbeddable(EmbeddableMapIr $map): array
    {
        $type = ltrim($map->getType(), '\\');
        if (!class_exists($type)) {
            throw new \RuntimeException("Constructor mode requires existing class: {$type}");
        }
        $ref = new \ReflectionClass($type);
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            return [];
        }
        if (!$ctor->isPublic()) {
            throw new \RuntimeException("Constructor is not public for {$type}");
        }
        $fieldSet = [];
        foreach ($map->getFields() as $field) {
            $fieldSet[$field->getProperty()] = true;
        }
        $params = [];
        foreach ($ctor->getParameters() as $param) {
            $name = $param->getName();
            if (!isset($fieldSet[$name])) {
                throw new \RuntimeException("Constructor param '{$name}' not found in embeddableMap '{$map->getId()}'");
            }
            $params[] = $name;
        }
        return $params;
    }

    /**
     * @return string[]
     */
    private function buildExplicitConstructorParams(ResultMapIr $resultMap): array
    {
        $args = $resultMap->getConstructorArgs();
        if ($args === []) {
            throw new \RuntimeException("Constructor explicit requires args for resultMap '{$resultMap->getId()}'");
        }
        $type = ltrim($resultMap->getType(), '\\');
        if (!class_exists($type)) {
            throw new \RuntimeException("Constructor mode requires existing class: {$type}");
        }
        $ref = new \ReflectionClass($type);
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            throw new \RuntimeException("Constructor not found for {$type}");
        }
        if (!$ctor->isPublic()) {
            throw new \RuntimeException("Constructor is not public for {$type}");
        }
        $params = $ctor->getParameters();
        if (count($args) > count($params)) {
            throw new \RuntimeException("Constructor args exceed parameter count for {$type}");
        }
        foreach ($params as $idx => $param) {
            if ($idx < count($args)) {
                continue;
            }
            if ($param->isOptional()) {
                continue;
            }
            throw new \RuntimeException("Constructor args missing for {$type} (parameter '{$param->getName()}')");
        }
        return $args;
    }

    /**
     * @return string[]
     */
    private function buildExplicitConstructorParamsEmbeddable(EmbeddableMapIr $map): array
    {
        $args = $map->getConstructorArgs();
        if ($args === []) {
            throw new \RuntimeException("Constructor explicit requires args for embeddableMap '{$map->getId()}'");
        }
        $type = ltrim($map->getType(), '\\');
        if (!class_exists($type)) {
            throw new \RuntimeException("Constructor mode requires existing class: {$type}");
        }
        $ref = new \ReflectionClass($type);
        $ctor = $ref->getConstructor();
        if ($ctor === null) {
            throw new \RuntimeException("Constructor not found for {$type}");
        }
        if (!$ctor->isPublic()) {
            throw new \RuntimeException("Constructor is not public for {$type}");
        }
        $params = $ctor->getParameters();
        if (count($args) > count($params)) {
            throw new \RuntimeException("Constructor args exceed parameter count for {$type}");
        }
        foreach ($params as $idx => $param) {
            if ($idx < count($args)) {
                continue;
            }
            if ($param->isOptional()) {
                continue;
            }
            throw new \RuntimeException("Constructor args missing for {$type} (parameter '{$param->getName()}')");
        }
        return $args;
    }

    /**
     * @return string[]
     */
    private function renderFieldValues(ResultMapIr|EmbeddableMapIr $map): array
    {
        $reads = $conversions = $nulls = [];
        foreach ($map->getFields() as $field) {
            $property = $field->getProperty();
            $value = $this->fieldValueVar($property);
            $column = var_export($field->getColumn(), true);
            $reads[] = "\$key = \$prefix . {$column};";
            $reads[] = 'if (!array_key_exists($key, $row)) {';
            $reads[] = '    throw new \\RuntimeException(\'Missing column: \' . $key);';
            $reads[] = '}';
            $reads[] = "{$value} = \$row[\$key];";
            $nulls[] = "{$value} === null";

            $converter = $field->getConverter();
            $cast = $field->getCast();
            if ($converter !== null || $cast !== null) {
                $call = $converter !== null
                    ? 'convertValue(' . var_export($converter, true) . ", {$value})"
                    : 'castValue(' . $value . ', ' . var_export($cast, true) . ')';
                $conversions[] = "if ({$value} !== null) {";
                $id = $field->getKind() === FieldMapIr::KIND_ID;
                if ($id) {
                    $conversions[] = "    \$rawId = {$value};";
                }
                $conversions[] = "    {$value} = \\Archetype\\Codegen\\Runtime\\ResultMapHelper::{$call};";
                if ($id) {
                    foreach ($this->context->renderIdentityCheck('$rawId', $value, $property, conversion: true) as $line) {
                        $conversions[] = '    ' . $line;
                    }
                }
                $conversions[] = '}';
            }
            if ($field->isRequired()) {
                $conversions[] = "if ({$value} === null) {";
                $conversions[] = "    throw new \\RuntimeException('Missing required field: {$property}');";
                $conversions[] = '}';
            }
        }
        // The NULL policy describes the original row, before any application converter runs.
        if ($map instanceof EmbeddableMapIr && ($map->isNullIfAll() || $map->isNullIfAny()) && $nulls !== []) {
            $reads[] = 'if (' . implode($map->isNullIfAll() ? ' && ' : ' || ', $nulls) . ') {';
            $reads[] = '    return null;';
            $reads[] = '}';
        }
        return [...$reads, ...$conversions];
    }

    /**
     * Plain property writes preserve the converted value. Custom accessors and
     * constructors must agree with the key used to index the incoming row.
     *
     * @param array<string, true> $constructor
     * @return string[]
     */
    private function renderAssignedIds(MapperIr $mapper, ResultMapIr $map, array $constructor = []): array
    {
        $lines = [];
        foreach ($map->getIdProperties() as $property) {
            $field = $map->findField($property) ?? throw new \LogicException("Missing id field '{$property}'");
            $read = $field->getReadAccess() ?? $map->getReadAccess() ?? $mapper->getReadAccess();
            if (!isset($constructor[$property]) && $read !== 'getter'
                && $this->resolveWriteAccess($mapper, $map, $field) !== 'setter'
                && !(class_exists($map->getType()) && MappedProperty::find(new \ReflectionClass($map->getType()), $property)?->hasHooks())) {
                continue;
            }
            $value = $this->fieldValueVar($property);
            $actual = $this->context->renderMappedRead($mapper, $map, '$obj', $property);
            array_push($lines, ...$this->context->renderIdentityCheck($value, $actual, $property));
        }
        return $lines;
    }

    private function fieldValueVar(string $property): string
    {
        return '$val_' . $property;
    }

    private function embeddableBuildMethodName(EmbeddableMapIr $map): string
    {
        $short = $this->context->classShortName($map->getType());
        return 'buildEmbeddableFor' . $short;
    }

    private function renderEmbeddablePrefixExpr(?string $prefix): string
    {
        if ($prefix === null || $prefix === '') {
            return '$prefix';
        }
        return '$prefix . ' . var_export($prefix, true);
    }
}
