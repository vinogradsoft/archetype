<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\DuplicateDeclarationException;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\EmbeddableRefIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingException;
use Archetype\Schema\Ir\MapperSchemaIr;
use Archetype\Util\Identifier;
use DOMElement;

final readonly class ResultMapParser
{
    use MapperParserHelpers;

    public function __construct(
        private MapperSchemaIr $schema,
        private RelationMapParser $relations,
        private FieldMappingParser $fields,
    ) {}

    public function parseResultMap(DOMElement $node, MapperIr $mapper): MapMemberLocations
    {
        $this->assertAllowedAttributes($node, [
            'id',
            'type',
            'table',
            'readAccess',
            'writeAccess',
            'assign',
            'constructor',
            'idStrategy',
            'persistMissingId',
            'insert',
            'update',
            'delete',
            'cacheUsage',
            'cacheRegion',
        ]);
        $id = $this->requireAttribute($node, 'id');
        if (!Identifier::isValid($id)) {
            throw new MappingException("Invalid resultMap id: {$id}");
        }
        $type = $this->requireAttribute($node, 'type');
        $this->assertValidPhpClassName($type, "resultMap '{$id}'", 'resultMap type');
        $readAccess = $this->readOptionalNonEmptyAttribute($node, 'readAccess');
        $writeAccess = $this->readOptionalNonEmptyAttribute($node, 'writeAccess');
        $assignAccess = $this->readOptionalNonEmptyAttribute($node, 'assign');
        $constructorMode = $this->readOptionalNonEmptyAttribute($node, 'constructor');
        $idStrategy = $this->readOptionalNonEmptyAttribute($node, 'idStrategy')
            ?? ResultMapIr::ID_STRATEGY_ASSIGNED;
        $persistMissingId = $this->readOptionalNonEmptyAttribute($node, 'persistMissingId')
            ?? ResultMapIr::PERSIST_MISSING_ID_ERROR;
        $insertId = $this->readOptionalNonEmptyAttribute($node, 'insert');
        $updateId = $this->readOptionalNonEmptyAttribute($node, 'update');
        $deleteId = $this->readOptionalNonEmptyAttribute($node, 'delete');
        $rawCacheUsage = $this->readOptionalNonEmptyAttribute($node, 'cacheUsage');
        $cacheUsage = $this->normalizeResultMapCacheUsage($rawCacheUsage, "resultMap '{$id}'");
        $cacheRegion = $this->readOptionalNonEmptyAttribute($node, 'cacheRegion');
        if ($readAccess !== null) {
            $this->assertReadAccess($readAccess, "resultMap '{$id}'");
        }
        if ($writeAccess !== null) {
            $this->assertWriteAccess($writeAccess, "resultMap '{$id}'");
        }
        if ($assignAccess !== null) {
            $this->assertAssignAccess($assignAccess, "resultMap '{$id}'");
        }
        if ($constructorMode !== null) {
            $this->assertConstructorMode($constructorMode, "resultMap '{$id}'");
        }
        $this->assertIdStrategy($idStrategy, "resultMap '{$id}'");
        $this->assertPersistMissingId($persistMissingId, "resultMap '{$id}'");
        if ($persistMissingId !== ResultMapIr::PERSIST_MISSING_ID_ERROR
            && $idStrategy !== ResultMapIr::ID_STRATEGY_GENERATED) {
            throw new MappingException(
                "persistMissingId is only allowed with idStrategy=\"generated\" in resultMap '{$id}'"
            );
        }
        if ($persistMissingId === ResultMapIr::PERSIST_MISSING_ID_INSERT && $insertId === null) {
            throw new MappingException(
                "persistMissingId=\"insert\" requires insert statement in resultMap '{$id}'"
            );
        }
        if ($cacheRegion !== null && $cacheUsage === null) {
            throw new MappingException("cacheRegion requires cacheUsage in resultMap '{$id}'");
        }
        if ($cacheUsage !== null && $cacheRegion === null) {
            $cacheRegion = $type;
        }

        $map = new ResultMapIr(
            $id,
            $type,
            $readAccess,
            $writeAccess,
            $assignAccess,
            $constructorMode,
            $idStrategy,
            $persistMissingId,
            $insertId,
            $updateId,
            $deleteId
        );
        $map->setCache($cacheUsage, $cacheRegion);
        $locations = new MapMemberLocations();
        $constructorArgs = null;
        $discriminator = null;

        foreach (MapperXmlDocument::members($node) as $index => $child) {
            $tag = $child->nodeName;
            if ($tag === 'constructor') {
                if ($constructorArgs !== null) {
                    throw $this->elementError($child, "Duplicate <constructor> in resultMap '{$id}'");
                }
                $constructorArgs = $this->constructorArguments($child, "resultMap '{$id}'");
                continue;
            }
            if ($tag === 'discriminator') {
                if ($discriminator !== null) {
                    throw $this->elementError($child, "Duplicate <discriminator> in resultMap '{$id}'");
                }
                $discriminator = $this->parseDiscriminator($child, $id);
                continue;
            }
            if ($tag === FieldMapIr::KIND_ID || $tag === FieldMapIr::KIND_RESULT) {
                $property = $this->addField($child, $mapper, $map);
                $locations->record($property, $index, $child);
                continue;
            }

            if ($tag === RelationMapIr::KIND_ASSOCIATION || $tag === RelationMapIr::KIND_COLLECTION) {
                $relation = $this->relations->parse($child, $tag, $map);
                if ($relation === null) {
                    continue;
                }
                $property = $relation->getProperty();
                try {
                    if ($tag === RelationMapIr::KIND_ASSOCIATION) {
                        $map->addAssociation($relation);
                    } else {
                        $map->addCollection($relation);
                    }
                } catch (DuplicateDeclarationException $error) {
                    throw $this->duplicateMember($child, $id, $property, $error);
                }
                $locations->record($property, $index, $child);
                continue;
            }

            if ($tag === 'embeddable') {
                $this->assertLeaf($child, ['property', 'map', 'columnPrefix']);
                $property = $this->requireAttribute($child, 'property');
                if (!Identifier::isValid($property) || $this->isNestedProperty($property)) {
                    throw new MappingException("Invalid embeddable property '{$property}' in resultMap '{$id}'");
                }
                $mapId = $this->requireAttribute($child, 'map');
                $columnPrefix = $this->readOptionalAttribute($child, 'columnPrefix');
                try {
                    $map->addEmbeddable(new EmbeddableRefIr($property, $mapId, $columnPrefix));
                } catch (DuplicateDeclarationException $error) {
                    throw $this->duplicateMember($child, $id, $property, $error);
                }
                $locations->record($property, $index, $child);
                continue;
            }

            if ($tag === 'index') {
                if (!$node->hasAttribute('table')) {
                    throw new MappingException("Index in resultMap '{$id}' requires a table");
                }
                continue;
            }

            throw new MappingException("Unsupported tag in resultMap: <{$tag}>");
        }

        $constructorArgs ??= [];
        $map->setConstructorArgs($constructorArgs);
        if ($discriminator !== null) {
            $map->setDiscriminator($discriminator['column'], $discriminator['cases'], $discriminator['default']);
        }
        $effectiveConstructorMode = $constructorMode ?? $mapper->getConstructorMode();
        if ($constructorArgs !== [] && $effectiveConstructorMode !== 'explicit') {
            throw new MappingException("resultMap '{$id}' constructor args require constructor=\"explicit\"");
        }
        if ($effectiveConstructorMode === 'explicit' && $constructorArgs === []) {
            throw new MappingException("resultMap '{$id}' constructor=\"explicit\" requires <constructor>");
        }
        foreach ($constructorArgs as $property) {
            if ($map->findField($property) === null && $map->findEmbeddable($property) === null) {
                throw new MappingException("Constructor property '{$property}' not found in resultMap '{$id}' fields");
            }
        }
        if ($idStrategy === ResultMapIr::ID_STRATEGY_GENERATED) {
            $idColumns = $map->getIdColumns();
            if (count($idColumns) !== 1) {
                throw new MappingException(
                    "resultMap '{$id}' idStrategy=\"generated\" requires exactly one <id>"
                );
            }
        }

        $mapper->addResultMap($map);

        if ($node->hasAttribute('table')) {
            $table = (new TableSchemaParser())->parse($node, $id);
            if ($table !== null) {
                $this->schema->addTable($table);
            }
        }
        return $locations;
    }

    public function parseEmbeddableMap(DOMElement $node, MapperIr $mapper): MapMemberLocations
    {
        $this->assertAllowedAttributes($node, [
            'id',
            'type',
            'readAccess',
            'writeAccess',
            'constructor',
            'nullIfAll',
            'nullIfAny',
        ]);
        $id = $this->requireAttribute($node, 'id');
        if (!Identifier::isValid($id)) {
            throw new MappingException("Invalid embeddableMap id: {$id}");
        }
        $type = $this->requireAttribute($node, 'type');
        $this->assertValidPhpClassName($type, "embeddableMap '{$id}'", 'embeddableMap type');
        $readAccess = $this->readOptionalNonEmptyAttribute($node, 'readAccess');
        $writeAccess = $this->readOptionalNonEmptyAttribute($node, 'writeAccess');
        $constructorMode = $this->readOptionalNonEmptyAttribute($node, 'constructor');
        $nullIfAll = $this->readOptionalBoolAttribute($node, 'nullIfAll') ?? false;
        $nullIfAny = $this->readOptionalBoolAttribute($node, 'nullIfAny') ?? false;
        if ($readAccess !== null) {
            $this->assertReadAccess($readAccess, "embeddableMap '{$id}'");
        }
        if ($writeAccess !== null) {
            $this->assertWriteAccess($writeAccess, "embeddableMap '{$id}'");
        }
        if ($constructorMode !== null) {
            $this->assertConstructorMode($constructorMode, "embeddableMap '{$id}'");
        }
        if ($nullIfAll && $nullIfAny) {
            throw new MappingException("embeddableMap '{$id}' cannot set both nullIfAll and nullIfAny");
        }

        $map = new EmbeddableMapIr(
            $id,
            $type,
            $readAccess,
            $writeAccess,
            $constructorMode,
            $nullIfAll,
            $nullIfAny
        );

        $locations = new MapMemberLocations();
        $constructorArgs = null;
        foreach (MapperXmlDocument::members($node) as $index => $child) {
            $tag = $child->nodeName;
            if ($tag === 'constructor') {
                if ($constructorArgs !== null) {
                    throw $this->elementError($child, "Duplicate <constructor> in embeddableMap '{$id}'");
                }
                $constructorArgs = $this->constructorArguments($child, "embeddableMap '{$id}'");
                continue;
            }
            if ($tag === FieldMapIr::KIND_RESULT) {
                $property = $this->addField($child, $mapper, $map);
                $locations->record($property, $index, $child);
                continue;
            }

            throw new MappingException("Unsupported tag in embeddableMap: <{$tag}>");
        }

        $constructorArgs ??= [];
        $map->setConstructorArgs($constructorArgs);
        $effectiveConstructorMode = $constructorMode ?? $mapper->getConstructorMode();
        if ($constructorArgs !== [] && $effectiveConstructorMode !== 'explicit') {
            throw new MappingException("embeddableMap '{$id}' constructor args require constructor=\"explicit\"");
        }
        if ($effectiveConstructorMode === 'explicit' && $constructorArgs === []) {
            throw new MappingException("embeddableMap '{$id}' constructor=\"explicit\" requires <constructor>");
        }
        foreach ($constructorArgs as $property) {
            if ($map->findField($property) === null) {
                throw new MappingException("Constructor property '{$property}' not found in embeddableMap '{$id}' fields");
            }
        }

        $mapper->addEmbeddableMap($map);
        return $locations;
    }

    private function addField(DOMElement $child, MapperIr $mapper, ResultMapIr|EmbeddableMapIr $map): string
    {
        $field = $this->fields->parseField($child, $mapper, $map->getId(), embedded: $map instanceof EmbeddableMapIr);
        try {
            $map->addField($field);
        } catch (DuplicateDeclarationException $error) {
            throw $this->duplicateMember($child, $map->getId(), $field->getProperty(), $error);
        }
        return $field->getProperty();
    }

    /**
     * @return array{column: string, cases: array<array-key, string>, default: string}
     */
    private function parseDiscriminator(DOMElement $node, string $resultMapId): array
    {
        $this->assertAllowedAttributes($node, ['column', 'default']);
        $column = $this->requireAttribute($node, 'column');
        if (!Identifier::isValid($column)) {
            throw new MappingException("Invalid discriminator column '{$column}' in resultMap '{$resultMapId}'");
        }
        $default = $this->readOptionalNonEmptyAttribute($node, 'default')
            ?? ResultMapIr::DISCRIMINATOR_DEFAULT_ERROR;
        if (!in_array($default, [
            ResultMapIr::DISCRIMINATOR_DEFAULT_ERROR,
            ResultMapIr::DISCRIMINATOR_DEFAULT_BASE,
        ], true)) {
            throw new MappingException(
                "Unsupported discriminator default '{$default}' in resultMap '{$resultMapId}'"
            );
        }

        $cases = [];
        foreach (MapperXmlDocument::elements($node) as $child) {
            if ($child->nodeName !== 'case') {
                throw new MappingException("Unsupported tag in discriminator: <{$child->nodeName}>");
            }
            $this->assertLeaf($child, ['value', 'resultMap']);
            $value = $this->requireAttribute($child, 'value');
            if ($value === '') {
                throw new MappingException("Empty discriminator case value in resultMap '{$resultMapId}'");
            }
            $target = $this->requireAttribute($child, 'resultMap');
            if (!Identifier::isValid($target)) {
                throw new MappingException("Invalid discriminator resultMap '{$target}' in '{$resultMapId}'");
            }
            if (isset($cases[$value])) {
                throw $this->elementError($child, "Duplicate discriminator case '{$value}' in resultMap '{$resultMapId}'");
            }
            $cases[$value] = $target;
        }
        if ($cases === []) {
            throw new MappingException("Discriminator requires at least one <case> in resultMap '{$resultMapId}'");
        }

        return [
            'column' => $column,
            'cases' => $cases,
            'default' => $default,
        ];
    }

    /** @return list<string> */
    private function constructorArguments(DOMElement $node, string $context): array
    {
        $this->assertAllowedAttributes($node, []);
        $constructorArgs = [];
        $seenArgs = [];
        foreach (MapperXmlDocument::elements($node) as $argNode) {
            if ($argNode->nodeName !== 'arg') {
                throw new MappingException("Unsupported tag in constructor: <{$argNode->nodeName}>");
            }
            $this->assertLeaf($argNode, ['property']);
            $property = $this->requireAttribute($argNode, 'property');
            if (!Identifier::isValid($property) || $this->isNestedProperty($property)) {
                throw new MappingException("Invalid constructor property '{$property}' in {$context}");
            }
            if (isset($seenArgs[$property])) {
                throw $this->elementError($argNode, "Duplicate constructor property '{$property}' in {$context}", $property);
            }
            $seenArgs[$property] = true;
            $constructorArgs[] = $property;
        }
        return $constructorArgs;
    }

    private function assertIdStrategy(string $strategy, string $context): void
    {
        $allowed = [
            ResultMapIr::ID_STRATEGY_ASSIGNED,
            ResultMapIr::ID_STRATEGY_GENERATED,
        ];
        if (!in_array($strategy, $allowed, true)) {
            throw new MappingException("Unsupported {$context} idStrategy '{$strategy}'");
        }
    }

    private function assertPersistMissingId(string $mode, string $context): void
    {
        $allowed = [
            ResultMapIr::PERSIST_MISSING_ID_ERROR,
            ResultMapIr::PERSIST_MISSING_ID_INSERT,
        ];
        if (!in_array($mode, $allowed, true)) {
            throw new MappingException("Unsupported {$context} persistMissingId '{$mode}'");
        }
    }
}
