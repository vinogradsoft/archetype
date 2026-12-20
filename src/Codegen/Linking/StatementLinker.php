<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\PhpNames;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;

/** @internal Resolve the active methods before any consumer inspects parameter order or cache eligibility. */
final class StatementLinker
{
    use PhpNames;

    /** @return array<string, ParameterReferences> */
    public function link(MapperIr $mapper): array
    {
        $interface = $mapper->getInterface();
        $lookup = new PrimaryKeyLookupLinker();
        $parameters = [];
        foreach ($mapper->getStatements() as $id => $statement) {
            try {
                // A missing method is a contract error. Check it in declaration order after name collisions.
                $signature = $interface->methods[$id] ?? null;
                if ($signature !== null) {
                    $statement->setMethodSignature($signature);
                    $this->linkKey($statement, $signature);
                    $this->linkWrite($mapper, $statement, $signature);
                }
                if ($statement->select?->lookup !== null) {
                    $lookup->link($mapper, $statement, $statement->select->lookup);
                }
                $parameters[$id] = (new ParameterLinker($mapper, $statement))->link();
            } catch (MappingException $error) {
                throw $error->inStatement($statement);
            }
        }
        return $parameters;
    }

    private function linkKey(StatementIr $statement, MethodSignatureIr $signature): void
    {
        $key = $statement->getSelectKey();
        $target = $key?->getKeyProperty();
        if ($target === null) {
            return;
        }
        [$name, $property] = $this->resolveKeyPropertyTarget($signature, $target, [
            ...$statement->getParamNames(), ...$statement->getTextParams(), ...$key->getParams(), ...$key->getTextParams(),
        ]);
        $statement->setSelectKey(new SelectKeyIr(
            $key->getSql(), $key->getOrder(), $key->getResultType(), $key->getParams(), $key->getTextParams(),
            $property, $name, $key->getKeyFromParam(), $signature->parameterClass($name),
        ));
    }

    /**
     * @param string[] $placeholderParams
     * @return array{string, string}
     */
    private function resolveKeyPropertyTarget(MethodSignatureIr $signature, string $raw, array $placeholderParams): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new MappingException('selectKey keyProperty is empty');
        }
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MappingException("Unsupported keyProperty path: {$raw}");
        }
        foreach ($parts as $part) {
            if (!$this->isValidIdentifier($part)) {
                throw new MappingException("Invalid keyProperty: {$raw}");
            }
        }

        if (count($parts) === 2) {
            [$name, $property] = $parts;
        } else {
            $property = $parts[0];
            $objects = $signature->objectParameters();
            $name = match (count($objects)) {
                0 => throw new MappingException("keyProperty '{$raw}' requires an object parameter"),
                1 => array_key_first($objects),
                default => throw new MappingException("Ambiguous keyProperty '{$raw}'; use param.property"),
            };
        }

        $type = $signature->parameters[$name] ?? null;
        if ($type === null || !$type->isObject()) {
            throw new MappingException("keyProperty '{$raw}' must reference an object parameter");
        }
        if ($type->builtin || $type->allowsNull) {
            throw new MappingException("keyProperty '{$raw}' requires a non-null class parameter");
        }
        if (in_array($name, $placeholderParams, true)) {
            throw new MappingException("Object parameter '{$name}' cannot be used in SQL placeholders");
        }
        return [$name, $property];
    }

    private function linkWrite(MapperIr $mapper, StatementIr $statement, MethodSignatureIr $signature): void
    {
        $id = $statement->getWriteMapId();
        if ($id === null || $statement->getWriteParam() !== null) {
            return;
        }
        $map = $mapper->getWriteMap($id) ?? throw new MappingException("Unknown writeMap id: {$id}");
        $target = $this->normalizeClassName($map->getType());
        $name = null;
        foreach ($signature->parameters as $candidate => $type) {
            if ($type->className() !== $target) {
                continue;
            }
            if ($name !== null) {
                throw new MappingException("writeMap '{$id}' is ambiguous; use writeParam");
            }
            $name = $candidate;
        }
        if ($name === null) {
            throw new MappingException("writeMap '{$id}' requires parameter of type '{$map->getType()}'");
        }
        $statement->setWriteParam($name);
    }
}
