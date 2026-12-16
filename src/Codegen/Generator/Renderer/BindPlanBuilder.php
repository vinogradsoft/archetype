<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\BindPlan;
use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Generator\Planner\WriteMapColumnPlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\Sql\SqlBindExpr;
use Archetype\Codegen\Ir\Sql\SqlTestExpr;
use Archetype\Codegen\Runtime\SqlHelper;

/**
 * @phpstan-import-type SqlLocals from SqlNodeRenderer
 */
final class BindPlanBuilder
{
    public function __construct(
        private readonly PropertyAccessRenderer $propertyAccess
    ) {}

    public function buildParamContext(MapperIr $mapper, StatementIr $statement, ?\ReflectionMethod $method): ParamContext
    {
        $paramNames = $statement->getParamOrder();
        $paramTypes = [];
        $objectParams = [];
        if ($method !== null) {
            foreach ($method->getParameters() as $param) {
                $name = $param->getName();
                $typeInfo = $this->readParamTypeInfo($param);
                $paramTypes[$name] = $typeInfo;
                if ($this->isObjectParamTypeInfo($typeInfo)) {
                    $objectParams[] = $name;
                }
            }
        }

        $paramNameSet = array_fill_keys($paramNames, true);
        $singleObjectParam = count($objectParams) === 1 ? $objectParams[0] : null;

        $bindNameSet = array_fill_keys($statement->getBindNames(), true);

        $mapIdByParam = [];
        $writeColumnsByParam = [];
        $writeMapId = $statement->getWriteMapId();
        $writeParam = $statement->getWriteParam();
        if ($writeMapId !== null && $writeParam !== null) {
            $writeMap = $mapper->getWriteMap($writeMapId);
            $writeColumnsByParam[$writeParam] = WriteMapColumnPlanner::plan($mapper, $writeMap);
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
            $bindNameSet,
            $writeColumnsByParam
        );
    }

    /**
     * @param string[] $placeholders
     */
    public function buildBindPlan(array $placeholders, ParamContext $context): BindPlan
    {
        $paramKeyMap = $this->buildParamKeyMap($placeholders);
        $bindings = [];
        foreach ($placeholders as $placeholder) {
            $key = $paramKeyMap[$placeholder] ?? $placeholder;
            $bindings[$key] = $this->renderParamValueExpr($placeholder, $context);
        }
        return new BindPlan($bindings, $this->buildReplacementMap($placeholders, $paramKeyMap));
    }

    /**
     * @param string[] $placeholders
     * @return array<string, string>
     */
    public function buildParamKeyMap(array $placeholders): array
    {
        $used = [];
        $map = [];
        // Dynamic SQL owns the double-underscore namespace for loops and embedded queries.
        foreach ($placeholders as $name) {
            if (!str_contains($name, '.') && !str_starts_with($name, '__')) {
                $map[$name] = $name;
                $used[$name] = true;
            }
        }
        foreach ($placeholders as $name) {
            if (isset($map[$name])) {
                continue;
            }
            $base = str_replace('.', '__', $name);
            if (str_starts_with($base, '__')) {
                $base = 'p' . $base;
            }
            $key = SqlHelper::availableParamName($base, $used);
            $map[$name] = $key;
            $used[$key] = true;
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

    /**
     * @param array<string, string> $keys
     * @return array<string, string> Policy column => SQL expression
     */
    public function buildInsertPolicy(StatementIr $statement, array $keys): array
    {
        return array_map(
            static fn(string $value): string => SqlHelper::replaceParamKeys($value, $keys),
            $statement->getInsertPolicyValues()
        );
    }

    public function renderParamValueExpr(string $placeholder, ParamContext $context): string
    {
        [$root, $property] = $this->resolvePlaceholderParts($placeholder, $context);
        if ($property === null) {
            return $context->variable($root);
        }
        return $this->propertyAccess->renderParamProperty($root, $property, $context);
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

    /** @param SqlLocals $locals */
    public function renderBindExpr(SqlBindExpr $expr, ParamContext $context, array $locals): string
    {
        return $this->propertyAccess->rewritePropertyExpressions($expr->getPhp(), $expr->getParams(), $context, $locals);
    }

    /** @param SqlLocals $locals */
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
}
