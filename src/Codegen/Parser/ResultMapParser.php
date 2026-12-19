<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\EmbeddableRefIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PropertyMapFieldIr;
use Archetype\Codegen\Ir\PropertyMapIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Schema\Ir\MapperSchemaIr;
use DOMElement;

final class ResultMapParser
{
    use MapperParserHelpers;

    private MapperSchemaIr $collectedSchema;
    private readonly RelationMapParser $relations;

    public function __construct(
        ?string $fetchProfile = null,
    ) {
        $this->collectedSchema = new MapperSchemaIr();
        $this->relations = new RelationMapParser($fetchProfile);
    }

    public function getCollectedSchema(): MapperSchemaIr
    {
        return $this->collectedSchema;
    }

    public function parseResultMap(DOMElement $node, MapperIr $mapper): void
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
        if (!$this->isValidIdentifier($id)) {
            throw new MapperParseException("Invalid resultMap id: {$id}");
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
            throw new MapperParseException(
                "persistMissingId is only allowed with idStrategy=\"generated\" in resultMap '{$id}'"
            );
        }
        if ($persistMissingId === ResultMapIr::PERSIST_MISSING_ID_INSERT && $insertId === null) {
            throw new MapperParseException(
                "persistMissingId=\"insert\" requires insert statement in resultMap '{$id}'"
            );
        }
        if ($cacheRegion !== null && $cacheUsage === null) {
            throw new MapperParseException("cacheRegion requires cacheUsage in resultMap '{$id}'");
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
        $constructorArgs = null;
        $discriminator = null;

        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            $tag = $child->nodeName;
            if ($tag === 'constructor') {
                if ($constructorArgs !== null) {
                    throw new MapperParseException("Duplicate <constructor> in resultMap '{$id}'");
                }
                $this->assertAllowedAttributes($child, []);
                $constructorArgs = [];
                $seenArgs = [];
                foreach ($child->childNodes as $argNode) {
                    if ($argNode->nodeType !== XML_ELEMENT_NODE) {
                        continue;
                    }
                    /** @var DOMElement $argNode */
                    if ($argNode->nodeName !== 'arg') {
                        throw new MapperParseException("Unsupported tag in constructor: <{$argNode->nodeName}>");
                    }
                    $this->assertAllowedAttributes($argNode, ['property']);
                    $property = $this->requireAttribute($argNode, 'property');
                    if (!$this->isValidIdentifier($property) || $this->isNestedProperty($property)) {
                        throw new MapperParseException("Invalid constructor property '{$property}' in resultMap '{$id}'");
                    }
                    if (isset($seenArgs[$property])) {
                        throw new MapperParseException("Duplicate constructor property '{$property}' in resultMap '{$id}'");
                    }
                    $seenArgs[$property] = true;
                    $constructorArgs[] = $property;
                }
                continue;
            }
            if ($tag === 'discriminator') {
                if ($discriminator !== null) {
                    throw new MapperParseException("Duplicate <discriminator> in resultMap '{$id}'");
                }
                $discriminator = $this->parseDiscriminator($child, $id);
                continue;
            }
            if ($tag === FieldMapIr::KIND_ID || $tag === FieldMapIr::KIND_RESULT) {
                $this->assertAllowedAttributes($child, [
                    'property',
                    'column',
                    'converter',
                    'cast',
                    'secret',
                    'readAccess',
                    'writeAccess',
                    'assign',
                    'getter',
                    'setter',
                    'dbType',
                    'nullable',
                    'default',
                    'generated',
                ]);
                $property = $this->requireAttribute($child, 'property');
                $column = $this->requireAttribute($child, 'column');
                $converter = $this->readOptionalNonEmptyAttribute($child, 'converter');
                $cast = $this->readOptionalNonEmptyAttribute($child, 'cast');
                $secret = $this->readOptionalBoolAttribute($child, 'secret') ?? false;
                $converter = $this->resolveSecretConverter(
                    $mapper,
                    $converter,
                    $secret,
                    "resultMap field '{$property}'"
                );
                if ($converter !== null) {
                    $this->assertValidPhpClassName($converter, "resultMap '{$id}' field '{$property}'", 'converter');
                }
                $fieldReadAccess = $this->readOptionalNonEmptyAttribute($child, 'readAccess');
                $fieldWriteAccess = $this->readOptionalNonEmptyAttribute($child, 'writeAccess');
                $fieldAssignAccess = $this->readOptionalNonEmptyAttribute($child, 'assign');
                if ($fieldAssignAccess !== null && $fieldWriteAccess !== null && $fieldAssignAccess !== $fieldWriteAccess) {
                    throw new MapperParseException("Field '{$property}' has conflicting assign/writeAccess");
                }
                $fieldWriteAccess ??= $fieldAssignAccess;
                $getter = $this->readOptionalNonEmptyAttribute($child, 'getter');
                $setter = $this->readOptionalNonEmptyAttribute($child, 'setter');
                if ($getter !== null && !$this->isValidIdentifier($getter)) {
                    throw new MapperParseException("Invalid getter '{$getter}' in resultMap '{$id}' field '{$property}'");
                }
                if ($setter !== null && !$this->isValidIdentifier($setter)) {
                    throw new MapperParseException("Invalid setter '{$setter}' in resultMap '{$id}' field '{$property}'");
                }
                if ($fieldReadAccess !== null) {
                    $this->assertReadAccess($fieldReadAccess, "field '{$property}'");
                }
                if ($fieldWriteAccess !== null) {
                    $this->assertWriteAccess($fieldWriteAccess, "field '{$property}'");
                }
                if ($getter !== null && $fieldReadAccess !== 'getter') {
                    throw new MapperParseException("field getter is only allowed with readAccess=\"getter\"");
                }
                if ($setter !== null && $fieldWriteAccess !== 'setter') {
                    throw new MapperParseException("field setter is only allowed with writeAccess=\"setter\"");
                }
                if ($converter !== null && $cast !== null) {
                    throw new MapperParseException('resultMap field cannot define both converter and cast');
                }
                if ($cast !== null && !$this->isSupportedResultMapCast($cast)) {
                    throw new MapperParseException("Unsupported cast '{$cast}' in resultMap");
                }

                if ($this->isNestedProperty($property)) {
                    throw new MapperParseException("Nested property paths are not allowed: {$property}");
                }
                if (!$this->isValidIdentifier($property)) {
                    throw new MapperParseException("Invalid field property '{$property}' in resultMap '{$id}'");
                }

                $map->addField(new FieldMapIr(
                    $tag,
                    $property,
                    $column,
                    $converter,
                    $cast,
                    $fieldReadAccess,
                    $fieldWriteAccess,
                    $getter,
                    $setter
                ));
                continue;
            }

            if ($tag === RelationMapIr::KIND_ASSOCIATION || $tag === RelationMapIr::KIND_COLLECTION) {
                $relation = $this->parseRelation($child, $tag, $map);
                if ($relation === null) {
                    continue;
                }
                if ($tag === RelationMapIr::KIND_ASSOCIATION) {
                    $map->addAssociation($relation);
                } else {
                    $map->addCollection($relation);
                }
                continue;
            }

            if ($tag === 'embeddable') {
                $this->assertAllowedAttributes($child, ['property', 'map', 'columnPrefix']);
                $property = $this->requireAttribute($child, 'property');
                if (!$this->isValidIdentifier($property) || $this->isNestedProperty($property)) {
                    throw new MapperParseException("Invalid embeddable property '{$property}' in resultMap '{$id}'");
                }
                $mapId = $this->requireAttribute($child, 'map');
                $columnPrefix = $this->readOptionalAttribute($child, 'columnPrefix');
                $map->addEmbeddable(new EmbeddableRefIr($property, $mapId, $columnPrefix));
                continue;
            }

            if ($tag === 'index') {
                if (!$node->hasAttribute('table')) {
                    throw new MapperParseException("Index in resultMap '{$id}' requires a table");
                }
                continue;
            }

            throw new MapperParseException("Unsupported tag in resultMap: <{$tag}>");
        }

        $constructorArgs ??= [];
        $map->setConstructorArgs($constructorArgs);
        if ($discriminator !== null) {
            $map->setDiscriminator($discriminator['column'], $discriminator['cases'], $discriminator['default']);
        }
        $effectiveConstructorMode = $constructorMode ?? $mapper->getConstructorMode();
        if ($constructorArgs !== [] && $effectiveConstructorMode !== 'explicit') {
            throw new MapperParseException("resultMap '{$id}' constructor args require constructor=\"explicit\"");
        }
        if ($effectiveConstructorMode === 'explicit' && $constructorArgs === []) {
            throw new MapperParseException("resultMap '{$id}' constructor=\"explicit\" requires <constructor>");
        }
        foreach ($constructorArgs as $property) {
            if ($map->findField($property) === null && $map->findEmbeddable($property) === null) {
                throw new MapperParseException("Constructor property '{$property}' not found in resultMap '{$id}' fields");
            }
        }
        if ($idStrategy === ResultMapIr::ID_STRATEGY_GENERATED) {
            $idColumns = $map->getIdColumns();
            if (count($idColumns) !== 1) {
                throw new MapperParseException(
                    "resultMap '{$id}' idStrategy=\"generated\" requires exactly one <id>"
                );
            }
        }

        $mapper->addResultMap($map);

        if ($node->hasAttribute('table')) {
            $table = (new TableSchemaParser())->parse($node, $id);
            if ($table !== null) {
                $this->collectedSchema->addTable($table);
            }
        }
    }

    public function parseEmbeddableMap(DOMElement $node, MapperIr $mapper): void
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
        if (!$this->isValidIdentifier($id)) {
            throw new MapperParseException("Invalid embeddableMap id: {$id}");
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
            throw new MapperParseException("embeddableMap '{$id}' cannot set both nullIfAll and nullIfAny");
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

        $constructorArgs = null;
        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            $tag = $child->nodeName;
            if ($tag === 'constructor') {
                if ($constructorArgs !== null) {
                    throw new MapperParseException("Duplicate <constructor> in embeddableMap '{$id}'");
                }
                $this->assertAllowedAttributes($child, []);
                $constructorArgs = [];
                $seenArgs = [];
                foreach ($child->childNodes as $argNode) {
                    if ($argNode->nodeType !== XML_ELEMENT_NODE) {
                        continue;
                    }
                    /** @var DOMElement $argNode */
                    if ($argNode->nodeName !== 'arg') {
                        throw new MapperParseException("Unsupported tag in constructor: <{$argNode->nodeName}>");
                    }
                    $this->assertAllowedAttributes($argNode, ['property']);
                    $property = $this->requireAttribute($argNode, 'property');
                    if (!$this->isValidIdentifier($property) || $this->isNestedProperty($property)) {
                        throw new MapperParseException("Invalid constructor property '{$property}' in embeddableMap '{$id}'");
                    }
                    if (isset($seenArgs[$property])) {
                        throw new MapperParseException("Duplicate constructor property '{$property}' in embeddableMap '{$id}'");
                    }
                    $seenArgs[$property] = true;
                    $constructorArgs[] = $property;
                }
                continue;
            }
            if ($tag === FieldMapIr::KIND_RESULT) {
                $this->assertAllowedAttributes($child, [
                    'property',
                    'column',
                    'converter',
                    'cast',
                    'secret',
                    'readAccess',
                    'writeAccess',
                    'assign',
                    'getter',
                    'setter',
                    'required',
                ]);
                $property = $this->requireAttribute($child, 'property');
                $column = $this->requireAttribute($child, 'column');
                $converter = $this->readOptionalNonEmptyAttribute($child, 'converter');
                $cast = $this->readOptionalNonEmptyAttribute($child, 'cast');
                $secret = $this->readOptionalBoolAttribute($child, 'secret') ?? false;
                $converter = $this->resolveSecretConverter(
                    $mapper,
                    $converter,
                    $secret,
                    "embeddableMap field '{$property}'"
                );
                if ($converter !== null) {
                    $this->assertValidPhpClassName($converter, "embeddableMap '{$id}' field '{$property}'", 'converter');
                }
                $fieldReadAccess = $this->readOptionalNonEmptyAttribute($child, 'readAccess');
                $fieldWriteAccess = $this->readOptionalNonEmptyAttribute($child, 'writeAccess');
                $fieldAssignAccess = $this->readOptionalNonEmptyAttribute($child, 'assign');
                if ($fieldAssignAccess !== null && $fieldWriteAccess !== null && $fieldAssignAccess !== $fieldWriteAccess) {
                    throw new MapperParseException("Field '{$property}' has conflicting assign/writeAccess");
                }
                $fieldWriteAccess ??= $fieldAssignAccess;
                $getter = $this->readOptionalNonEmptyAttribute($child, 'getter');
                $setter = $this->readOptionalNonEmptyAttribute($child, 'setter');
                $required = $this->readOptionalBoolAttribute($child, 'required') ?? false;
                if ($getter !== null && !$this->isValidIdentifier($getter)) {
                    throw new MapperParseException("Invalid getter '{$getter}' in embeddableMap '{$id}' field '{$property}'");
                }
                if ($setter !== null && !$this->isValidIdentifier($setter)) {
                    throw new MapperParseException("Invalid setter '{$setter}' in embeddableMap '{$id}' field '{$property}'");
                }
                if ($fieldReadAccess !== null) {
                    $this->assertReadAccess($fieldReadAccess, "field '{$property}'");
                }
                if ($fieldWriteAccess !== null) {
                    $this->assertWriteAccess($fieldWriteAccess, "field '{$property}'");
                }
                if ($getter !== null && $fieldReadAccess !== 'getter') {
                    throw new MapperParseException("field getter is only allowed with readAccess=\"getter\"");
                }
                if ($setter !== null && $fieldWriteAccess !== 'setter') {
                    throw new MapperParseException("field setter is only allowed with writeAccess=\"setter\"");
                }
                if ($converter !== null && $cast !== null) {
                    throw new MapperParseException('embeddableMap field cannot define both converter and cast');
                }
                if ($cast !== null && !$this->isSupportedResultMapCast($cast)) {
                    throw new MapperParseException("Unsupported cast '{$cast}' in embeddableMap");
                }
                if ($this->isNestedProperty($property)) {
                    throw new MapperParseException("Nested property paths are not allowed: {$property}");
                }
                if (!$this->isValidIdentifier($property)) {
                    throw new MapperParseException("Invalid field property '{$property}' in embeddableMap '{$id}'");
                }

                $map->addField(new FieldMapIr(
                    $tag,
                    $property,
                    $column,
                    $converter,
                    $cast,
                    $fieldReadAccess,
                    $fieldWriteAccess,
                    $getter,
                    $setter,
                    $required
                ));
                continue;
            }

            throw new MapperParseException("Unsupported tag in embeddableMap: <{$tag}>");
        }

        $constructorArgs ??= [];
        $map->setConstructorArgs($constructorArgs);
        $effectiveConstructorMode = $constructorMode ?? $mapper->getConstructorMode();
        if ($constructorArgs !== [] && $effectiveConstructorMode !== 'explicit') {
            throw new MapperParseException("embeddableMap '{$id}' constructor args require constructor=\"explicit\"");
        }
        if ($effectiveConstructorMode === 'explicit' && $constructorArgs === []) {
            throw new MapperParseException("embeddableMap '{$id}' constructor=\"explicit\" requires <constructor>");
        }
        foreach ($constructorArgs as $property) {
            if ($map->findField($property) === null) {
                throw new MapperParseException("Constructor property '{$property}' not found in embeddableMap '{$id}' fields");
            }
        }

        $mapper->addEmbeddableMap($map);
    }

    /**
     * @return array{column: string, cases: array<array-key, string>, default: string}
     */
    public function parseDiscriminator(DOMElement $node, string $resultMapId): array
    {
        $this->assertAllowedAttributes($node, ['column', 'default']);
        $column = $this->requireAttribute($node, 'column');
        if (!$this->isValidIdentifier($column)) {
            throw new MapperParseException("Invalid discriminator column '{$column}' in resultMap '{$resultMapId}'");
        }
        $default = $this->readOptionalNonEmptyAttribute($node, 'default')
            ?? ResultMapIr::DISCRIMINATOR_DEFAULT_ERROR;
        if (!in_array($default, [
            ResultMapIr::DISCRIMINATOR_DEFAULT_ERROR,
            ResultMapIr::DISCRIMINATOR_DEFAULT_BASE,
        ], true)) {
            throw new MapperParseException(
                "Unsupported discriminator default '{$default}' in resultMap '{$resultMapId}'"
            );
        }

        $cases = [];
        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName !== 'case') {
                throw new MapperParseException("Unsupported tag in discriminator: <{$child->nodeName}>");
            }
            $this->assertAllowedAttributes($child, ['value', 'resultMap']);
            $value = $this->requireAttribute($child, 'value');
            if ($value === '') {
                throw new MapperParseException("Empty discriminator case value in resultMap '{$resultMapId}'");
            }
            $target = $this->requireAttribute($child, 'resultMap');
            if (!$this->isValidIdentifier($target)) {
                throw new MapperParseException("Invalid discriminator resultMap '{$target}' in '{$resultMapId}'");
            }
            if (isset($cases[$value])) {
                throw new MapperParseException(
                    "Duplicate discriminator case '{$value}' in resultMap '{$resultMapId}'"
                );
            }
            $cases[$value] = $target;
        }
        if ($cases === []) {
            throw new MapperParseException("Discriminator requires at least one <case> in resultMap '{$resultMapId}'");
        }

        return [
            'column' => $column,
            'cases' => $cases,
            'default' => $default,
        ];
    }

    public function parsePropertyMap(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'type', 'access']);
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id)) {
            throw new MapperParseException("Invalid propertyMap id: {$id}");
        }
        $type = $this->requireAttribute($node, 'type');
        $this->assertValidPhpClassName($type, "propertyMap '{$id}'", 'propertyMap type');
        $access = $this->readOptionalNonEmptyAttribute($node, 'access') ?? PropertyMapIr::ACCESS_AUTO;
        $this->assertPropertyAccess($access, 'propertyMap');

        $map = new PropertyMapIr($id, $type, $access);

        $seen = [];
        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName !== 'property') {
                throw new MapperParseException("Unsupported tag in propertyMap: <{$child->nodeName}>");
            }
            $this->assertAllowedAttributes($child, ['name', 'access', 'method', 'converter', 'cast', 'secret']);
            $name = $this->requireAttribute($child, 'name');
            if (!$this->isValidIdentifier($name) || $this->isNestedProperty($name)) {
                throw new MapperParseException("Invalid property name '{$name}' in <propertyMap>");
            }
            if (isset($seen[$name])) {
                throw new MapperParseException("Duplicate property '{$name}' in <propertyMap>");
            }
            $seen[$name] = true;

            $propAccess = $this->readOptionalNonEmptyAttribute($child, 'access');
            if ($propAccess !== null) {
                $this->assertPropertyAccess($propAccess, 'property');
            }
            $method = $this->readOptionalNonEmptyAttribute($child, 'method');
            if ($method !== null && !$this->isValidIdentifier($method)) {
                throw new MapperParseException("Invalid property method '{$method}' for '{$name}' in <propertyMap>");
            }
            if ($propAccess === PropertyMapIr::ACCESS_METHOD && $method === null) {
                throw new MapperParseException("property access=\"method\" requires method in <propertyMap>");
            }
            if ($propAccess !== PropertyMapIr::ACCESS_METHOD && $method !== null) {
                throw new MapperParseException("property method is only allowed with access=\"method\" in <propertyMap>");
            }
            $converter = $this->readOptionalNonEmptyAttribute($child, 'converter');
            $cast = $this->readOptionalNonEmptyAttribute($child, 'cast');
            $secret = $this->readOptionalBoolAttribute($child, 'secret') ?? false;
            $converter = $this->resolveSecretConverter(
                $mapper,
                $converter,
                $secret,
                "property '{$name}' in <propertyMap>"
            );
            if ($converter !== null) {
                $this->assertValidPhpClassName($converter, "property '{$name}' in <propertyMap>", 'converter');
            }
            if ($converter !== null && $cast !== null) {
                throw new MapperParseException("property cannot define both converter and cast in <propertyMap>");
            }
            if ($cast !== null && !$this->isSupportedCast($cast)) {
                throw new MapperParseException("Unsupported cast '{$cast}' in <propertyMap>");
            }

            $map->addProperty(new PropertyMapFieldIr($name, $propAccess, $method, $converter, $cast));
        }

        $mapper->addPropertyMap($map);
    }

    public function parseRelation(DOMElement $node, string $kind, ResultMapIr $ownerMap): ?RelationMapIr
    {
        return $this->relations->parse($node, $kind, $ownerMap);
    }

    private function assertIdStrategy(string $strategy, string $context): void
    {
        $allowed = [
            ResultMapIr::ID_STRATEGY_ASSIGNED,
            ResultMapIr::ID_STRATEGY_GENERATED,
        ];
        if (!in_array($strategy, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} idStrategy '{$strategy}'");
        }
    }

    private function assertPersistMissingId(string $mode, string $context): void
    {
        $allowed = [
            ResultMapIr::PERSIST_MISSING_ID_ERROR,
            ResultMapIr::PERSIST_MISSING_ID_INSERT,
        ];
        if (!in_array($mode, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} persistMissingId '{$mode}'");
        }
    }

    private function isSupportedResultMapCast(string $cast): bool
    {
        return $this->isSupportedCast($cast);
    }

    private function isSupportedCast(string $cast): bool
    {
        if (in_array($cast, ['int', 'float', 'string', 'bool'], true)) {
            return true;
        }
        if ($this->isStrictCast($cast)) {
            return true;
        }
        if ($this->isEnumCast($cast)) {
            return true;
        }
        return $this->isClassCast($cast);
    }

    private function isClassCast(string $cast): bool
    {
        if (!str_starts_with($cast, 'class:')) {
            return false;
        }
        $spec = substr($cast, strlen('class:'));
        if ($spec === '') {
            return false;
        }
        $parts = explode('::', $spec, 2);
        $class = $parts[0];
        if (!$this->isValidClassName($class)) {
            return false;
        }
        $normalized = ltrim($class, '\\');
        $classParts = explode('\\', $normalized);
        $short = end($classParts) ?: '';
        if ($short === '' || $this->isReservedPhpIdentifier($short)) {
            return false;
        }
        if (isset($parts[1])) {
            $method = $parts[1];
            return $method !== '' && $this->isValidIdentifier($method);
        }
        return true;
    }

    private function isStrictCast(string $cast): bool
    {
        if (!str_starts_with($cast, 'strict:')) {
            return false;
        }
        $type = substr($cast, strlen('strict:'));
        return in_array($type, ['int', 'float', 'string', 'bool'], true);
    }

    private function isEnumCast(string $cast): bool
    {
        if (!str_starts_with($cast, 'enum:')) {
            return false;
        }
        $spec = substr($cast, strlen('enum:'));
        if ($spec === '') {
            return false;
        }
        $parts = explode('::', $spec, 2);
        $class = $parts[0];
        if (!$this->isValidClassName($class)) {
            return false;
        }
        $normalized = ltrim($class, '\\');
        $classParts = explode('\\', $normalized);
        $short = end($classParts) ?: '';
        if ($short === '' || $this->isReservedPhpIdentifier($short)) {
            return false;
        }
        if (isset($parts[1])) {
            $method = $parts[1];
            return $method !== '' && $this->isValidIdentifier($method);
        }
        return true;
    }

    private function assertPropertyAccess(string $access, string $context): void
    {
        $allowed = [
            PropertyMapIr::ACCESS_AUTO,
            PropertyMapIr::ACCESS_GETTER,
            PropertyMapIr::ACCESS_PROPERTY,
            PropertyMapIr::ACCESS_REFLECTION,
            PropertyMapIr::ACCESS_METHOD,
        ];
        if (!in_array($access, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} access '{$access}'");
        }
    }

    private function resolveSecretConverter(
        MapperIr $mapper,
        ?string $converter,
        bool $secret,
        string $context
    ): ?string {
        if (!$secret) {
            return $converter;
        }
        if ($converter !== null) {
            return $converter;
        }
        $policyConverter = $mapper->getSecretConverter();
        if ($policyConverter === null) {
            throw new MapperParseException(
                "secret=\"true\" requires mapper secretConverter for {$context}"
            );
        }
        return $policyConverter;
    }
}
