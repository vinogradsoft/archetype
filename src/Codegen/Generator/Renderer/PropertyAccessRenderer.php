<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Generator\PhpLiteral;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Planning\ParameterBinding;
use Archetype\Codegen\Planning\PropertyRead;
use Archetype\Codegen\Planning\PropertyReadKind;

final class PropertyAccessRenderer
{
    private bool $needsPropertyHelpers = false;

    public function __construct(private readonly GeneratorContext $context) {}

    public function reset(): void
    {
        $this->needsPropertyHelpers = false;
    }

    public function needsPropertyHelpers(): bool
    {
        return $this->needsPropertyHelpers;
    }

    public function render(
        string $value,
        ParameterBinding $binding,
        MethodScope $scope,
        ?string $shared = null,
        ?string $rawKey = null,
    ): string {
        if ($binding->read === null) {
            return $value;
        }
        $read = $this->read($value, $binding->read, $rawKey);
        if ($binding->type?->allowsNull && $binding->read->kind !== PropertyReadKind::ArrayKey) {
            $read = "({$value} === null ? null : {$read})";
        }
        if ($shared !== null) {
            // The first active expression computes the value. A converter can legitimately return null.
            $read = "({$shared} ??= [{$read}])[0]";
        }
        if ($binding->embedded !== null) {
            $embedded = $scope->local('__embedded');
            $child = $this->read($embedded, $binding->embedded);
            $read = "(({$embedded} = {$read}) === null ? null : {$child})";
        }
        return $read;
    }

    private function read(string $value, PropertyRead $read, ?string $rawKey = null): string
    {
        $property = var_export($read->property, true);
        $expr = match ($read->kind) {
            PropertyReadKind::Dynamic => $this->dynamicRead($value, $property, $read),
            PropertyReadKind::ArrayKey => "({$value}[{$property}] ?? null)",
            PropertyReadKind::Getter => "{$value}->{$read->method}()",
            PropertyReadKind::Property => "{$value}->{$read->property}",
            PropertyReadKind::Reflection => $read->mapId === null
                ? $this->context->renderReflectionReadExpr($value, $read->property)
                : "\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readDeclared({$value}, {$property})",
        };
        if ($rawKey !== null) {
            // Capture the actual input inside the lazy expression, before conversion.
            $expr = "({$rawKey} = {$expr})";
        }
        $converter = $read->field?->getConverter();
        $cast = $read->field?->getCast();
        if ($converter !== null) {
            return '\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::convertValue(' . var_export($converter, true) . ", {$expr})";
        }
        if ($cast !== null) {
            return "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue({$expr}, " . var_export($cast, true) . ')';
        }
        return $expr;
    }

    private function dynamicRead(string $value, string $property, PropertyRead $read): string
    {
        $helper = '\Archetype\Codegen\Runtime\PropertyAccessHelper';
        if ($read->dynamicAccess !== null) {
            $access = var_export($read->dynamicAccess, true);
            $method = $read->field?->getMethod();
            $args = $method === null ? '' : ', ' . var_export($method, true);
            return "{$helper}::readObject({$value}, {$property}, {$access}{$args})";
        }
        $this->needsPropertyHelpers = $this->context->mapping->mapper->defaultPropertyMapIds() !== [];
        $maps = $this->needsPropertyHelpers ? ', self::PROPERTY_MAPS' : '';
        return "{$helper}::readProperty({$value}, {$property}{$maps})";
    }

    public function renderPropertyHelpers(MapperIr $mapper): string
    {
        $maps = [];
        foreach ($mapper->defaultPropertyMapIds() as $type => $id) {
            $map = $mapper->getPropertyMap($id);
            $properties = [];
            foreach ($map->getProperties() as $name => $prop) {
                $properties[$name] = [
                    'access' => $prop->getAccess(),
                    'method' => $prop->getMethod(),
                    'converter' => $prop->getConverter(),
                    'cast' => $prop->getCast(),
                ];
            }
            $maps[$type] = [
                'access' => $map->getAccess(),
                'properties' => $properties,
            ];
        }

        $mapsExpr = PhpLiteral::renderArrayLiteral($maps, 4);
        return "    private const PROPERTY_MAPS = {$mapsExpr};";
    }
}
