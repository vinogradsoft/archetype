<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

final class IdentityMapRenderer
{
    public function __construct(
        private readonly GeneratorContext $context
    ) {}

    /**
     * @return string[]
     */
    public function render(MapperIr $mapper): array
    {
        $methods = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($this->context->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            $methods[] = $this->renderAttach($mapper, $resultMap);
            $methods[] = $this->renderMerge($mapper, $resultMap);
        }
        return $methods;
    }

    /**
     * @return string[]
     */
    public function renderInterfaceMethods(MapperIr $mapper): array
    {
        if (!$this->shouldImplementInterface($mapper)) {
            return [];
        }
        return [
            $this->renderInterfaceAttach($mapper),
            $this->renderInterfaceMerge($mapper),
        ];
    }

    public function shouldImplementInterface(MapperIr $mapper): bool
    {
        if ($this->hasStatementName($mapper, 'attach') || $this->hasStatementName($mapper, 'merge')) {
            return false;
        }
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($this->context->resultMapIdColumns($resultMap) !== []) {
                return true;
            }
        }
        return false;
    }

    private function hasStatementName(MapperIr $mapper, string $name): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getId() === $name) {
                return true;
            }
        }
        return false;
    }

    private function renderAttach(MapperIr $mapper, ResultMapIr $resultMap): string
    {
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $method = $this->context->attachMethodName($resultMap);
        $snapshotMethod = $this->context->snapshotMethodName($resultMap);
        $typeLiteral = $this->context->identityTypeLiteral($resultMap);
        $lines = $this->renderIdentityKeyLines($mapper, $resultMap, '$entity');
        $lines[] = "if (\$__key === null) {";
        $lines[] = "    throw new \\RuntimeException('Cannot attach entity without id key.');";
        $lines[] = "}";
        $lines[] = "\$__existing = \$this->identityGet({$typeLiteral}, \$__key);";
        $lines[] = "if (\$__existing !== null && \$__existing !== \$entity) {";
        $lines[] = "    throw new \\RuntimeException('Identity map already has a different instance.');";
        $lines[] = "}";
        $lines[] = "\$this->identityPut({$typeLiteral}, \$__key, \$entity);";
        $lines[] = "\$this->snapshotPut({$typeLiteral}, \$__key, \$this->{$snapshotMethod}(\$entity));";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$method}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderMerge(MapperIr $mapper, ResultMapIr $resultMap): string
    {
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $method = $this->context->mergeMethodName($resultMap);
        $snapshotMethod = $this->context->snapshotMethodName($resultMap);
        $typeLiteral = $this->context->identityTypeLiteral($resultMap);
        $lines = $this->renderIdentityKeyLines($mapper, $resultMap, '$entity');
        $lines[] = "if (\$__key === null) {";
        $lines[] = "    throw new \\RuntimeException('Cannot merge entity without id key.');";
        $lines[] = "}";
        $lines[] = "\$__existing = \$this->identityGet({$typeLiteral}, \$__key);";
        $lines[] = "if (\$__existing !== null) {";
        $lines[] = "    return \$__existing;";
        $lines[] = "}";
        $lines[] = "\$this->identityPut({$typeLiteral}, \$__key, \$entity);";
        $lines[] = "\$this->snapshotPut({$typeLiteral}, \$__key, \$this->{$snapshotMethod}(\$entity));";
        $lines[] = "return \$entity;";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$method}({$entityType} \$entity): {$entityType}
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceAttach(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($this->context->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->attachMethodName($resultMap);
            $lines[] = "if (\$entity instanceof {$entityType}) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for attach: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function attach(object \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceMerge(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($this->context->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->mergeMethodName($resultMap);
            $lines[] = "if (\$entity instanceof {$entityType}) {";
            $lines[] = "    return \$this->{$method}(\$entity);";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for merge: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function merge(object \$entity): object
    {
{$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    private function renderIdentityKeyLines(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar
    ): array {
        $columns = $this->context->resultMapIdColumns($resultMap);
        $properties = $this->context->resultMapIdProperties($resultMap);
        $lines = [];
        $checks = [];
        $parts = [];
        foreach ($columns as $idx => $column) {
            $property = $properties[$idx] ?? null;
            $valueVar = '$__keyPart' . $idx;
            if ($property === null) {
                $lines[] = "{$valueVar} = null;";
            } else {
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
                $lines[] = "{$valueVar} = {$readExpr};";
            }
            $checks[] = "{$valueVar} !== null && {$valueVar} !== '' && {$valueVar} !== 0";
            $parts[] = "(string){$valueVar}";
        }
        $checkExpr = implode(' && ', $checks);
        $concatExpr = implode(" . '|' . ", $parts);
        $lines[] = "\$__key = ({$checkExpr}) ? ({$concatExpr}) : null;";
        return $lines;
    }

    private function renderReadExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property
    ): string {
        $field = $this->findField($resultMap, $property);
        $access = $field?->getReadAccess()
            ?? $resultMap->getReadAccess()
            ?? $mapper->getReadAccess();
        if ($access === 'getter') {
            $method = $this->context->getterName($property, $field?->getGetter());
            return "{$entityVar}->{$method}()";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$entityVar}, {$propExpr})";
    }

    private function findField(ResultMapIr $resultMap, string $property): ?FieldMapIr
    {
        foreach ($resultMap->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return $field;
            }
        }
        return null;
    }
}
