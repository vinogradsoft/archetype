<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\PropertyPath;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;

/** @internal Resolve each input once even if SQL, a key query and a condition share the same path. */
final class ParameterLinker
{
    /** @var array<string, array{string, ?string}> */
    private array $references = [];

    public function __construct(private readonly MapperIr $mapper, private readonly StatementIr $statement) {}

    /** @return array<string, array{string, ?string}> */
    public function paths(): array
    {
        $statement = $this->statement;
        foreach ([...$statement->inputs->params, ...$statement->inputs->textParams] as $path) {
            $this->reference($path, 'SQL placeholder');
        }
        foreach ($statement->inputs->bindParams as $path) {
            $this->reference($path, 'bind');
        }
        $key = $statement->insert?->selectKey;
        if ($key !== null) {
            foreach ([...$key->inputs->params, ...$key->inputs->textParams] as $path) {
                $this->reference($path, 'selectKey placeholder');
            }
        }
        // A manually assembled draft can declare a filter without listing its paths in the SQL inputs.
        $read = $statement->select ?? $key?->scope;
        foreach ($read->globalFilterParams ?? [] as $path) {
            $this->reference($path, 'globalFilter');
        }
        foreach ($statement->inputs->testParams as $path) {
            $this->reference($path, 'test expression');
        }
        return $this->references;
    }

    /** @return array{criteria?:string, projection?:string, pagination?:string} */
    public function modifiers(): array
    {
        $statement = $this->statement;
        $modifiers = [];
        $signature = $statement->signature;
        if ($signature !== null) {
            foreach ($statement->select?->modifiers() ?? [] as $kind => $id) {
                $class = $this->mapper->getNamespace() . '\\' . $id;
                $modifiers[$kind] = $signature->firstParameterOfClass($class)
                    ?? throw new MappingException("{$kind} '{$id}' requires parameter of type '{$class}'");
            }
        }
        return $modifiers;
    }

    private function reference(string $path, string $context): void
    {
        if (isset($this->references[$path])) {
            return;
        }

        [$root, $property] = PropertyPath::split($path, $context);
        $signature = $this->statement->signature;
        if ($signature !== null && !isset($signature->parameters[$root])) {
            $interface = $this->mapper->getInterface()?->name;
            if ($this->statement->write?->bulkParam !== null) {
                throw new MappingException(
                    "Bulk placeholder '{$path}' must reference method parameter or bulk item field in {$interface}"
                );
            }
            $objects = $signature->objectParameters();
            if ($property !== null || $objects === []) {
                $where = match ($context) {
                    'SQL placeholder' => 'method ' . $this->statement->id,
                    'selectKey placeholder' => "selectKey in insert '{$this->statement->id}'",
                    default => $context,
                };
                throw new MappingException("Unknown parameter '{$root}' for {$where} in {$interface}");
            }
            if (count($objects) > 1) {
                throw new MappingException("Ambiguous property '{$path}' for {$context} in {$interface}; use param.property");
            }
            $property = $root;
            $root = array_key_first($objects);
        }
        $this->references[$path] = [$root, $property];
    }
}
