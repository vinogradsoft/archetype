<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Generator\Planner\WriteMapColumnPlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\Sql\SqlBindExpr;
use Archetype\Codegen\Ir\Sql\SqlTestExpr;

/**
 * @phpstan-import-type SqlLocals from SqlNodeRenderer
 */
final class ParameterRenderer
{
    public function __construct(
        private readonly PropertyAccessRenderer $propertyAccess
    ) {}

    /** @param array<string, string> $paramKeyMap */
    public function buildParamContext(MapperIr $mapper, StatementIr $statement, array $paramKeyMap): ParamContext
    {
        $signature = $statement->getMethodSignature();
        $objectParams = $signature?->objectParameters() ?? [];
        $singleObjectParam = count($objectParams) === 1 ? array_key_first($objectParams) : null;
        $paramNameSet = array_fill_keys($statement->getParamOrder(), true);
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
        foreach ($objectParams as $name => $type) {
            if (!array_key_exists($name, $mapIdByParam) && $signature->parameterClass($name) !== null) {
                $mapIdByParam[$name] = $this->findPropertyMapIdByType($mapper, $type);
            }
        }

        return new ParamContext(
            $paramNameSet,
            $signature,
            $singleObjectParam,
            $mapIdByParam,
            $bindNameSet,
            $writeColumnsByParam,
            $paramKeyMap,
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
