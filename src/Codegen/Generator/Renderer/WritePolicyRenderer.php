<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Planning\GraphArgument;
use Archetype\Codegen\Planning\GraphPolicyPlan;
use Archetype\Codegen\Planning\GraphWriteStep;
use Archetype\Codegen\Planning\LinkAction;
use Archetype\Codegen\Planning\LinkUpdateStep;
use Archetype\Codegen\Planning\MapWritePlan;
use Archetype\Codegen\Planning\OwnedChildWriteStep;
use Archetype\Codegen\Planning\RelationWriteStep;
use Archetype\Codegen\Planning\RelationWriteTarget;
use Archetype\Codegen\Planning\SnapshotAction;

/** @internal Check the whole queue before DML and guard each public graph entry independently. */
final readonly class WritePolicyRenderer
{
    public string $parameter;
    public string $argument;

    public function __construct(private GeneratorContext $context, private MappedStateRenderer $access)
    {
        $enabled = $context->mapping->writes->graph->contextual;
        $this->parameter = $enabled
            ? ', ?\Archetype\Mapper\WriteContext $write = null, ?\Archetype\Mapper\WriteCollections $collections = null'
            : '';
        // Discriminator dispatch through updateGraph() skips the optional field mask.
        $this->argument = $enabled ? ', write: $write, collections: $collections' : '';
    }

    public static function value(GraphArgument $argument): string
    {
        return match ($argument) {
            GraphArgument::TENANT => '$write->tenant',
            GraphArgument::ACTOR => '$write->actor',
            default => throw new \LogicException('Expected a policy argument'),
        };
    }

    public function input(RelationMapIr $relation, string $source): string
    {
        if ($this->parameter === '' || $relation->getKind() !== RelationMapIr::KIND_COLLECTION) {
            return $source;
        }
        if (!$this->context->mapping->writes->graph->policies) {
            return "\$collections === null || \$write === null ? {$source} : \$collections->read(\$write, {$source})";
        }
        $name = var_export($relation->getProperty(), true);
        return "\$collections->get(\$entity, {$name}) ?? \$collections->capture(\$write, \$entity, {$name}, {$source})";
    }

    /** @return list<string> */
    public function initialize(): array
    {
        return [
            '$write ??= new \Archetype\Mapper\WriteContext($this->context);',
            '$collections ??= new \Archetype\Mapper\WriteCollections();',
        ];
    }

    /** @return list<string> */
    public function orphanChecks(): array
    {
        return [
            'foreach ($items as $item) {',
            '    if ($item !== null) {',
            "        \$this->validateWriteContext(\$write, \$item, 'delete', \$collections);",
            '    }',
            '}',
        ];
    }

    /** @return list<string> */
    public function enter(
        ResultMapIr $map,
        string $operation,
        bool $partial = false,
        bool $cascade = true,
        ?string $relation = null,
    ): array {
        if (!$this->context->mapping->writes->graph->policies) {
            return [];
        }
        $object = $relation === null ? '$entity' : '$owner';
        $extra = $partial ? ', $fields' : '';
        if ($relation !== null) {
            $extra .= ', relation: ' . var_export($relation, true);
        }
        if (!$cascade) {
            $extra .= ', cascade: false';
        }
        $extra .= ', type: \\' . ltrim($map->getType(), '\\') . '::class';
        return [
            ...$this->initialize(),
            "\$this->validateWriteContext(\$write, {$object}, '{$operation}', \$collections{$extra});",
        ];
    }

    public function validation(WriteStateRenderer $state): string
    {
        $lines = ['$write->assertSession($this->context);'];
        $plan = $this->context->mapping->writes;
        if ($plan->graph->policies) {
            $lines[] = '$type ??= $entity::class;';
        }
        foreach ($plan->graph->policies ? $plan->operations : [] as $write) {
            $type = '\\' . ltrim($write->map->getType(), '\\');
            $checks = [];
            foreach (['insert', 'update', 'delete'] as $kind) {
                $body = $this->operation($state, $write, $kind);
                if ($body === []) {
                    continue;
                }
                $checks[] = "    if (\$operation === '{$kind}') {";
                foreach ($body as $line) {
                    $checks[] = '        ' . $line;
                }
                $checks[] = '    }';
            }
            foreach ($write->relations->orphanOwners as $step) {
                if ($step->policy !== null) {
                    $name = var_export($step->relation->getProperty(), true);
                    $checks[] = "    if (\$operation === 'byOwner' && \$relation === {$name}) {";
                    foreach ($this->checks($state, $write->map, $step->statementId, $step->policy) as $line) {
                        $checks[] = '        ' . $line;
                    }
                    $checks[] = '    }';
                }
            }
            foreach ($write->relations->orphanItems as $step) {
                if ($step instanceof OwnedChildWriteStep) {
                    $name = var_export($step->relation->getProperty(), true);
                    $checks[] = "    if (\$operation === 'orphans' && \$relation === {$name}) {";
                    foreach ($this->orphanChecks() as $line) {
                        $checks[] = '        ' . $line;
                    }
                    $checks[] = '    }';
                }
            }
            if ($checks !== []) {
                $lines[] = "if (\$type === {$type}::class) {";
                array_push($lines, ...$checks);
                $lines[] = '    return;';
                $lines[] = '}';
            }
        }
        $body = CodeWriter::fromLines($lines, baseIndent: 8);
        return <<<PHP
    public function validateWriteContext(
        \\Archetype\\Mapper\\WriteContext \$write,
        object \$entity,
        string \$operation,
        \\Archetype\\Mapper\\WriteCollections \$collections,
        ?array \$fields = null,
        ?string \$relation = null,
        ?array \$items = null,
        ?\\WeakMap \$covered = null,
        bool \$cascade = true,
        ?string \$type = null,
    ): void {
{$body}
    }
PHP;
    }

    /**
     * @param 'insert'|'update'|'delete' $kind
     * @return list<string>
     */
    private function operation(WriteStateRenderer $state, MapWritePlan $write, string $kind): array
    {
        $lines = [];
        $operation = $write->{$kind};
        foreach ($operation->steps ?? [] as $step) {
            if ($step->policy === null) {
                continue;
            }
            $checks = $this->checks($state, $write->map, $step->statementId, $step->policy);
            if ($step->restrictPartialMask && !isset($step->mask[$operation->partialVersion])) {
                $mask = WriteStateRenderer::renderFieldMask($step->mask);
                $lines[] = "if (\$fields === null || array_intersect_key(\$fields, {$mask}) !== []) {";
                foreach ($checks as $line) {
                    $lines[] = '    ' . $line;
                }
                $lines[] = '}';
            } else {
                array_push($lines, ...$checks);
            }
        }
        if ($operation?->snapshot === SnapshotAction::REPLACE) {
            $lines[] = 'if ($covered !== null && $fields === null) { $covered[$entity] = true; }';
        }
        $relations = $write->relations;
        $nested = [];
        foreach ([...$relations->{$kind . 'Before'}, ...$relations->{$kind . 'After'}] as $step) {
            if ($step instanceof LinkUpdateStep) {
                if ($step->action === LinkAction::ReadAndValidate) {
                    continue;
                }
                $step = $step->operation;
            }
            if ($step instanceof OwnedChildWriteStep) {
                $type = $step->target->lazyKey === null ? ''
                    : ', type: \\' . ltrim($step->target->map->getType(), '\\') . '::class';
                $check = ["\$this->validateWriteContext(\$write, \$__child, '{$kind}', \$collections, covered: \$covered{$type});"];
            } elseif ($step instanceof RelationWriteStep && $step->policy !== null) {
                $check = $this->checks($state, $write->map, $step->statementId, $step->policy);
                if (!$step->needsChild) {
                    array_push($nested, ...$check);
                    continue;
                }
                array_push($check, ...$this->childTenants($state, $step, '$__child', preflight: true));
            } else {
                continue;
            }
            $relation = $step->relation;
            $read = $state->renderReadExpr($write->map, '$entity', $relation->getProperty());
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $nested[] = "if ((\$__child = {$read}) !== null) {";
            } else {
                $input = $this->input($relation, $read);
                $nested[] = "\$__children = {$input};";
                $nested[] = 'foreach (is_iterable($__children) ? $__children : [] as $__child) {';
                $nested[] = '    if ($__child === null) { continue; }';
            }
            foreach ($check as $line) {
                $nested[] = '    ' . $line;
            }
            $nested[] = '}';
        }
        if ($nested !== []) {
            $lines[] = 'if ($cascade) {';
            foreach ($nested as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = '}';
        }
        return $lines;
    }

    /** @return list<string> */
    public function renderChildGuard(
        RelationMapIr $relation,
        RelationWriteTarget $target,
        string $child,
        string $pad = '',
    ): array {
        $types = array_map(static fn(string $type): string => '\\' . $type . '::class', $target->types);
        $invalid = count($types) === 1
            ? "{$child}::class !== {$types[0]}"
            : "!in_array({$child}::class, [" . implode(', ', $types) . '], true)';
        $lines = [];
        $branch = 'if';
        if ($target->lazyKey !== null) {
            $proxy = '\\' . $this->context->mapping->lazy[$target->lazyKey]->proxyClass;
            $lines[] = "{$pad}if ({$child} instanceof {$proxy}) {";
            $lines[] = "{$pad}    {$child}->__lazyLoad();";
            $branch = '} elseif';
        }
        $lines[] = "{$pad}{$branch} (!is_object({$child}) || {$invalid}) {";
        $lines[] = "{$pad}    throw new \\UnexpectedValueException('Invalid child for {$relation->getProperty()}');";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /** @return list<string> Select the same mapped read during preflight and immediately before DML. */
    public function childTenants(
        WriteStateRenderer $state,
        RelationWriteStep $step,
        string $child,
        bool $preflight = false,
    ): array {
        $children = $step->policy->childTenants ?? [];
        if ($children === []) {
            return [];
        }
        if (count($children) === 1) {
            $lines = $preflight ? $this->renderChildGuard($step->relation, $step->target, $child) : [];
            [$map, $path] = reset($children);
            if ($path !== null) {
                $lines[] = $this->tenantCheck($state, $map, $child, $path) . ';';
            }
            return $lines;
        }

        // A lazy association has a single target. Discriminated relations accept exact classes only.
        $typeExpr = $preflight ? "is_object({$child}) ? {$child}::class : null" : "{$child}::class";
        $lines = ["match ({$typeExpr}) {"];
        foreach ($children as $type => [$map, $path]) {
            $check = $path === null ? 'null' : $this->tenantCheck($state, $map, $child, $path);
            $lines[] = "    \\{$type}::class => {$check},";
        }
        $property = $step->relation->getProperty();
        $lines[] = "    default => throw new \\UnexpectedValueException('Invalid child for {$property}'),";
        $lines[] = '};';
        return $lines;
    }

    private function tenantCheck(WriteStateRenderer $state, ResultMapIr $map, string $object, string $property): string
    {
        $read = $state->renderReadExpr($map, $object, $property);
        $required = in_array($property, $map->getIdProperties(), true) ? ', required: true' : '';
        return "\$write->checkTenant({$read}{$required})";
    }

    /** @return list<string> */
    private function checks(
        WriteStateRenderer $state,
        ResultMapIr $map,
        string $id,
        GraphPolicyPlan $policy,
    ): array {
        $lines = [];
        foreach ($policy->arguments as $name => $role) {
            $value = self::value($role);
            $types = $policy->types[$name];
            $missing = $types === null ? "{$value} === null" : implode(' && ', array_map(
                static fn(string $type): string => "!is_{$type}({$value})", $types,
            ));
            $label = $role === GraphArgument::TENANT ? 'tenant' : 'actor';
            $lines[] = "if ({$missing}) {";
            $lines[] = "    throw new \\LogicException('Missing or invalid {$label} for {$id}');";
            $lines[] = '}';
        }
        if ($policy->tenant !== null) {
            $lines[] = $this->tenantCheck($state, $map, '$entity', $policy->tenant) . ';';
        }
        return $lines;
    }

    /** @return list<string> */
    public function synchronize(WriteStateRenderer $state, ResultMapIr $map, GraphWriteStep $step, bool $partial = false): array
    {
        $lines = [];
        foreach ($step->policy->assignments ?? [] as $property => $assignment) {
            $read = $state->renderReadExpr($map, '$entity', $property);
            $value = $property === $step->policy->tenant ? '$write->tenant' : '$write->actor';
            $statement = $this->context->mapping->dml($step->statementId);
            $lines[] = "if ({$read} !== {$value}) {";
            foreach ($this->access->renderKeyAssignment(
                $state->scope, $statement, $assignment, '$entity', $value, identity: false,
            ) as $line) {
                $lines[] = '    ' . $line;
            }
            $lines[] = '}';
            $fields = $this->context->mapping->writes->operations[$map->getId()]->fields;
            $key = array_search($property, $fields->properties, true);
            if ($key !== false && $map->getIdProperties() !== []) {
                $name = var_export($key, true);
                $lines[] = "\$__writeSnapshot[{$name}] = {$value};";
                if ($partial) {
                    $lines[] = "\$fields[{$name}] = true;";
                }
            }
        }
        return $lines;
    }
}
