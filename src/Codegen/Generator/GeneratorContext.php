<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\ScalarType;
use Archetype\Codegen\Php\MapperSymbols;
use Archetype\Codegen\Php\ResultMapMethods;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CompiledStatement;

final readonly class GeneratorContext
{
    public MapperSymbols $symbols;
    /** @var array<string, StatementParameters> */
    private array $parameters;

    public function __construct(public CompiledMapping $mapping)
    {
        $this->symbols = $mapping->symbols;
        $parameters = [];
        foreach ($mapping->statements as $statement) {
            $parameters[$statement->id] = new StatementParameters(
                $statement->parameterOrder, $statement->signature, $statement->bindings,
            );
        }
        $this->parameters = $parameters;
    }

    public function parameters(CompiledStatement $statement): StatementParameters
    {
        return $this->parameters[$statement->id];
    }

    /**
     * A variadic input is already an array in the public method. Keep the
     * internal argument positional so progress can follow it by reference.
     */
    public function executionParameters(CompiledStatement $statement): StatementParameters
    {
        if ($statement instanceof CompiledDml && $statement->trackedBulk !== null && $statement->signature?->variadic) {
            return new StatementParameters($statement->parameterOrder, null);
        }
        return $this->parameters[$statement->id];
    }

    public function methods(ResultMapIr $map): ResultMapMethods
    {
        return $this->symbols->methods($map);
    }

    public function identityTypeLiteral(ResultMapIr $resultMap): string
    {
        return var_export(ltrim($resultMap->getIdentityType(), '\\'), true);
    }

    /**
     * @param string[] $lines
     */
    public function indentLines(array $lines, int $spaces): string
    {
        $pad = str_repeat(' ', $spaces);
        return implode("\n", array_map(static fn(string $line): string => $pad . $line, $lines));
    }

    public function renderReflectionReadExpr(string $object, string $property): string
    {
        return '\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey('
            . $object . ', ' . var_export($property, true) . ')';
    }

    /** @return list<string> */
    public function renderIdentityCheck(string $source, string $result, string $property, bool $conversion = false): array
    {
        // Conversions use locals. A mapped getter, by contrast, must only run once.
        $guard = $conversion ? "{$result} !== {$source} && !is_object({$result}) && " : "!is_object({$source}) && ";
        $key = '\\Archetype\\Mapper\\IdentityKey::encode';
        $action = $conversion ? 'Conversion' : 'Assignment';
        return [
            "if ({$guard}{$key}({$result}) !== {$key}({$source})) {",
            "    throw new \\UnexpectedValueException('{$action} changes identity for {$property}');",
            '}',
        ];
    }

    /**
     * @param string[] $columns
     */
    public function renderInlineKeyExpr(string $rowVar, array $columns, string $prefix): string
    {
        $parts = [];
        foreach ($columns as $column) {
            $name = var_export($prefix . $column, true);
            $part = "{$rowVar}[{$name}]";
            $error = var_export('Missing column: ' . $prefix . $column, true);
            // Only check for a missing alias when the fast path has no usable key.
            $absent = "(array_key_exists({$name}, {$rowVar}) ? null : throw new \\RuntimeException({$error}))";
            if (count($columns) === 1) {
                return $this->renderScalarKey($part, "isset({$part})", $absent);
            }
            $parts[] = "{$part} ?? {$absent}";
        }
        return $this->renderKeyExpr($parts);
    }

    /** @param list<string> $parts PHP expressions in ID column order. */
    public function renderKeyExpr(array $parts): string
    {
        if ($parts === []) {
            return 'null';
        }
        if (count($parts) === 1) {
            $part = $parts[0];
            return $this->renderScalarKey($part, "{$part} !== null", 'null');
        }
        return '\\Archetype\\Mapper\\IdentityKey::encode([' . implode(', ', $parts) . '])';
    }

    private function renderScalarKey(string $part, string $present, string $absent): string
    {
        return "({$present} && {$part} !== '' && {$part} !== 0) ? ((string){$part}) : {$absent}";
    }

    public function renderScalarCastExpr(string $valueExpr, ?ScalarType $type): string
    {
        return $type === null ? $valueExpr : "({$type->value})({$valueExpr})";
    }

    public function renderReturnDecl(CompiledStatement $statement): string
    {
        $type = $statement->returnType ?? 'mixed';
        $nullable = $statement->allowsNull && $type !== 'mixed' && $type !== 'null';
        $qualifier = $statement->signature?->returnType->className() === null ? '' : '\\';
        return ': ' . ($nullable ? '?' : '') . $qualifier . $type;
    }
}
