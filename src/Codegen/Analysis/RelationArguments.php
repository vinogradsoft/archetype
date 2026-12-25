<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\MappingException;

/** @internal Resolve the same owner and child arguments for policy validation and graph planning. */
final readonly class RelationArguments
{
    /** @var array<string, array{child:bool, property:?string}> Non-policy parameters in signature order. */
    public array $arguments;
    /** @var list<ResultMapIr> Accepted maps only when this call actually consumes a child. */
    public array $children;
    public bool $writeOwner;
    public bool $writeChild;

    /**
     * @param list<ResultMapIr> $targets
     * @param MapColumns<WriteMapIr>|null $write
     */
    public function __construct(ResultMapIr $owner, array $targets, StatementIr $statement, ?MapColumns $write)
    {
        $id = $statement->id;
        $signature = $statement->signature
            ?? throw new MappingException("CRUD graph requires interface method for statement '{$id}'");
        $ownerType = ltrim($owner->getType(), '\\');
        $childMap = $targets[0] ?? null;
        $childType = $childMap === null ? null : ltrim($childMap->getType(), '\\');
        $ownerParam = $childParam = null;
        foreach ($signature->parameters as $name => $type) {
            $class = $type->className();
            if ($class === null) {
                continue;
            }
            if ($class === $ownerType) {
                if ($ownerParam !== null) {
                    throw new MappingException("Multiple owner params in statement '{$id}'");
                }
                $ownerParam = $name;
            } elseif ($class === $childType) {
                if ($childParam !== null) {
                    throw new MappingException("Multiple child params in statement '{$id}'");
                }
                $childParam = $name;
            } else {
                throw new MappingException("Unsupported param type '{$class}' in statement '{$id}'");
            }
        }

        $columns = $write->properties ?? [];
        $writeOwner = $write?->type === $ownerType;
        $writeChild = $childType !== null && $write?->type === $childType;
        $shared = $writeOwner && $writeChild;
        if ($shared) {
            $writeOwner = $statement->write->writeParam === $ownerParam;
            $writeChild = !$writeOwner && $statement->write->writeParam === $childParam;
        }

        $arguments = [];
        $needsChild = false;
        foreach ($statement->getParamOrder() as $param) {
            if ($param === $statement->tenantParam || $param === $statement->write?->auditActorParam) {
                continue;
            }
            $property = null;
            if ($param === $ownerParam || $param === $childParam) {
                $child = $param === $childParam;
            } else {
                $onOwner = $owner->findField($param) !== null;
                $onChild = $childMap?->findField($param) !== null;
                if ($onOwner !== $onChild) {
                    $child = $onChild;
                    $property = $param;
                } elseif (isset($columns[$param]) && ($writeOwner || $writeChild)) {
                    $child = $writeChild;
                    $property = $columns[$param];
                } elseif (isset($columns[$param]) && $shared) {
                    throw new MappingException("writeMap '{$write->map->getId()}' is ambiguous for statement '{$id}'");
                } elseif ($onOwner) {
                    throw new MappingException("Ambiguous param '{$param}' for statement '{$id}'");
                } else {
                    throw new MappingException("Cannot map param '{$param}' for statement '{$id}'");
                }
            }
            $arguments[$param] = ['child' => $child, 'property' => $property];
            $needsChild = $needsChild || $child;
        }
        $this->arguments = $arguments;
        $this->children = $needsChild ? $targets : [];
        $this->writeOwner = $writeOwner;
        $this->writeChild = $writeChild;
    }
}
