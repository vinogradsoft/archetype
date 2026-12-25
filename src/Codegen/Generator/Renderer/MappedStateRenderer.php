<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\InsertKeyPlan;
use Archetype\Codegen\Planning\MappedPath;
use Archetype\Codegen\Planning\PropertyAssignment;
use Archetype\Codegen\Planning\PropertyReadKind;

/** @internal Emit access to mapped object state for hydration, graph writes and cache keys. */
final readonly class MappedStateRenderer
{
    public function __construct(private GeneratorContext $context) {}

    public function renderIdentityRead(ResultMapIr $map, string $object, string $property): string
    {
        return $this->renderSegment($this->context->mapping->objects->path($map, $property), $object);
    }

    public function renderSegment(MappedPath $read, string $object, bool $typeKnown = true): string
    {
        $property = $read->property;
        return match ($read->access($typeKnown)) {
            PropertyReadKind::Getter => "{$object}->{$read->method}()",
            PropertyReadKind::Property => "({$object}->{$property} ?? null)",
            // Untyped batch items must distinguish a missing field from an explicit null owner.
            PropertyReadKind::Reflection => $typeKnown
                ? $this->context->renderReflectionReadExpr($object, $property)
                : "\\Archetype\\Codegen\\Runtime\\PropertyAccessHelper::readDeclared({$object}, " . var_export($property, true) . ')',
            default => throw new \LogicException("Invalid mapped read for '{$property}'"),
        };
    }

    /** @return list<string> */
    public static function renderAssignment(
        MethodScope $scope,
        PropertyAssignment $assignment,
        string $object,
        string $value,
        string $indent = '',
    ): array {
        if ($assignment->setter === null) {
            $name = var_export($assignment->property, true);
            return ["{$indent}\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$object}, {$name}, {$value});"];
        }
        $lines = [];
        if ($assignment->byReference) {
            // Keep the original key for verification and never pass an expression by reference.
            $argument = $scope->fresh('__assigned');
            $lines[] = "{$indent}{$argument} = {$value};";
            $value = $argument;
        }
        $lines[] = "{$indent}{$object}->{$assignment->setter}({$value});";
        if ($assignment->byReference) {
            // A setter can retain the reference. The next owner needs an independent value.
            $lines[] = "{$indent}unset({$value});";
        }
        return $lines;
    }

    /**
     * A returned row assigns its own fields during hydration. Scalar inserts
     * also need the assignment itself, using the mapper's key access policy.
     *
     * @return list<string>
     */
    public function renderKeyAssignment(
        MethodScope $scope,
        CompiledDml $statement,
        InsertKeyPlan $plan,
        string $object,
        ?string $value,
        bool $identity = true,
    ): array {
        $property = $plan->assignment->property;
        $map = $plan->map;
        $setter = $plan->assignment->setter;
        $client = var_export($statement->client, true);
        $name = var_export($property, true);
        $tx = $scope->local('__keyTx');
        $lines = [
            "{$tx} = \$this->dataAccess->transactionExecutor({$client});",
            "if ({$tx} instanceof \\Archetype\\Database\\TransactionHookExecutor && {$tx}->getLevel() > 0) {",
        ];
        if ($plan->rollbackGetter === null) {
            $lines[] = "    \\Archetype\\Codegen\\Runtime\\MapperHelper::trackKeyProperty({$tx}, {$object}, {$name});";
        } else {
            $previous = $scope->fresh('__previousKey');
            $lines[] = "    {$previous} = {$object}->{$plan->rollbackGetter}();";
            $lines[] = "    {$tx}->addAfterRollbackCallback(static fn() => {$object}->{$setter}({$previous}));";
        }
        $lines[] = '}';
        if ($value !== null) {
            array_push($lines, ...self::renderAssignment($scope, $plan->assignment, $object, $value));
            if ($plan->verify || !$identity) {
                $actual = match (true) {
                    $plan->rollbackGetter !== null => "{$object}->{$plan->rollbackGetter}()",
                    $map !== null => $this->renderIdentityRead($map, $object, $property),
                    default => $this->context->renderReflectionReadExpr($object, $property),
                };
                if ($identity) {
                    array_push($lines, ...$this->context->renderIdentityCheck($value, $actual, $property));
                } else {
                    $lines[] = "if ({$actual} !== {$value}) {";
                    $lines[] = "    throw new \\UnexpectedValueException('Assignment changes policy field {$property}');";
                    $lines[] = '}';
                }
            }
        }
        return $lines;
    }

    /** @return list<string> */
    public function renderIdentityKeyLines(ResultMapIr $map, string $entity, MethodScope $scope = new MethodScope()): array
    {
        $lines = [];
        $parts = [];
        foreach ($map->getIdProperties() as $index => $property) {
            $var = $scope->local('__keyPart' . $index);
            $lines[] = $var . ' = ' . $this->renderIdentityRead($map, $entity, $property) . ';';
            $parts[] = $var;
        }
        if ($parts !== []) {
            $lines[] = $scope->local('__key') . ' = ' . $this->context->renderKeyExpr($parts) . ';';
        }
        return $lines;
    }
}
