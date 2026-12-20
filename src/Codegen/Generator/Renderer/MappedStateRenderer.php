<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\InsertKeyPlan;
use Archetype\Codegen\Planning\MapperObjectPlan;
use Archetype\Codegen\Planning\PropertyAssignment;

/** @internal Emit access to mapped object state for hydration, graph writes and cache keys. */
final readonly class MappedStateRenderer
{
    public function __construct(private GeneratorContext $context, private MapperObjectPlan $objects) {}

    public function renderMappedRead(
        ResultMapIr|EmbeddableMapIr $map,
        string $object,
        string $property,
        bool $typeKnown = true,
    ): string {
        $plan = $this->objects->forMap($map);
        $access = $plan->properties[$property] ?? null;
        if ($access === null && !array_key_exists($property, $plan->additionalReads)) {
            throw new \LogicException("Unplanned property read '{$map->getId()}.{$property}'");
        }
        $getter = $access === null ? $plan->additionalReads[$property] : $access->getter;
        return match (true) {
            $getter !== null => "{$object}->{$getter}()",
            $typeKnown && $access?->directRead => "({$object}->{$property} ?? null)",
            default => $this->context->renderReflectionReadExpr($object, $property),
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
    ): array {
        $property = $plan->assignment->property;
        $map = $plan->map;
        $setter = $plan->assignment->setter;
        $client = var_export($statement->client, true);
        $name = var_export($property, true);
        $helper = '\\Archetype\\Codegen\\Runtime\\MapperHelper';
        $args = "\$this->dataAccess->transactionExecutor({$client}), {$object}, {$name}";
        if ($plan->rollbackGetter !== null) {
            $args .= ', ' . var_export($plan->rollbackGetter, true) . ', ' . var_export($setter, true);
        }
        $lines = ["{$helper}::trackKey({$args});"];
        if ($value !== null) {
            array_push($lines, ...self::renderAssignment($scope, $plan->assignment, $object, $value));
            if ($plan->verify) {
                $actual = match (true) {
                    $plan->rollbackGetter !== null => "{$object}->{$plan->rollbackGetter}()",
                    $map !== null => $this->renderMappedRead($map, $object, $property),
                    default => $this->context->renderReflectionReadExpr($object, $property),
                };
                array_push($lines, ...$this->context->renderIdentityCheck($value, $actual, $property));
            }
        }
        return $lines;
    }

    /** @return list<string> */
    public function renderIdentityKeyLines(ResultMapIr $map, string $entity): array
    {
        $lines = [];
        $parts = [];
        foreach ($map->getIdProperties() as $index => $property) {
            $var = '$__keyPart' . $index;
            $lines[] = $var . ' = ' . $this->renderMappedRead($map, $entity, $property) . ';';
            $parts[] = $var;
        }
        if ($parts !== []) {
            $lines[] = '$__key = ' . $this->context->renderKeyExpr($parts) . ';';
        }
        return $lines;
    }
}
