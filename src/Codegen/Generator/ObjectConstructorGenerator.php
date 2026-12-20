<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Renderer\MappedStateRenderer;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Php\ResultMapMethods;
use Archetype\Codegen\Planning\HydrationPlan;
use Archetype\Codegen\Planning\MapperObjectPlan;

final class ObjectConstructorGenerator
{

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes,
        private readonly MappedStateRenderer $access,
    ) {}

    public function render(MapperIr $mapper, MapperObjectPlan $objects, string $objectConstructorClass): string
    {
        $namespace = GeneratedNames::namespaceOf($objectConstructorClass);
        $class = GeneratedNames::shortClass($objectConstructorClass);

        $properties = [];
        $methods = [];

        foreach ($mapper->getEmbeddableMaps() as $map) {
            $methods[] = $this->renderEmbeddableBuildMethod($map, $objects->forMap($map));
        }

        foreach ($mapper->getResultMaps() as $resultMap) {
            $names = $this->context->methods($resultMap);
            $plan = $objects->forMap($resultMap);
            if ($plan->constructor !== null) {
                $properties[] = "    private static ?\\Closure \${$names->builder} = null;";
            } else {
                $properties[] = "    private static ?\\ReflectionClass \${$names->ref} = null;";
            }
            $properties[] = "    private static ?\\Closure \${$names->hydrator} = null;";
            if ($plan->constructor === null) {
                $methods[] = $this->renderObjectConstructorRefMethod($resultMap, $names);
            } else {
                $methods[] = $this->renderObjectConstructorBuilderMethod($mapper, $resultMap, $names, $plan);
            }
            $methods[] = $this->renderObjectConstructorHydratorMethod($mapper, $resultMap, $names, $plan);
            $methods[] = $this->renderObjectConstructorMethod($mapper, $resultMap, $names, $plan->constructor !== null);
            $methods[] = $this->renderObjectConstructorHydrateMethod($mapper, $resultMap, $names);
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

        return $this->classes->render($namespace, $class, $body);
    }

    private function renderObjectConstructorMethod(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ResultMapMethods $names,
        bool $useBuilder
    ): string {
        $methodName = $names->build;
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        if (!$resultMap->hasDiscriminator()) {
            if ($useBuilder) {
                return <<<PHP
    public function {$methodName}(array \$row, string \$prefix = ''): {$type}
    {
        return (\$this->{$names->builder}())(\$row, \$prefix);
    }
PHP;
            }
            return <<<PHP
    public function {$methodName}(array \$row, string \$prefix = ''): {$type}
    {
        \$ref = \$this->{$names->ref}();
        \$obj = \$ref->newInstanceWithoutConstructor();
        (\$this->{$names->hydrator}())(\$obj, \$row, \$prefix);
        return \$obj;
    }
PHP;
        }

        $lines = $this->renderDiscriminatorCases($mapper, $resultMap, hydrate: false);
        if ($resultMap->getDiscriminatorDefault() === ResultMapIr::DISCRIMINATOR_DEFAULT_BASE) {
            if ($useBuilder) {
                $lines[] = "return (\$this->{$names->builder}())(\$row, \$prefix);";
            } else {
                $lines[] = "\$ref = \$this->{$names->ref}();";
                $lines[] = "\$obj = \$ref->newInstanceWithoutConstructor();";
                $lines[] = "(\$this->{$names->hydrator}())(\$obj, \$row, \$prefix);";
                $lines[] = "return \$obj;";
            }
        } else {
            $lines[] = "throw new \\RuntimeException('Unknown discriminator value for {$methodName}: ' . (string)\$__disc);";
        }
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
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
        ResultMapMethods $names
    ): string {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        $methodName = $names->hydrate;
        if (!$resultMap->hasDiscriminator()) {
            return <<<PHP
    public function {$methodName}({$type} \$obj, array \$row, string \$prefix = ''): void
    {
        (\$this->{$names->hydrator}())(\$obj, \$row, \$prefix);
    }
PHP;
        }

        $lines = $this->renderDiscriminatorCases($mapper, $resultMap, hydrate: true);
        if ($resultMap->getDiscriminatorDefault() === ResultMapIr::DISCRIMINATOR_DEFAULT_BASE) {
            $lines[] = "if (\$obj::class !== {$type}::class) {";
            $lines[] = "    throw new \\LogicException('Cannot change the discriminator type of ' . \$obj::class);";
            $lines[] = "}";
            $lines[] = "(\$this->{$names->hydrator}())(\$obj, \$row, \$prefix);";
        } else {
            $lines[] = "throw new \\RuntimeException('Unknown discriminator value for {$methodName}: ' . (string)\$__disc);";
        }
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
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
                $method = $this->context->methods($target)->hydrate;
                $lines[] = "    if (\$obj::class !== {$type}::class) {";
                $lines[] = "        throw new \\LogicException('Cannot change the discriminator type of ' . \$obj::class);";
                $lines[] = "    }";
                $lines[] = "    \$this->{$method}(\$obj, \$row, \$prefix);";
                $lines[] = "    return;";
            } else {
                $method = $this->context->methods($target)->build;
                $lines[] = "    return \$this->{$method}(\$row, \$prefix);";
            }
            $lines[] = "}";
        }
        return $lines;
    }

    private function renderObjectConstructorRefMethod(ResultMapIr $resultMap, ResultMapMethods $names): string
    {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        return <<<PHP
    private function {$names->ref}(): \\ReflectionClass
    {
        return self::\${$names->ref} ??= new \\ReflectionClass({$type}::class);
    }
PHP;
    }

    private function renderObjectConstructorBuilderMethod(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ResultMapMethods $names,
        HydrationPlan $plan,
    ): string {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        $lines = $this->renderFieldValues($resultMap, $plan);
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($map === null) {
                continue;
            }
            $property = $embeddable->getProperty();
            $valueVar = $this->fieldValueVar($property);
            $method = GeneratedNames::embeddableBuilder($map->getType());
            $prefixExpr = $this->renderEmbeddablePrefixExpr($embeddable->getColumnPrefix());
            $lines[] = "{$valueVar} = self::{$method}(\$row, {$prefixExpr});";
        }
        array_push($lines, ...$this->renderConstruction($plan, $type));
        array_push($lines, ...$this->renderAssignedIds($resultMap, $plan, constructing: true));
        $lines[] = 'return $obj;';
        $bodyWriter = new CodeWriter(4, 12);
        $bodyWriter->addLines($lines);
        $body = $bodyWriter->toString();
        return <<<PHP
    private function {$names->builder}(): \\Closure
    {
        return self::\${$names->builder} ??= static function (array \$row, string \$prefix): {$type} {
{$body}
        };
    }
PHP;
    }

    private function renderObjectConstructorHydratorMethod(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ResultMapMethods $names,
        HydrationPlan $plan,
    ): string
    {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        $reads = $this->renderFieldValues($resultMap, $plan);
        $builders = [];
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($map === null) {
                continue;
            }
            $property = $embeddable->getProperty();
            $method = GeneratedNames::embeddableBuilder($map->getType());
            $prefixExpr = $this->renderEmbeddablePrefixExpr($embeddable->getColumnPrefix());
            $builders[$method] = '$' . $method;
            $reads[] = $this->fieldValueVar($property) . ' = $' . $method . '($row, ' . $prefixExpr . ');';
        }

        // A late conversion or readonly conflict must not leave a partially refreshed object.
        $readonly = [];
        $assignments = [];
        foreach ($plan->properties as $property => $access) {
            $value = $this->fieldValueVar($property);
            $owner = $access->readonlyOwner;
            $assign = match (true) {
                $access->setter !== null => "\$obj->{$access->setter}({$value});",
                $access->privateParent => "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, '{$property}', {$value});",
                default => "\$obj->{$property} = {$value};",
            };
            if ($owner === null) {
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
        $writer->addLines($this->renderAssignedIds($resultMap, $plan));
        $body = $writer->toString();
        $setup = '';
        $use = '';
        $assignment = '??=';
        if ($builders !== []) {
            // Binding changes the closure's class scope to the entity. Capture private builders first.
            $setup = "        if (self::\${$names->hydrator} !== null) {\n            return self::\${$names->hydrator};\n        }\n";
            foreach ($builders as $method => $variable) {
                $setup .= "        {$variable} = self::{$method}(...);\n";
            }
            $use = ' use (' . implode(', ', $builders) . ')';
            $assignment = '=';
        }
        return <<<PHP
    private function {$names->hydrator}(): \\Closure
    {
{$setup}        return self::\${$names->hydrator} {$assignment} \\Closure::bind(
            static function (object \$obj, array \$row, string \$prefix){$use}: void {
{$body}
            },
            null,
            {$type}::class
        );
    }
PHP;
    }

    /** @return list<string> */
    private function renderConstruction(HydrationPlan $plan, string $type): array
    {
        if ($plan->constructor === null) {
            $lines = [
                "static \$ref = new \\ReflectionClass({$type}::class);",
                "\$obj = \$ref->newInstanceWithoutConstructor();",
            ];
        } else {
            $args = implode(', ', array_map($this->fieldValueVar(...), $plan->constructor));
            $lines = ["\$obj = new {$type}({$args});"];
        }
        $constructor = array_fill_keys($plan->constructor ?? [], true);
        foreach ($plan->properties as $property => $access) {
            if (isset($constructor[$property])) {
                continue;
            }
            $value = $this->fieldValueVar($property);
            $lines[] = $access->setter !== null
                ? "\$obj->{$access->setter}({$value});"
                : "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, '{$property}', {$value});";
        }
        return $lines;
    }

    private function renderEmbeddableBuildMethod(EmbeddableMapIr $map, HydrationPlan $plan): string
    {
        $type = '\\' . ltrim($map->getType(), '\\');
        $methodName = GeneratedNames::embeddableBuilder($map->getType());
        $lines = $this->renderFieldValues($map, $plan);
        array_push($lines, ...$this->renderConstruction($plan, $type));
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

    /**
     * @return string[]
     */
    private function renderFieldValues(ResultMapIr|EmbeddableMapIr $map, HydrationPlan $plan): array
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
            if ($plan->properties[$property]->preserveIdentity) {
                $conversions[] = "\$original_{$property} = {$value};";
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
     * @return string[]
     */
    private function renderAssignedIds(ResultMapIr $map, HydrationPlan $plan, bool $constructing = false): array
    {
        $lines = [];
        foreach ($map->getIdProperties() as $property) {
            if (!$plan->properties[$property]->checkIdentity
                && !($constructing && in_array($property, $plan->constructor ?? [], true))) {
                continue;
            }
            $value = $plan->properties[$property]->preserveIdentity ? '$original_' . $property : $this->fieldValueVar($property);
            $actual = $this->access->renderMappedRead($map, '$obj', $property);
            array_push($lines, ...$this->context->renderIdentityCheck($value, $actual, $property));
        }
        return $lines;
    }

    private function fieldValueVar(string $property): string
    {
        return '$val_' . $property;
    }

    private function renderEmbeddablePrefixExpr(?string $prefix): string
    {
        if ($prefix === null || $prefix === '') {
            return '$prefix';
        }
        return '$prefix . ' . var_export($prefix, true);
    }
}
