<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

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
     */
    public function rewritePropertyExpressions(
        string $php,
        array $params,
        ParamContext $context,
        array $locals
    ): string {
        $replacements = [];
        foreach ($params as $param) {
            if (isset($context->bindNameSet[$param])) {
                continue;
            }

            $parts = explode('.', $param, 2);
            if (count($parts) === 2) {
                [$root, $property] = $parts;
                if (isset($locals[$root])) {
                    $valueExpr = '$' . $root;
                    $mapId = null;
                    $ownerType = null;
                } elseif (isset($context->paramNameSet[$root])) {
                    $valueExpr = '$' . $root;
                    $mapId = $context->mapIdByParam[$root] ?? null;
                    $ownerType = $this->resolveParamType($root, $context);
                } else {
                    continue;
                }
                if (isset($context->paramNameSet[$root]) && $this->isArrayParam($root, $context)) {
                    $propExpr = var_export($property, true);
                    $replacements['$' . $root . '->' . $property] = "{$valueExpr}[{$propExpr}] ?? null";
                } else {
                    $replacements['$' . $root . '->' . $property] = $this->renderPropertyAccessExpr(
                        $valueExpr,
                        $property,
                        $mapId,
                        $ownerType
                    );
                }
                continue;
            }

            $name = $parts[0];
            if (isset($locals[$name]) || isset($context->bindNameSet[$name]) || isset($context->paramNameSet[$name])) {
                continue;
            }
            $short = $context->singleObjectParam;
            if ($short === null) {
                continue;
            }
            $replacements['$' . $name] = $this->renderPropertyAccessExpr(
                '$' . $short,
                $name,
                $context->mapIdByParam[$short] ?? null,
                $this->resolveParamType($short, $context)
            );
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
                $expr = $this->renderResultMapAccessExpr($valueExpr, $property, $resultMap, $ownerType);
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
                    return $this->renderReflectionReadExpr($valueExpr, $property);
                }
            }
        }

        return null;
    }

    private function renderResultMapAccessExpr(
        string $valueExpr,
        string $property,
        ResultMapIr $resultMap,
        ?string $ownerType = null
    ): ?string {
        $field = $this->findResultMapField($resultMap, $property);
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
            return $this->renderReflectionReadExpr($valueExpr, $property);
        }
        return null;
    }

    private function renderReflectionReadExpr(string $valueExpr, string $property): string
    {
        $propExpr = var_export($property, true);
        return '\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey('
            . $valueExpr
            . ', '
            . $propExpr
            . ')';
    }

    private function findResultMapField(ResultMapIr $resultMap, string $property): ?FieldMapIr
    {
        foreach ($resultMap->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return $field;
            }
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
        try {
            $ref = new \ReflectionClass($class);
        } catch (\ReflectionException) {
            return null;
        }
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

    private function isArrayParam(string $name, ParamContext $context): bool
    {
        $typeInfo = $context->paramTypes[$name] ?? null;
        if ($typeInfo === null) {
            return false;
        }
        return $typeInfo['builtin'] && $typeInfo['type'] === 'array';
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }
}
