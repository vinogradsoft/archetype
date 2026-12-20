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

    public function link(): ParameterReferences
    {
        $statement = $this->statement;
        foreach ([...$statement->getParamNames(), ...$statement->getTextParams()] as $path) {
            $this->reference($path, 'SQL placeholder');
        }
        $modifiers = [];
        $signature = $statement->getMethodSignature();
        if ($signature !== null) {
            foreach ($statement->queryModifiers() as $kind => $id) {
                $class = $this->mapper->getNamespace() . '\\' . $id;
                $modifiers[$kind] = $signature->firstParameterOfClass($class)
                    ?? throw new MappingException("{$kind} '{$id}' requires parameter of type '{$class}'");
            }
        }
        foreach ($statement->getBindParams() as $path) {
            $this->reference($path, 'bind');
        }
        $key = $statement->getSelectKey();
        if ($key !== null) {
            foreach ([...$key->getParams(), ...$key->getTextParams()] as $path) {
                $this->reference($path, 'selectKey placeholder');
            }
        }
        foreach ($statement->getTestParams() as $path) {
            $this->reference($path, 'test expression');
        }
        return new ParameterReferences($this->references, $modifiers);
    }

    private function reference(string $path, string $context): void
    {
        if (isset($this->references[$path])) {
            return;
        }

        [$root, $property] = PropertyPath::split($path, $context);
        $signature = $this->statement->getMethodSignature();
        if ($signature !== null && !isset($signature->parameters[$root])) {
            $interface = $this->mapper->getInterface()?->name;
            if ($this->statement->getBulkParam() !== null) {
                throw new MappingException(
                    "Bulk placeholder '{$path}' must reference method parameter or bulk item field in {$interface}"
                );
            }
            $objects = $signature->objectParameters();
            if ($property !== null || $objects === []) {
                $where = match ($context) {
                    'SQL placeholder' => 'method ' . $this->statement->getId(),
                    'selectKey placeholder' => 'selectKey',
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
