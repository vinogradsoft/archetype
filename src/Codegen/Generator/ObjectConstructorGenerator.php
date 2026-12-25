<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Analysis\Discriminator;
use Archetype\Codegen\Generator\Renderer\MappedStateRenderer;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Php\ResultMapMethods;
use Archetype\Codegen\Planning\EmbeddedNullPolicy;
use Archetype\Codegen\Planning\HydrationPlan;
use Archetype\Codegen\Planning\MapperObjectPlan;

final class ObjectConstructorGenerator
{

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes,
        private readonly MappedStateRenderer $access,
    ) {}

    public function render(MapperObjectPlan $objects, string $objectConstructorClass): string
    {
        $namespace = GeneratedNames::namespaceOf($objectConstructorClass);
        $class = GeneratedNames::shortClass($objectConstructorClass);

        $properties = [];
        $methods = [];

        foreach ($objects->embedded as $plan) {
            $methods[] = $this->renderEmbeddableBuildMethod($plan);
        }

        foreach ($objects->results as $plan) {
            $resultMap = $plan->map;
            $names = $this->context->methods($resultMap);
            if ($plan->constructor !== null) {
                $properties[] = "    private static ?\\Closure \${$names->builder} = null;";
                $methods[] = $this->renderObjectConstructorBuilderMethod($names, $plan);
            }
            $properties[] = "    private static ?\\Closure \${$names->hydrator} = null;";
            $methods[] = $this->renderObjectConstructorHydratorMethod($names, $plan);
            $discriminator = $objects->discriminators[$resultMap->getId()] ?? null;
            $methods[] = $this->renderObjectConstructorMethod($discriminator, $names, $plan);
            $methods[] = $this->renderObjectConstructorHydrateMethod($discriminator, $resultMap, $names);
            if ($discriminator !== null) {
                $methods[] = $this->renderDiscriminatorCheck($discriminator, $names);
            }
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

    /** @param HydrationPlan<ResultMapIr> $plan */
    private function renderObjectConstructorMethod(
        ?Discriminator $discriminator,
        ResultMapMethods $names,
        HydrationPlan $plan,
    ): string {
        $methodName = $names->build;
        $type = '\\' . ltrim($plan->map->getType(), '\\');
        $lines = $discriminator === null ? [] : $this->renderDiscriminatorCases($discriminator, hydrate: false);
        if ($discriminator !== null && !$discriminator->useBase) {
            $lines[] = "throw new \\RuntimeException('Unknown discriminator value for {$methodName}: ' . (string)\$__disc);";
        } elseif ($plan->constructor !== null) {
            $lines[] = "return (\$this->{$names->builder}())(\$row, \$prefix);";
        } else {
            array_push($lines, ...$this->renderAllocation($plan, $type));
            $lines[] = "(\$this->{$names->hydrator}())(\$obj, \$row, \$prefix);";
            $lines[] = "return \$obj;";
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
        ?Discriminator $discriminator,
        ResultMapIr $resultMap,
        ResultMapMethods $names
    ): string {
        $type = '\\' . ltrim($resultMap->getType(), '\\');
        $methodName = $names->hydrate;
        if ($discriminator === null) {
            return <<<PHP
    public function {$methodName}({$type} \$obj, array \$row, string \$prefix = '', array \$loaded = []): array
    {
        return (\$this->{$names->hydrator}())(\$obj, \$row, \$prefix, \$loaded);
    }
PHP;
        }

        $lines = $this->renderDiscriminatorCases($discriminator, hydrate: true);
        if ($discriminator->useBase) {
            $lines[] = "if (\$obj::class !== {$type}::class) {";
            $lines[] = "    throw new \\LogicException('Cannot change the discriminator type of ' . \$obj::class);";
            $lines[] = "}";
            $lines[] = "return (\$this->{$names->hydrator}())(\$obj, \$row, \$prefix, \$loaded);";
        } else {
            $lines[] = "throw new \\RuntimeException('Unknown discriminator value for {$methodName}: ' . (string)\$__disc);";
        }
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$methodName}({$type} \$obj, array \$row, string \$prefix = '', array \$loaded = []): array
    {
{$body}
    }
PHP;
    }

    private function renderDiscriminatorCheck(Discriminator $discriminator, ResultMapMethods $names): string
    {
        $lines = $this->renderDiscriminatorCases($discriminator, hydrate: true, checkOnly: true);
        if ($discriminator->useBase) {
            $type = '\\' . ltrim($discriminator->base->getType(), '\\');
            $lines[] = "if (\$obj::class !== {$type}::class) {";
            $lines[] = "    throw new \\LogicException('Cannot change the discriminator type of ' . \$obj::class);";
            $lines[] = "}";
        } else {
            $lines[] = "throw new \\RuntimeException('Unknown discriminator value for {$names->build}: ' . (string)\$__disc);";
        }
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function {$names->assertType}(object \$obj, array \$row, string \$prefix = ''): void
    {
{$body}
    }
PHP;
    }

    /** @return list<string> */
    private function renderDiscriminatorCases(Discriminator $discriminator, bool $hydrate, bool $checkOnly = false): array
    {
        $column = var_export($discriminator->column, true);
        $lines = [
            "\$__discKey = \$prefix . {$column};",
            'if (!array_key_exists($__discKey, $row)) {',
            "    throw new \\RuntimeException('Missing column: ' . \$__discKey);",
            '}',
            '$__disc = $row[$__discKey];',
        ];
        foreach ($discriminator->cases as $value => $target) {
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
                $lines[] = $checkOnly ? '    return;' : "    return \$this->{$method}(\$obj, \$row, \$prefix, \$loaded);";
            } else {
                $method = $this->context->methods($target)->build;
                $lines[] = "    return \$this->{$method}(\$row, \$prefix);";
            }
            $lines[] = "}";
        }
        return $lines;
    }

    /** @param HydrationPlan<ResultMapIr> $plan */
    private function renderObjectConstructorBuilderMethod(ResultMapMethods $names, HydrationPlan $plan): string
    {
        $type = '\\' . ltrim($plan->map->getType(), '\\');
        $lines = $this->renderFieldValues($plan);
        array_push($lines, ...$this->renderConstruction($plan, $type));
        array_push($lines, ...$this->renderAssignedIds($plan, constructing: true));
        $lines[] = 'return $obj;';
        return $this->renderUnboundClosure(
            $names->builder, "(array \$row, string \$prefix): {$type}", CodeWriter::fromLines($lines, baseIndent: 12),
        );
    }

    private function renderUnboundClosure(string $name, string $signature, string $body): string
    {
        return <<<PHP
    private function {$name}(): \\Closure
    {
        return self::\${$name} ??= static function {$signature} {
{$body}
        };
    }
PHP;
    }

    /** @param HydrationPlan<ResultMapIr> $plan */
    private function renderObjectConstructorHydratorMethod(ResultMapMethods $names, HydrationPlan $plan): string
    {
        $builders = $plan->bindHydrator ? [] : null;
        $reads = $this->renderFieldValues($plan, $builders);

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
                $assignments[] = "if (!isset(\$loaded['{$property}'])) {";
                $assignments[] = "    {$assign}";
                $assignments[] = "}";
                continue;
            }
            $reads[] = "static \$slot_{$property} = new \\ReflectionProperty(\\{$owner}::class, '{$property}');";
            $reads[] = "\$initialized_{$property} = \$slot_{$property}->isInitialized(\$obj);";
            $reads[] = "if (!isset(\$loaded['{$property}']) && \$initialized_{$property} && \$slot_{$property}->getValue(\$obj) !== {$value}) {";
            $reads[] = "    throw new \\LogicException('Cannot refresh readonly property ' . \$obj::class . '::\${$property}');";
            $reads[] = "}";
            $readonly[] = "if (!\$initialized_{$property} && !isset(\$loaded['{$property}'])) {";
            $readonly[] = "    {$assign}";
            $readonly[] = "}";
        }
        $writer = new CodeWriter(baseIndent: 12);
        $writer->addLines($reads);
        $writer->addLines($readonly);
        $writer->addLines($assignments);
        $writer->addLines($this->renderAssignedIds($plan));
        // A wider read can preserve local edits. Return converted row values for the snapshot
        // without assigning those fields or invoking an application converter twice.
        $writer->line('return $loaded === [] ? [] : [');
        foreach ($plan->properties as $property => $_) {
            $writer->line('    ' . var_export($property, true) . ' => ' . $this->fieldValueVar($property) . ',');
        }
        $writer->line('];');
        $body = $writer->toString();
        $parameters = '(object $obj, array $row, string $prefix, array $loaded = [])';
        if ($builders === null) {
            return $this->renderUnboundClosure($names->hydrator, $parameters . ': array', $body);
        }
        $type = '\\' . ltrim($plan->map->getType(), '\\');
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
            static function {$parameters}{$use}: array {
{$body}
            },
            null,
            {$type}::class
        );
    }
PHP;
    }

    /**
     * @param HydrationPlan<ResultMapIr>|HydrationPlan<EmbeddableMapIr> $plan
     * @return list<string>
     */
    private function renderAllocation(HydrationPlan $plan, string $type): array
    {
        if ($plan->allocateWithReflection) {
            return [
                "static \$ref = new \\ReflectionClass({$type}::class);",
                "\$obj = \$ref->newInstanceWithoutConstructor();",
            ];
        }
        $args = implode(', ', array_map($this->fieldValueVar(...), $plan->constructor ?? []));
        return ["\$obj = new {$type}({$args});"];
    }

    /**
     * @param HydrationPlan<ResultMapIr>|HydrationPlan<EmbeddableMapIr> $plan
     * @return list<string>
     */
    private function renderConstruction(HydrationPlan $plan, string $type): array
    {
        $lines = $this->renderAllocation($plan, $type);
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

    /** @param HydrationPlan<EmbeddableMapIr> $plan */
    private function renderEmbeddableBuildMethod(HydrationPlan $plan): string
    {
        $map = $plan->map;
        $type = '\\' . ltrim($map->getType(), '\\');
        $methodName = GeneratedNames::embeddableBuilder($map->getType());
        $lines = $this->renderFieldValues($plan);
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
     * @param HydrationPlan<ResultMapIr>|HydrationPlan<EmbeddableMapIr> $plan
     * @param array<string, string>|null $builders A bound hydrator captures builders outside the entity scope.
     * @return string[]
     */
    private function renderFieldValues(HydrationPlan $plan, ?array &$builders = null): array
    {
        $reads = $conversions = $nulls = [];
        foreach ($plan->map->getFields() as $field) {
            $property = $field->getProperty();
            $value = $this->fieldValueVar($property);
            $column = var_export($field->getColumn(), true);
            $reads[] = "\$key = \$prefix . {$column};";
            $reads[] = 'if (!array_key_exists($key, $row)) {';
            $reads[] = '    throw new \\RuntimeException(\'Missing column: \' . $key);';
            $reads[] = '}';
            $reads[] = "{$value} = \$row[\$key];";
            $nulls[] = "{$value} === null";

            $access = $plan->properties[$property];
            $converter = $field->getConverter();
            $cast = $field->getCast();
            $expression = match (true) {
                $converter !== null => '\\Archetype\\Codegen\\Runtime\\ResultMapHelper::convertValue('
                    . var_export($converter, true) . ", {$value})",
                $access->scalarCast !== null => $this->context->renderScalarCastExpr($value, $access->scalarCast),
                $cast !== null => "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue({$value}, "
                    . var_export($cast, true) . ')',
                default => null,
            };
            if ($expression !== null) {
                $conversions[] = "if ({$value} !== null) {";
                $id = $field->getKind() === FieldMapIr::KIND_ID;
                if ($id) {
                    $conversions[] = "    \$rawId = {$value};";
                }
                $conversions[] = "    {$value} = {$expression};";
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
        if ($plan->nullPolicy !== EmbeddedNullPolicy::Never && $nulls !== []) {
            $reads[] = 'if (' . implode($plan->nullPolicy === EmbeddedNullPolicy::All ? ' && ' : ' || ', $nulls) . ') {';
            $reads[] = '    return null;';
            $reads[] = '}';
        }
        $lines = [...$reads, ...$conversions];
        foreach ($plan->embedded as $property => $embedded) {
            $method = GeneratedNames::embeddableBuilder($embedded->target->getType());
            $call = 'self::' . $method;
            if ($builders !== null) {
                $call = $builders[$method] = '$' . $method;
            }
            $prefix = $this->renderEmbeddablePrefixExpr($embedded->prefix);
            $lines[] = $this->fieldValueVar($property) . " = {$call}(\$row, {$prefix});";
        }
        return $lines;
    }

    /**
     * Plain property writes preserve the converted value. Custom accessors and
     * constructors must agree with the key used to index the incoming row.
     * @param HydrationPlan<ResultMapIr> $plan
     *
     * @return string[]
     */
    private function renderAssignedIds(HydrationPlan $plan, bool $constructing = false): array
    {
        $map = $plan->map;
        $lines = [];
        $columns = $map->getIdColumns();
        foreach ($map->getIdProperties() as $index => $property) {
            if (!$plan->properties[$property]->checkIdentity
                && !($constructing && in_array($property, $plan->constructor ?? [], true))) {
                continue;
            }
            // A constructor or setter can mutate even a value object that was passed by value.
            $value = '$row[$prefix . ' . var_export($columns[$index], true) . ']';
            $actual = $this->access->renderIdentityRead($map, '$obj', $property);
            array_push($lines, ...$this->context->renderIdentityCheck($value, $actual, $property));
        }
        return $lines;
    }

    private function fieldValueVar(string $property): string
    {
        return '$val_' . $property;
    }

    private function renderEmbeddablePrefixExpr(string $prefix): string
    {
        if ($prefix === '') {
            return '$prefix';
        }
        return '$prefix . ' . var_export($prefix, true);
    }
}
