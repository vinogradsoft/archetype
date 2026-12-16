<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

/**
 * @phpstan-import-type SqlLocals from SqlNodeRenderer
 */
final class PropertyAccessRenderer
{
    private bool $needsPropertyHelpers = false;
    private ?MapperIr $mapper = null;

    public function __construct(
        private readonly GeneratorContext $context
    ) {}

    public function reset(): void
    {
        $this->needsPropertyHelpers = false;
    }

    public function setMapper(MapperIr $mapper): void
    {
        $this->mapper = $mapper;
    }

    public function needsPropertyHelpers(): bool
    {
        return $this->needsPropertyHelpers;
    }

    public function renderParamProperty(string $param, string $token, ParamContext $context): string
    {
        $column = $context->writeColumnsByParam[$param][$token] ?? null;
        $property = $column['property'] ?? $token;
        $mapId = $context->mapIdByParam[$param] ?? null;
        $ownerType = $this->resolveParamType($param, $context);
        $input = $context->variable($param);
        if (!isset($column['embeddable'])) {
            return $this->renderPropertyAccessExpr($input, $property, $mapId, $ownerType);
        }

        [$parent, $child] = explode('.', $property, 2);
        $parentExpr = $this->renderPropertyAccessExpr($input, $parent, $mapId, $ownerType);
        $variable = '$__embedded';
        $map = $column['embeddable'];
        $childExpr = $this->renderMappedAccessExpr($variable, $child, $map, $map->getType())
            ?? $this->context->renderReflectionReadExpr($variable, $child);

        return "(({$variable} = {$parentExpr}) === null ? null : {$childExpr})";
    }

    public function renderPropertyAccessExpr(
        string $valueExpr,
        string $property,
        ?string $mapId,
        ?string $ownerType = null
    ): string {
        $direct = $this->renderDirectAccessExpr($valueExpr, $property, $mapId, $ownerType);
        if ($direct !== null) {
            return $direct;
        }
        $this->needsPropertyHelpers = true;
        $propExpr = var_export($property, true);
        $mapExpr = $mapId !== null ? var_export($mapId, true) : 'null';
        return '\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readProperty('
            . $valueExpr
            . ', '
            . $propExpr
            . ', '
            . $mapExpr
            . ', self::PROPERTY_MAPS, self::PROPERTY_MAP_TYPE_INDEX)';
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

        $typeIndex = [];
        foreach ($mapper->getPropertyMaps() as $map) {
            $type = $this->normalizeClassName($map->getType());
            if (!isset($typeIndex[$type])) {
                $typeIndex[$type] = $map->getId();
            }
        }

        $mapsExpr = $this->context->renderArrayLiteral($maps, 4);
        $typeIndexExpr = $this->context->renderArrayLiteral($typeIndex, 4);

        return <<<PHP
    private const PROPERTY_MAPS = {$mapsExpr};
    private const PROPERTY_MAP_TYPE_INDEX = {$typeIndexExpr};
PHP;
    }

    /**
     * @param string[] $params
     * @param SqlLocals $locals
     */
    public function rewritePropertyExpressions(
        string $php,
        array $params,
        ParamContext $context,
        array $locals
    ): string {
        $replacements = [];
        foreach ($params as $param) {
            if (isset($locals['vars'][$param])) {
                $replacements['$' . $param] = $locals['vars'][$param];
                continue;
            }
            if (isset($context->bindNameSet[$param]) || isset($context->paramNameSet[$param])) {
                $variable = $context->variable($param);
                if ($variable !== '$' . $param) {
                    $replacements['$' . $param] = $variable;
                }
                continue;
            }

            $parts = explode('.', $param, 2);
            if (count($parts) === 2) {
                [$root, $property] = $parts;
                $key = '$' . $root . '->' . $property;
                if (isset($locals['vars'][$root])) {
                    $replacements[$key] = $this->renderPropertyAccessExpr($locals['vars'][$root], $property, null);
                } elseif (isset($context->paramNameSet[$root])) {
                    if ($context->isArrayParam($root)) {
                        $replacements[$key] = '(' . $context->variable($root) . '[' . var_export($property, true) . '] ?? null)';
                    } else {
                        $replacements[$key] = $this->renderParamProperty($root, $property, $context);
                    }
                }
                continue;
            }

            $name = $parts[0];
            $short = $context->singleObjectParam;
            if ($short === null) {
                continue;
            }
            $replacements['$' . $name] = $this->renderParamProperty($short, $name, $context);
        }

        return $this->replaceExprTokens($php, $replacements);
    }

    /**
     * @param array<string, string> $replacements
     */
    private function replaceExprTokens(string $php, array $replacements): string
    {
        if ($replacements === []) {
            return $php;
        }
        $tokens = array_keys($replacements);
        usort($tokens, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $pattern = '/(' . implode('|', array_map(static fn(string $token): string => preg_quote($token, '/'), $tokens)) . ')\\b/';

        $segments = $this->splitPhpExprSegments($php);
        $out = '';
        foreach ($segments as $segment) {
            if ($segment['string']) {
                $out .= $segment['text'];
                continue;
            }
            $out .= preg_replace_callback(
                $pattern,
                static fn(array $m): string => $replacements[$m[1]] ?? $m[0],
                $segment['text']
            ) ?? $segment['text'];
        }
        return $out;
    }

    /**
     * @return array<int, array{string:bool, text:string}>
     */
    private function splitPhpExprSegments(string $expr): array
    {
        $segments = [];
        $len = strlen($expr);
        $start = 0;
        $inString = false;

        for ($i = 0; $i < $len; $i++) {
            if ($expr[$i] !== "'") {
                continue;
            }
            if ($this->isEscaped($expr, $i)) {
                continue;
            }
            if ($inString) {
                $segments[] = [
                    'text' => substr($expr, $start, $i - $start + 1),
                    'string' => true,
                ];
                $start = $i + 1;
                $inString = false;
                continue;
            }

            if ($i > $start) {
                $segments[] = [
                    'text' => substr($expr, $start, $i - $start),
                    'string' => false,
                ];
            }
            $start = $i;
            $inString = true;
        }

        if ($start < $len) {
            $segments[] = [
                'text' => substr($expr, $start),
                'string' => $inString,
            ];
        }

        return $segments;
    }

    private function isEscaped(string $expr, int $pos): bool
    {
        $slashes = 0;
        for ($i = $pos - 1; $i >= 0 && $expr[$i] === '\\'; $i--) {
            $slashes++;
        }
        return ($slashes % 2) === 1;
    }

    private function renderDirectAccessExpr(
        string $valueExpr,
        string $property,
        ?string $mapId,
        ?string $ownerType
    ): ?string {
        if ($mapId !== null) {
            return null;
        }

        $mapper = $this->mapper;
        if ($mapper !== null && $ownerType !== null) {
            $resultMap = $mapper->findResultMapByType($ownerType);
            if ($resultMap !== null) {
                $expr = $this->renderMappedAccessExpr($valueExpr, $property, $resultMap, $ownerType);
                if ($expr !== null) {
                    return $expr;
                }
            }
        }

        if ($ownerType !== null) {
            $inferred = $this->inferReadAccess($ownerType, $property);
            if ($inferred !== null) {
                $access = $inferred['access'];
                if ($access === 'getter') {
                    $method = $inferred['method'] ?? $this->context->getterName($property, null);
                    return $valueExpr . '->' . $method . '()';
                }
                if ($access === 'property') {
                    return $valueExpr . '->' . $property;
                }
                if ($access === 'reflection') {
                    return $this->context->renderReflectionReadExpr($valueExpr, $property);
                }
            }
        }

        return null;
    }

    private function renderMappedAccessExpr(
        string $valueExpr,
        string $property,
        ResultMapIr|EmbeddableMapIr $resultMap,
        ?string $ownerType = null
    ): ?string {
        $field = $resultMap->findField($property);
        $access = $field?->getReadAccess()
            ?? $resultMap->getReadAccess()
            ?? $this->mapper?->getReadAccess();
        $inferredGetter = null;
        if ($access === null || $access === 'mixed') {
            if ($ownerType !== null) {
                $inferred = $this->inferReadAccess($ownerType, $property);
                if ($inferred !== null) {
                    $access = $inferred['access'];
                    $inferredGetter = $inferred['method'] ?? null;
                }
            }
        }
        if ($access === null || $access === 'mixed') {
            return null;
        }
        if ($access === 'getter') {
            $method = $field?->getGetter() ?? $inferredGetter ?? $this->context->getterName($property, null);
            return $valueExpr . '->' . $method . '()';
        }
        if ($access === 'reflection') {
            return $this->context->renderReflectionReadExpr($valueExpr, $property);
        }
        return null;
    }

    /**
     * @return array{access:string, method?:string}|null
     */
    private function inferReadAccess(string $ownerType, string $property): ?array
    {
        $class = ltrim($ownerType, '\\');
        if (!class_exists($class)) {
            return null;
        }
        $ref = new \ReflectionClass($class);
        if ($ref->hasMethod('__call') || $ref->hasMethod('__get')) {
            return null;
        }
        $suffix = ucfirst($property);
        $getter = 'get' . $suffix;
        if ($ref->hasMethod($getter)) {
            $method = $ref->getMethod($getter);
            if ($method->isPublic()) {
                return ['access' => 'getter', 'method' => $getter];
            }
        }
        $is = 'is' . $suffix;
        if ($ref->hasMethod($is)) {
            $method = $ref->getMethod($is);
            if ($method->isPublic()) {
                return ['access' => 'getter', 'method' => $is];
            }
        }
        if ($ref->hasProperty($property)) {
            $prop = $ref->getProperty($property);
            if ($prop->isPublic()) {
                return ['access' => 'property'];
            }
        }
        return ['access' => 'reflection'];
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

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }
}
