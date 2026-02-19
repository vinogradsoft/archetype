<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\BindPlan;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\Sql\SqlBindExpr;
use Archetype\Codegen\Ir\Sql\SqlTestExpr;

final class BindPlanBuilder
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PropertyAccessRenderer $propertyAccess
    ) {}

    public function buildParamContext(MapperIr $mapper, StatementIr $statement, ?\ReflectionMethod $method): ParamContext
    {
        $paramNames = [];
        $paramTypes = [];
        $objectParams = [];
        if ($method !== null) {
            foreach ($method->getParameters() as $param) {
                $name = $param->getName();
                $paramNames[] = $name;
                $typeInfo = $this->readParamTypeInfo($param);
                $paramTypes[$name] = $typeInfo;
                if ($this->isObjectParamTypeInfo($typeInfo)) {
                    $objectParams[] = $name;
                }
            }
        } else {
            $paramNames = $this->context->orderedParams($statement);
        }

        $paramNameSet = array_fill_keys($paramNames, true);
        $singleObjectParam = count($objectParams) === 1 ? $objectParams[0] : null;

        $bindNameSet = array_fill_keys($statement->getBindNames(), true);

        $mapIdByParam = [];
        $writeMapId = $statement->getWriteMapId();
        $writeParam = $statement->getWriteParam();
        if ($writeMapId !== null && $writeParam !== null) {
            $writeMap = $mapper->getWriteMap($writeMapId);
            if ($writeMap !== null && $writeMap->getPropertyMapId() !== null) {
                $mapIdByParam[$writeParam] = $writeMap->getPropertyMapId();
            }
        }
        foreach ($objectParams as $name) {
            if (array_key_exists($name, $mapIdByParam)) {
                continue;
            }
            $typeInfo = $paramTypes[$name] ?? null;
            if ($typeInfo === null) {
                continue;
            }
            if ($typeInfo['builtin']) {
                continue;
            }
            if ($typeInfo['type'] === null) {
                continue;
            }
            $mapIdByParam[$name] = $this->findPropertyMapIdByType($mapper, $typeInfo['type']);
        }

        return new ParamContext(
            $paramNames,
            $paramNameSet,
            $paramTypes,
            $objectParams,
            $singleObjectParam,
            $mapIdByParam,
            $bindNameSet
        );
    }

    /**
     * @param string[] $placeholders
     */
    public function buildBindPlan(
        MapperIr $mapper,
        StatementIr $statement,
        array $placeholders,
        ParamContext $context
    ): BindPlan {
        $paramKeyMap = $this->buildParamKeyMap($placeholders);
        $bindings = [];
        $simple = true;
        foreach ($placeholders as $placeholder) {
            $key = $paramKeyMap[$placeholder] ?? $placeholder;
            $valueExpr = $this->renderParamValueExpr($placeholder, $context);
            $bindings[$key] = $valueExpr;
            if ($valueExpr !== '$' . $placeholder || $key !== $placeholder) {
                $simple = false;
            }
        }
        $replacements = $this->buildReplacementMap($placeholders, $paramKeyMap);
        if ($replacements !== []) {
            $simple = false;
        }

        return new BindPlan($bindings, $replacements, $simple);
    }

    /**
     * @param string[] $placeholders
     * @return array<string, string>
     */
    public function buildParamKeyMap(array $placeholders, array $reserved = []): array
    {
        $used = [];
        $map = [];

        foreach ($reserved as $name) {
            $used[$name] = true;
        }

        foreach ($placeholders as $placeholder) {
            if (str_contains($placeholder, '.')) {
                continue;
            }
            if (isset($used[$placeholder])) {
                $map[$placeholder] = $this->uniqueParamKey($placeholder, $used);
                continue;
            }
            $map[$placeholder] = $placeholder;
            $used[$placeholder] = true;
        }

        foreach ($placeholders as $placeholder) {
            if (!str_contains($placeholder, '.')) {
                continue;
            }
            $base = str_replace('.', '__', $placeholder);
            $map[$placeholder] = $this->uniqueParamKey($base, $used);
        }

        return $map;
    }

    /**
     * @param string[] $params
     * @param array<string, string> $paramKeyMap
     * @return array<string, string>
     */
    public function buildReplacementMap(array $params, array $paramKeyMap): array
    {
        $replacements = [];
        foreach ($params as $param) {
            $key = $paramKeyMap[$param] ?? $param;
            if ($key !== $param) {
                $replacements[$param] = $key;
            }
        }
        return $replacements;
    }

    public function renderParamValueExpr(string $placeholder, ParamContext $context): string
    {
        [$root, $property] = $this->resolvePlaceholderParts($placeholder, $context);
        if ($property === null) {
            return '$' . $root;
        }
        $mapId = $context->mapIdByParam[$root] ?? null;
        $ownerType = $this->resolveParamType($root, $context);
        return $this->propertyAccess->renderPropertyAccessExpr('$' . $root, $property, $mapId, $ownerType);
    }

    /**
     * @param string[] $placeholders
     */
    public function renderTextParamMap(array $placeholders, ParamContext $context): string
    {
        if ($placeholders === []) {
            return '[]';
        }
        $placeholders = array_values(array_unique($placeholders));
        $items = [];
        foreach ($placeholders as $placeholder) {
            $items[] = var_export($placeholder, true) . ' => ' . $this->renderParamValueExpr($placeholder, $context);
        }
        return '[' . implode(', ', $items) . ']';
    }

    public function renderBindExpr(SqlBindExpr $expr, ParamContext $context, array $locals): string
    {
        return $this->propertyAccess->rewritePropertyExpressions($expr->getPhp(), $expr->getParams(), $context, $locals);
    }

    public function renderTestExpr(SqlTestExpr $expr, ParamContext $context, array $locals): string
    {
        return $this->propertyAccess->rewritePropertyExpressions($expr->getPhp(), $expr->getParams(), $context, $locals);
    }

    /**
     * @return array{0:string,1:?string}
     */
    private function resolvePlaceholderParts(string $placeholder, ParamContext $context): array
    {
        $parts = explode('.', $placeholder, 2);
        if (count($parts) === 2) {
            return [$parts[0], $parts[1]];
        }

        $name = $parts[0];
        if (isset($context->paramNameSet[$name]) || isset($context->bindNameSet[$name])) {
            return [$name, null];
        }

        $short = $context->singleObjectParam;
        if ($short !== null) {
            return [$short, $name];
        }

        return [$name, null];
    }

    private function uniqueParamKey(string $base, array &$used): string
    {
        $key = $base;
        $i = 1;
        while (isset($used[$key])) {
            $key = $base . '_' . $i;
            $i++;
        }
        $used[$key] = true;
        return $key;
    }

    /**
     * @return array{type:?string, allowsNull:bool, builtin:bool}
     */
    private function readParamTypeInfo(\ReflectionParameter $param): array
    {
        $type = $param->getType();
        if ($type === null) {
            return ['type' => null, 'allowsNull' => false, 'builtin' => false];
        }

        if ($type instanceof \ReflectionNamedType) {
            return [
                'type' => $type->getName(),
                'allowsNull' => $type->allowsNull(),
                'builtin' => $type->isBuiltin(),
            ];
        }

        if ($type instanceof \ReflectionUnionType) {
            $names = [];
            $allowsNull = false;
            $builtin = false;
            foreach ($type->getTypes() as $inner) {
                if (!$inner instanceof \ReflectionNamedType) {
                    continue;
                }
                $name = $inner->getName();
                if ($name === 'null') {
                    $allowsNull = true;
                    continue;
                }
                $names[] = $name;
                $builtin = $inner->isBuiltin();
            }
            $names = array_values(array_unique($names));
            if (count($names) === 1) {
                return [
                    'type' => $names[0],
                    'allowsNull' => $allowsNull,
                    'builtin' => $builtin,
                ];
            }
        }

        return ['type' => null, 'allowsNull' => false, 'builtin' => false];
    }

    /**
     * @param array{type:?string, allowsNull:bool, builtin:bool} $typeInfo
     */
    private function isObjectParamTypeInfo(array $typeInfo): bool
    {
        if ($typeInfo['type'] === null) {
            return false;
        }
        if (!$typeInfo['builtin']) {
            return true;
        }
        return $typeInfo['type'] === 'object';
    }

    private function findPropertyMapIdByType(MapperIr $mapper, string $type): ?string
    {
        $needle = $this->normalizeClassName($type);
        foreach ($mapper->getPropertyMaps() as $map) {
            if ($this->normalizeClassName($map->getType()) === $needle) {
                return $map->getId();
            }
        }
        return null;
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }

    private function resolveParamType(string $name, ParamContext $context): ?string
    {
        $typeInfo = $context->paramTypes[$name] ?? null;
        if ($typeInfo === null) {
            return null;
        }
        if ($typeInfo['builtin'] || $typeInfo['type'] === null) {
            return null;
        }
        return $typeInfo['type'];
    }
}
