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

    public function render(string $value, ParameterBinding $binding, MethodScope $scope): string
    {
        if ($binding->read === null) {
            return $value;
        }
        $read = $this->read($value, $binding->read);
        if ($binding->type?->allowsNull && $binding->read->kind !== PropertyReadKind::ArrayKey) {
            $read = "({$value} === null ? null : {$read})";
        }
        if ($binding->embedded !== null) {
            $embedded = $scope->local('__embedded');
            $child = $this->read($embedded, $binding->embedded);
            $read = "(({$embedded} = {$read}) === null ? null : {$child})";
        }
        return $read;
    }

    private function read(string $value, PropertyRead $read): string
    {
        $property = var_export($read->property, true);
        if ($read->kind === PropertyReadKind::Dynamic) {
            $this->needsPropertyHelpers = true;
            $id = $read->mapId !== null ? var_export($read->mapId, true) : 'null';
            return "\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readProperty({$value}, {$property}, {$id}, "
                . 'self::PROPERTY_MAPS, self::PROPERTY_MAP_TYPE_INDEX)';
        }
        $expr = match ($read->kind) {
            PropertyReadKind::ArrayKey => "({$value}[{$property}] ?? null)",
            PropertyReadKind::Getter => "{$value}->{$read->method}()",
            PropertyReadKind::Property => "{$value}->{$read->property}",
            PropertyReadKind::Reflection => $read->mapId === null
                ? $this->context->renderReflectionReadExpr($value, $read->property)
                : "\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readDeclared({$value}, {$property})",
        };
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

    public function renderPropertyHelpers(MapperIr $mapper): string
    {
        $maps = [];
        foreach ($mapper->getPropertyMaps() as $map) {
            $properties = [];
            foreach ($map->getProperties() as $name => $prop) {
                $properties[$name] = [
                    'access' => $prop->getAccess(),
                    'method' => $prop->getMethod(),
                    'converter' => $prop->getConverter(),
                    'cast' => $prop->getCast(),
                ];
            }
            $maps[$map->getId()] = [
                'type' => $map->getType(),
                'access' => $map->getAccess(),
                'properties' => $properties,
            ];
        }

        $mapsExpr = PhpLiteral::renderArrayLiteral($maps, 4);
        $typeIndexExpr = PhpLiteral::renderArrayLiteral($mapper->defaultPropertyMapIds(), 4);

        return <<<PHP
    private const PROPERTY_MAPS = {$mapsExpr};
    private const PROPERTY_MAP_TYPE_INDEX = {$typeIndexExpr};
PHP;
    }
}
