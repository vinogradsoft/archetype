<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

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
            $short = $this->context->classShortName($embeddableMap->getType());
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
            $properties[] = "    private static ?\\Closure \$builderEmbeddable{$short} = null;";
            $properties[] = "    private static ?\\ReflectionClass \$refEmbeddable{$short} = null;";
            $methods[] = $this->renderEmbeddableRefMethod($embeddableMap, $short);
            $methods[] = $this->renderEmbeddableBuilderMethod($mapper, $embeddableMap, $short, $constructorProps);
            $methods[] = $this->renderEmbeddableBuildMethod($embeddableMap, $methodName, $short);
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
            if ($methods !== []) {
                $bodyWriter->blank();
                $bodyWriter->blank();
            }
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

        $discColumn = $resultMap->getDiscriminatorColumn() ?? '';
        $discExpr = "\$row[\$prefix . " . var_export($discColumn, true) . "] ?? null";
        $lines = [];
        $lines[] = "\$__disc = {$discExpr};";
        foreach ($resultMap->getDiscriminatorCases() as $value => $targetId) {
            $target = $mapper->getResultMap($targetId);
            if ($target === null) {
                throw new \RuntimeException("Unknown discriminator resultMap id: {$targetId}");
            }
            $targetMethod = $this->context->buildMethodName($target);
            $valueLiteral = var_export($value, true);
            $lines[] = "if (\$__disc === {$valueLiteral}) {";
            $lines[] = "    return \$this->{$targetMethod}(\$row, \$prefix);";
            $lines[] = "}";
        }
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

        $lines = [];
        foreach ($resultMap->getDiscriminatorCases() as $value => $targetId) {
            $target = $mapper->getResultMap($targetId);
            if ($target === null) {
                throw new \RuntimeException("Unknown discriminator resultMap id: {$targetId}");
            }
            $targetType = '\\' . ltrim($target->getType(), '\\');
            $targetHydrator = $this->context->hydrateMethodName($target);
            $lines[] = "if (\$obj instanceof {$targetType}) {";
            $lines[] = "    \$this->{$targetHydrator}(\$obj, \$row, \$prefix);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        if ($resultMap->getDiscriminatorDefault() === ResultMapIr::DISCRIMINATOR_DEFAULT_BASE) {
            $lines[] = "(\$this->hydrator{$short}())(\$obj, \$row, \$prefix);";
            $lines[] = "return;";
        } else {
            $lines[] = "throw new \\RuntimeException('Unsupported discriminator type for {$methodName}: ' . \$obj::class);";
        }
        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$type} \$obj, array \$row, string \$prefix = ''): void
    {
{$body}
    }
PHP;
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
        $lines = [];
        foreach ($resultMap->getFields() as $field) {
            $property = $field->getProperty();
            $valueVar = $this->fieldValueVar($property);
            $lines = array_merge($lines, $this->renderFieldValueLines($field, $valueVar));
        }
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($map === null) {
                continue;
            }
            $property = $embeddable->getProperty();
            $valueVar = $this->fieldValueVar($property);
            $method = $this->embeddableBuildMethodName($map);
            $prefixExpr = $this->renderEmbeddablePrefixExpr($embeddable->getColumnPrefix());
            $lines[] = "{$valueVar} = \$this->{$method}(\$row, {$prefixExpr});";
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
        $lines[] = 'return $obj;';
        if ($lines !== []) {
            $bodyWriter = new CodeWriter(4, 12);
            $bodyWriter->addLines($lines);
            $body = $bodyWriter->toString();
        } else {
            $body = '';
        }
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
        $lines = [];
        foreach ($resultMap->getFields() as $field) {
            $column = var_export($field->getColumn(), true);
            $property = $field->getProperty();
            $writeAccess = $this->resolveWriteAccess($mapper, $resultMap, $field);
            $setter = $writeAccess === 'setter'
                ? $this->context->setterName($property, $field->getSetter())
                : null;
            $lines[] = '            $key = $prefix . ' . $column . ';';
            $lines[] = '            if (!array_key_exists($key, $row)) {';
            $lines[] = '                throw new \\RuntimeException(\'Missing column: \' . $key);';
            $lines[] = "            }";
            $lines[] = '            $value = $row[$key];';
            $converter = $field->getConverter();
            $cast = $field->getCast();
            if ($converter !== null || $cast !== null) {
                $lines[] = '            if ($value !== null) {';
                if ($converter !== null) {
                    $converterExpr = var_export($converter, true);
                    $lines[] = '                $value = \\Archetype\\Codegen\\Runtime\\ResultMapHelper::convertValue('
                        . $converterExpr
                        . ', $value);';
                } elseif ($cast !== null) {
                    $castExpr = var_export($cast, true);
                    $lines[] = '                $value = \\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue($value, ' . $castExpr . ');';
                }
                $lines[] = '            }';
            }
            if ($setter !== null) {
                $lines[] = '            $obj->' . $setter . '($value);';
            } else {
                $lines[] = '            $obj->' . $property . ' = $value;';
            }
        }
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($map === null) {
                continue;
            }
            $property = $embeddable->getProperty();
            $method = $this->embeddableBuildMethodName($map);
            $prefixExpr = $this->renderEmbeddablePrefixExpr($embeddable->getColumnPrefix());
            $lines[] = '            $value = $this->' . $method . '($row, ' . $prefixExpr . ');';
            $writeAccess = $this->resolveEmbeddableWriteAccessForProperty($mapper, $resultMap);
            if ($writeAccess === 'setter') {
                $setter = $this->context->setterName($property, null);
                $lines[] = '            $obj->' . $setter . '($value);';
            } else {
                $lines[] = '            $obj->' . $property . ' = $value;';
            }
        }
        $body = $lines ? CodeWriter::fromLines($lines) : '';
        return <<<PHP
    private function hydrator{$short}(): \\Closure
    {
        return self::\$hydrator{$short} ??= \\Closure::bind(
            static function (object \$obj, array \$row, string \$prefix): void {
{$body}
            },
            null,
            {$type}::class
        );
    }
PHP;
    }

    private function renderEmbeddableBuildMethod(
        EmbeddableMapIr $map,
        string $methodName,
        string $short
    ): string {
        $type = '\\' . ltrim($map->getType(), '\\');
        return <<<PHP
    private function {$methodName}(array \$row, string \$prefix = ''): ?{$type}
    {
        return (\$this->builderEmbeddable{$short}())(\$row, \$prefix);
    }
PHP;
    }

    private function renderEmbeddableRefMethod(EmbeddableMapIr $map, string $short): string
    {
        $type = '\\' . ltrim($map->getType(), '\\');
        return <<<PHP
    private function refEmbeddable{$short}(): \\ReflectionClass
    {
        return self::\$refEmbeddable{$short} ??= new \\ReflectionClass({$type}::class);
    }
PHP;
    }

    /**
     * @param string[]|null $constructorProps
     */
    private function renderEmbeddableBuilderMethod(
        MapperIr $mapper,
        EmbeddableMapIr $map,
        string $short,
        ?array $constructorProps
    ): string {
        $type = '\\' . ltrim($map->getType(), '\\');
        $constructorPropSet = $constructorProps !== null ? array_fill_keys($constructorProps, true) : [];
        $lines = [];
        if ($map->isNullIfAll()) {
            $lines[] = '$__hasAny = false;';
        }
        if ($map->isNullIfAny()) {
            $lines[] = '$__hasNull = false;';
        }
        foreach ($map->getFields() as $field) {
            $property = $field->getProperty();
            $valueVar = $this->fieldValueVar($property);
            $lines = array_merge(
                $lines,
                $this->renderEmbeddableFieldValueLines($field, $valueVar, $map->isNullIfAll(), $map->isNullIfAny())
            );
        }
        if ($map->isNullIfAll()) {
            $lines[] = 'if (!$__hasAny) {';
            $lines[] = '    return null;';
            $lines[] = '}';
        }
        if ($map->isNullIfAny()) {
            $lines[] = 'if ($__hasNull) {';
            $lines[] = '    return null;';
            $lines[] = '}';
        }
        foreach ($map->getFields() as $field) {
            if (!$field->isRequired()) {
                continue;
            }
            $property = $field->getProperty();
            $valueVar = $this->fieldValueVar($property);
            $lines[] = "if ({$valueVar} === null) {";
            $lines[] = "    throw new \\RuntimeException('Missing required field: {$property}');";
            $lines[] = '}';
        }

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
            $lines[] = "\$ref = \$this->refEmbeddable{$short}();";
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
        $bodyWriter = new CodeWriter(4, 12);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();

        return <<<PHP
    private function builderEmbeddable{$short}(): \\Closure
    {
        return self::\$builderEmbeddable{$short} ??= static function (array \$row, string \$prefix): ?{$type} {
{$body}
        };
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
    private function renderFieldValueLines(FieldMapIr $field, string $valueVar): array
    {
        $column = var_export($field->getColumn(), true);
        $lines = [];
        $lines[] = '$key = $prefix . ' . $column . ';';
        $lines[] = 'if (!array_key_exists($key, $row)) {';
        $lines[] = '    throw new \\RuntimeException(\'Missing column: \' . $key);';
        $lines[] = '}';
        $lines[] = '$value = $row[$key];';
        $converter = $field->getConverter();
        $cast = $field->getCast();
        if ($converter !== null || $cast !== null) {
            $lines[] = 'if ($value !== null) {';
            if ($converter !== null) {
                $converterExpr = var_export($converter, true);
                $lines[] = '    $value = \\Archetype\\Codegen\\Runtime\\ResultMapHelper::convertValue('
                    . $converterExpr
                    . ', $value);';
            } elseif ($cast !== null) {
                $castExpr = var_export($cast, true);
                $lines[] = '    $value = \\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue($value, ' . $castExpr . ');';
            }
            $lines[] = '}';
        }
        $lines[] = $valueVar . ' = $value;';
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderEmbeddableFieldValueLines(
        FieldMapIr $field,
        string $valueVar,
        bool $trackAny,
        bool $trackNull
    ): array {
        $column = var_export($field->getColumn(), true);
        $lines = [];
        $lines[] = '$key = $prefix . ' . $column . ';';
        $lines[] = 'if (!array_key_exists($key, $row)) {';
        $lines[] = '    throw new \\RuntimeException(\'Missing column: \' . $key);';
        $lines[] = '}';
        $lines[] = '$value = $row[$key];';
        if ($trackAny) {
            $lines[] = 'if ($value !== null) {';
            $lines[] = '    $__hasAny = true;';
            $lines[] = '}';
        }
        if ($trackNull) {
            $lines[] = 'if ($value === null) {';
            $lines[] = '    $__hasNull = true;';
            $lines[] = '}';
        }
        $converter = $field->getConverter();
        $cast = $field->getCast();
        if ($converter !== null || $cast !== null) {
            $lines[] = 'if ($value !== null) {';
            if ($converter !== null) {
                $converterExpr = var_export($converter, true);
                $lines[] = '    $value = \\Archetype\\Codegen\\Runtime\\ResultMapHelper::convertValue('
                    . $converterExpr
                    . ', $value);';
            } elseif ($cast !== null) {
                $castExpr = var_export($cast, true);
                $lines[] = '    $value = \\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue($value, ' . $castExpr . ');';
            }
            $lines[] = '}';
        }
        $lines[] = $valueVar . ' = $value;';
        return $lines;
    }

    private function fieldValueVar(string $property): string
    {
        return '$val' . $this->context->studly($property);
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
