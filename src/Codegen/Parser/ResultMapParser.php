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
use Archetype\Schema\Ir\ColumnSchemaIr;
use Archetype\Schema\Ir\IndexSchemaIr;
use Archetype\Schema\Ir\MapperSchemaIr;
use Archetype\Schema\Ir\TableSchemaIr;
use DOMElement;

final class ResultMapParser
{
    use MapperParserHelpers;

    private MapperSchemaIr $collectedSchema;

    public function __construct(
        private readonly ?string $fetchProfile = null,
    ) {
        $this->collectedSchema = new MapperSchemaIr();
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
                continue; // handled in extractTableSchema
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
            if (!$this->resultMapHasField($map, $property)) {
                throw new MapperParseException("Constructor property '{$property}' not found in resultMap '{$id}' fields");
            }
        }
        if ($idStrategy === ResultMapIr::ID_STRATEGY_GENERATED) {
            $idColumns = $this->resultMapIdColumns($map);
            if (count($idColumns) !== 1) {
                throw new MapperParseException(
                    "resultMap '{$id}' idStrategy=\"generated\" requires exactly one <id>"
                );
            }
        }

        $mapper->addResultMap($map);

        $tableSchema = $this->extractTableSchema($node, $id);
        if ($tableSchema !== null) {
            $this->collectedSchema->addTable($tableSchema);
        }
    }



    private function extractTableSchema(DOMElement $node, string $resultMapId): ?TableSchemaIr
    {
        $tableName = $this->readOptionalNonEmptyAttribute($node, 'table');
        if ($tableName === null) {
            return null;
        }

        $table = new TableSchemaIr($tableName);
        $pkColumns = [];

        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            $tag = $child->nodeName;

            if ($tag === FieldMapIr::KIND_ID || $tag === FieldMapIr::KIND_RESULT) {
                $column = $this->requireAttribute($child, 'column');
                $dbType = $this->readOptionalNonEmptyAttribute($child, 'dbType');
                if ($dbType === null) {
                    throw new MapperParseException(
                        "Field '{$column}' in resultMap '{$resultMapId}' requires dbType when table is declared"
                    );
                }
                $isId = $tag === FieldMapIr::KIND_ID;

                $rawNullable = $this->readOptionalNonEmptyAttribute($child, 'nullable');
                if ($rawNullable === null && !$isId) {
                    throw new MapperParseException(
                        "Field '{$column}' in resultMap '{$resultMapId}' requires nullable when table is declared"
                    );
                }
                $nullable = $isId && $rawNullable === null ? false : $this->parseBoolAttribute($rawNullable, 'nullable', $column, $resultMapId);

                $default = $this->readOptionalAttribute($child, 'default');
                $generated = ($this->readOptionalBoolAttribute($child, 'generated') ?? false);

                $table->addColumn(new ColumnSchemaIr(
                    $column,
                    $dbType,
                    $nullable,
                    $default !== null && $default !== '' ? $default : null,
                    $generated,
                    $isId,
                ));

                if ($isId) {
                    $pkColumns[] = $column;
                }
                continue;
            }

            if ($tag === 'index') {
                $this->assertAllowedAttributes($child, ['columns', 'unique', 'name']);
                $rawColumns = $this->requireAttribute($child, 'columns');
                $indexColumns = array_map('trim', explode(',', $rawColumns));
                $indexColumns = array_filter($indexColumns, static fn (string $c): bool => $c !== '');
                if ($indexColumns === []) {
                    throw new MapperParseException(
                        "Empty index columns in resultMap '{$resultMapId}'"
                    );
                }
                $unique = $this->readOptionalBoolAttribute($child, 'unique') ?? false;
                $indexName = $this->readOptionalNonEmptyAttribute($child, 'name');
                $table->addIndex(new IndexSchemaIr(array_values($indexColumns), $unique, $indexName));
            }
        }

        if ($pkColumns !== []) {
            $table->setPrimaryKey($pkColumns);
        }

        return $table;
    }

    private function parseBoolAttribute(string $value, string $attrName, string $column, string $resultMapId): bool
    {
        if ($value === 'true') {
            return true;
        }
        if ($value === 'false') {
            return false;
        }
        throw new MapperParseException(
            "Invalid {$attrName} value '{$value}' on column '{$column}' in resultMap '{$resultMapId}', expected 'true' or 'false'"
        );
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
            if (!$this->embeddableMapHasField($map, $property)) {
                throw new MapperParseException("Constructor property '{$property}' not found in embeddableMap '{$id}' fields");
            }
        }

        $mapper->addEmbeddableMap($map);
    }



    /**
     * @return array{column: string, cases: array<string, string>, default: string}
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
        $this->assertAllowedAttributes($node, [
            'property',
            'resultMap',
            'columnPrefix',
            'select',
            'column',
            'batch',
            'selectBatchId',
            'batchParam',
            'batchChunk',
            'insertBatch',
            'insertBatchParam',
            'deleteBatch',
            'deleteBatchParam',
            'updateBatch',
            'updateBatchParam',
            'collectionClass',
            'backref',
            'lazy',
            'fetchProfile',
            'ownership',
            'deleteMode',
            'detach',
            'detachBatch',
            'detachBatchParam',
            'link',
            'unlink',
            'unlinkByOwner',
            'orphanRemoval',
            'orphanRemovalByOwner',
            'insertOrder',
            'cacheUsage',
            'cacheRegion',
        ]);
        $property = $this->requireAttribute($node, 'property');
        $fetchProfileRaw = $this->readOptionalNonEmptyAttribute($node, 'fetchProfile');
        $fetchProfiles = null;
        if ($fetchProfileRaw !== null) {
            $parts = array_filter(array_map('trim', explode(',', $fetchProfileRaw)), static fn(string $part): bool => $part !== '');
            if ($parts === []) {
                throw new MapperParseException("Invalid fetchProfile value: {$fetchProfileRaw}");
            }
            foreach ($parts as $part) {
                if (!$this->isValidIdentifier($part)) {
                    throw new MapperParseException("Invalid fetchProfile value: {$part}");
                }
            }
            $fetchProfiles = array_values(array_unique($parts));
        }
        if ($fetchProfiles !== null) {
            if ($this->fetchProfile === null || !in_array($this->fetchProfile, $fetchProfiles, true)) {
                return null;
            }
        }
        $rawCacheUsage = $this->readOptionalNonEmptyAttribute($node, 'cacheUsage');
        $cacheUsage = $this->normalizeResultMapCacheUsage(
            $rawCacheUsage,
            "relation '{$ownerMap->getId()}.{$property}'"
        );
        $cacheRegion = $this->readOptionalNonEmptyAttribute($node, 'cacheRegion');
        $resultMap = $this->readOptionalAttribute($node, 'resultMap');
        $selectId = $this->readOptionalAttribute($node, 'select');
        $columnPrefix = $this->readOptionalAttribute($node, 'columnPrefix');
        $column = $this->readOptionalAttribute($node, 'column');
        $selectBatchId = $this->readOptionalNonEmptyAttribute($node, 'selectBatchId');
        $batchParam = $this->readOptionalNonEmptyAttribute($node, 'batchParam');
        $batchChunkRaw = $this->readOptionalNonEmptyAttribute($node, 'batchChunk');
        $insertBatchId = $this->readOptionalNonEmptyAttribute($node, 'insertBatch');
        $insertBatchParam = $this->readOptionalNonEmptyAttribute($node, 'insertBatchParam');
        $deleteBatchId = $this->readOptionalNonEmptyAttribute($node, 'deleteBatch');
        $deleteBatchParam = $this->readOptionalNonEmptyAttribute($node, 'deleteBatchParam');
        $updateBatchId = $this->readOptionalNonEmptyAttribute($node, 'updateBatch');
        $updateBatchParam = $this->readOptionalNonEmptyAttribute($node, 'updateBatchParam');
        $collectionClass = $this->readOptionalNonEmptyAttribute($node, 'collectionClass');
        $backref = $this->readOptionalNonEmptyAttribute($node, 'backref');
        $lazy = $this->readOptionalBoolAttribute($node, 'lazy') ?? false;
        $ownership = $this->readOptionalNonEmptyAttribute($node, 'ownership')
            ?? RelationMapIr::OWNERSHIP_REFERENCE;
        $deleteMode = $this->readOptionalNonEmptyAttribute($node, 'deleteMode')
            ?? RelationMapIr::DELETE_MODE_CASCADE;
        $detachId = $this->readOptionalNonEmptyAttribute($node, 'detach');
        $detachBatchId = $this->readOptionalNonEmptyAttribute($node, 'detachBatch');
        $detachBatchParam = $this->readOptionalNonEmptyAttribute($node, 'detachBatchParam');
        $linkId = $this->readOptionalNonEmptyAttribute($node, 'link');
        $unlinkId = $this->readOptionalNonEmptyAttribute($node, 'unlink');
        $unlinkByOwnerId = $this->readOptionalNonEmptyAttribute($node, 'unlinkByOwner');
        $orphanRemoval = $this->readOptionalBoolAttribute($node, 'orphanRemoval') ?? false;
        $orphanRemovalByOwnerId = $this->readOptionalNonEmptyAttribute($node, 'orphanRemovalByOwner');
        $insertOrder = $this->readOptionalNonEmptyAttribute($node, 'insertOrder')
            ?? RelationMapIr::INSERT_ORDER_AFTER;
        $batchChunk = null;
        if ($batchChunkRaw !== null) {
            if (!ctype_digit($batchChunkRaw)) {
                throw new MapperParseException("Invalid batchChunk value: {$batchChunkRaw}");
            }
            $batchChunk = (int)$batchChunkRaw;
            if ($batchChunk <= 0) {
                throw new MapperParseException('batchChunk must be a positive integer');
            }
        }
        $hasDeleteMode = $node->hasAttribute('deleteMode');
        $hasDetach = $node->hasAttribute('detach');
        $hasDetachBatch = $node->hasAttribute('detachBatch');
        $hasDetachBatchParam = $node->hasAttribute('detachBatchParam');
        $hasLink = $node->hasAttribute('link');
        $hasUnlink = $node->hasAttribute('unlink');
        $hasUnlinkByOwner = $node->hasAttribute('unlinkByOwner');
        $hasOrphanRemoval = $node->hasAttribute('orphanRemoval');
        $hasOrphanRemovalByOwner = $node->hasAttribute('orphanRemovalByOwner');
        $hasInsertOrder = $node->hasAttribute('insertOrder');
        $hasInsertBatch = $node->hasAttribute('insertBatch');
        $hasInsertBatchParam = $node->hasAttribute('insertBatchParam');
        $hasDeleteBatch = $node->hasAttribute('deleteBatch');
        $hasDeleteBatchParam = $node->hasAttribute('deleteBatchParam');
        $hasUpdateBatch = $node->hasAttribute('updateBatch');
        $hasUpdateBatchParam = $node->hasAttribute('updateBatchParam');
        $hasBatchChunk = $node->hasAttribute('batchChunk');
        if ($batchParam !== null && !$this->isValidIdentifier($batchParam)) {
            throw new MapperParseException("Invalid batchParam name: {$batchParam}");
        }
        if ($insertBatchParam !== null && !$this->isValidIdentifier($insertBatchParam)) {
            throw new MapperParseException("Invalid insertBatchParam name: {$insertBatchParam}");
        }
        if ($deleteBatchParam !== null && !$this->isValidIdentifier($deleteBatchParam)) {
            throw new MapperParseException("Invalid deleteBatchParam name: {$deleteBatchParam}");
        }
        if ($updateBatchParam !== null && !$this->isValidIdentifier($updateBatchParam)) {
            throw new MapperParseException("Invalid updateBatchParam name: {$updateBatchParam}");
        }
        if ($detachBatchParam !== null && !$this->isValidIdentifier($detachBatchParam)) {
            throw new MapperParseException("Invalid detachBatchParam name: {$detachBatchParam}");
        }
        if ($hasUnlink && $unlinkId === null) {
            throw new MapperParseException('unlink requires a statement id');
        }
        if ($hasUnlinkByOwner && $unlinkByOwnerId === null) {
            throw new MapperParseException('unlinkByOwner requires a statement id');
        }
        if ($backref !== null && !$this->isValidIdentifier($backref)) {
            throw new MapperParseException("Invalid backref name: {$backref}");
        }
        if ($collectionClass !== null) {
            $this->assertValidPhpClassName($collectionClass, "relation '{$property}'", 'collectionClass');
        }
        $selectParamMap = null;
        if ($column !== null && $this->looksLikeColumnMap($column)) {
            $selectParamMap = $this->parseColumnMap($column, $node);
            $column = null;
        }
        $hasBatch = $node->hasAttribute('batch');
        $selectBatch = $this->readOptionalBoolAttribute($node, 'batch') ?? false;

        if ($this->isNestedProperty($property)) {
            throw new MapperParseException("Nested property paths are not allowed: {$property}");
        }
        if (!$this->isValidIdentifier($property)) {
            throw new MapperParseException("Invalid relation property '{$property}'");
        }
        if ($cacheRegion !== null && $cacheUsage === null) {
            throw new MapperParseException("cacheRegion requires cacheUsage in relation '{$ownerMap->getId()}.{$property}'");
        }
        if ($cacheUsage !== null && $cacheRegion === null) {
            $cacheRegion = $ownerMap->getType() . '.' . $property;
        }

        if ($resultMap === null && $selectId === null) {
            throw new MapperParseException('association/collection requires resultMap or select');
        }
        if ($hasBatch && $selectId === null) {
            throw new MapperParseException('batch is only allowed for association/collection with select');
        }
        if ($selectBatchId !== null && $selectId === null) {
            throw new MapperParseException('selectBatchId is only allowed for association/collection with select');
        }
        if ($selectBatchId !== null && !$selectBatch) {
            throw new MapperParseException('selectBatchId is only allowed when batch="true"');
        }
        if ($batchParam !== null && !$selectBatch) {
            throw new MapperParseException('batchParam is only allowed when batch="true"');
        }
        if ($hasInsertBatchParam && $insertBatchId === null) {
            throw new MapperParseException('insertBatchParam is only allowed when insertBatch is set');
        }
        if ($hasDeleteBatchParam && $deleteBatchId === null) {
            throw new MapperParseException('deleteBatchParam is only allowed when deleteBatch is set');
        }
        if ($hasUpdateBatchParam && $updateBatchId === null) {
            throw new MapperParseException('updateBatchParam is only allowed when updateBatch is set');
        }
        if ($hasDetachBatchParam && $detachBatchId === null) {
            throw new MapperParseException('detachBatchParam is only allowed when detachBatch is set');
        }
        if ($selectParamMap !== null && $selectId === null) {
            throw new MapperParseException('column mapping is only allowed for association/collection with select');
        }
        if ($lazy && $selectId === null) {
            throw new MapperParseException('lazy is only allowed for association/collection with select');
        }
        if ($lazy && $selectBatch) {
            throw new MapperParseException('lazy is not allowed when batch="true"');
        }
        if ($collectionClass !== null && $kind !== RelationMapIr::KIND_COLLECTION) {
            throw new MapperParseException('collectionClass is only allowed for <collection>');
        }
        if ($lazy && $kind === RelationMapIr::KIND_COLLECTION && $collectionClass === null) {
            throw new MapperParseException('lazy collection requires collectionClass');
        }
        $this->assertOwnership($ownership, "relation '{$property}'");
        $batchChunkSelect = $selectBatch;
        if ($ownership === RelationMapIr::OWNERSHIP_OWNED) {
            if ($hasDeleteMode) {
                $this->assertDeleteMode($deleteMode, "relation '{$property}'");
            }
            if ($hasDetach && $deleteMode !== RelationMapIr::DELETE_MODE_DETACH) {
                throw new MapperParseException('detach is only allowed for deleteMode="detach"');
            }
            if ($hasDetachBatch && $deleteMode !== RelationMapIr::DELETE_MODE_DETACH) {
                throw new MapperParseException('detachBatch is only allowed for deleteMode="detach"');
            }
            if ($hasDeleteBatch && $deleteMode === RelationMapIr::DELETE_MODE_DETACH) {
                throw new MapperParseException('deleteBatch is not allowed for deleteMode="detach"');
            }
            if ($hasOrphanRemoval && $kind !== RelationMapIr::KIND_COLLECTION) {
                throw new MapperParseException('orphanRemoval is only allowed for <collection>');
            }
            if ($hasOrphanRemovalByOwner && $kind !== RelationMapIr::KIND_COLLECTION) {
                throw new MapperParseException('orphanRemovalByOwner is only allowed for <collection>');
            }
            if ($hasInsertOrder) {
                $this->assertInsertOrder($insertOrder, "relation '{$property}'");
            }
            if ($hasInsertBatch && $kind !== RelationMapIr::KIND_COLLECTION) {
                throw new MapperParseException('insertBatch is only allowed for <collection>');
            }
            if ($hasDeleteBatch && $kind !== RelationMapIr::KIND_COLLECTION) {
                throw new MapperParseException('deleteBatch is only allowed for <collection>');
            }
            if ($hasUpdateBatch && $kind !== RelationMapIr::KIND_COLLECTION) {
                throw new MapperParseException('updateBatch is only allowed for <collection>');
            }
            if ($hasDetachBatch && $kind !== RelationMapIr::KIND_COLLECTION) {
                throw new MapperParseException('detachBatch is only allowed for <collection>');
            }
            if ($hasBatchChunk && $kind !== RelationMapIr::KIND_COLLECTION && !$batchChunkSelect) {
                throw new MapperParseException('batchChunk is only allowed for <collection>');
            }
        } else {
            if ($hasDeleteMode) {
                throw new MapperParseException('deleteMode is only allowed for ownership="owned"');
            }
            if ($hasDetach) {
                throw new MapperParseException('detach is only allowed for ownership="owned"');
            }
            if ($hasDetachBatch) {
                throw new MapperParseException('detachBatch is only allowed for ownership="owned" collections');
            }
            if ($hasOrphanRemoval) {
                throw new MapperParseException('orphanRemoval is only allowed for ownership="owned" collections');
            }
            if ($hasOrphanRemovalByOwner) {
                throw new MapperParseException('orphanRemovalByOwner is only allowed for ownership="owned" collections');
            }
            if ($hasInsertOrder) {
                throw new MapperParseException('insertOrder is only allowed for ownership="owned"');
            }
            if ($hasInsertBatch) {
                throw new MapperParseException('insertBatch is only allowed for ownership="owned" collections');
            }
            if ($hasDeleteBatch) {
                throw new MapperParseException('deleteBatch is only allowed for ownership="owned" collections');
            }
            if ($hasUpdateBatch) {
                throw new MapperParseException('updateBatch is only allowed for ownership="owned" collections');
            }
            if ($hasBatchChunk && !$batchChunkSelect) {
                throw new MapperParseException('batchChunk is only allowed for ownership="owned" collections');
            }
        }
        if ($ownership === RelationMapIr::OWNERSHIP_LINK) {
            if ($linkId === null) {
                throw new MapperParseException('link is required for ownership="link"');
            }
        } else {
            if ($hasLink) {
                throw new MapperParseException('link is only allowed for ownership="link"');
            }
            if ($hasUnlink) {
                throw new MapperParseException('unlink is only allowed for ownership="link"');
            }
            if ($hasUnlinkByOwner) {
                throw new MapperParseException('unlinkByOwner is only allowed for ownership="link"');
            }
        }
        if ($hasBatchChunk && !$batchChunkSelect
            && $insertBatchId === null && $deleteBatchId === null && $updateBatchId === null && $detachBatchId === null
        ) {
            throw new MapperParseException('batchChunk is only allowed when a batch operation is configured');
        }
        if ($hasOrphanRemovalByOwner && !$orphanRemoval) {
            throw new MapperParseException('orphanRemovalByOwner requires orphanRemoval="true"');
        }
        if ($selectId !== null) {
            if ($columnPrefix !== null) {
                throw new MapperParseException('columnPrefix is not allowed for association/collection with select');
            }
            if ($column === null && $selectParamMap === null) {
                throw new MapperParseException('association/collection with select requires column');
            }
            if ($column !== null) {
                if (!$this->isValidIdentifier($column)) {
                    throw new MapperParseException("Invalid association/collection column: {$column}");
                }
            }
        } elseif ($column !== null) {
            throw new MapperParseException('column is only allowed for association/collection with select');
        }
        if ($selectBatch && $selectParamMap !== null && count($selectParamMap) > 1 && $selectBatchId === null) {
            throw new MapperParseException('batch with composite column map requires selectBatchId');
        }
        if ($updateBatchId !== null && $resultMap === null) {
            throw new MapperParseException('updateBatch is only allowed for association/collection with resultMap');
        }
        if ($insertBatchId !== null && $resultMap === null) {
            throw new MapperParseException('insertBatch is only allowed for association/collection with resultMap');
        }
        if ($deleteBatchId !== null && $resultMap === null) {
            throw new MapperParseException('deleteBatch is only allowed for association/collection with resultMap');
        }
        if ($detachBatchId !== null && $resultMap === null) {
            throw new MapperParseException('detachBatch is only allowed for association/collection with resultMap');
        }

        return new RelationMapIr(
            $kind,
            $property,
            $resultMap,
            $columnPrefix,
            $selectId,
            $column,
            $selectParamMap,
            $selectBatch,
            $selectBatchId,
            $batchParam,
            $collectionClass,
            $backref,
            $lazy,
            $ownership,
            $deleteMode,
            $detachId,
            $detachBatchId,
            $detachBatchParam,
            $linkId,
            $unlinkId,
            $unlinkByOwnerId,
            $orphanRemoval,
            $orphanRemovalByOwnerId,
            $insertOrder,
            $insertBatchId,
            $insertBatchParam,
            $deleteBatchId,
            $deleteBatchParam,
            $updateBatchId,
            $updateBatchParam,
            $batchChunk,
            $cacheUsage,
            $cacheRegion
        );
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



    private function normalizeResultMapCacheUsage(?string $raw, string $context): ?string
    {
        if ($raw === null) {
            return null;
        }

        $normalized = strtolower(str_replace(['-', ' '], '_', trim($raw)));
        if (str_starts_with($normalized, 'cache_')) {
            $normalized = substr($normalized, 6);
        }

        return match ($normalized) {
            ResultMapIr::CACHE_USAGE_READ_ONLY,
            ResultMapIr::CACHE_USAGE_NONSTRICT_READ_WRITE,
            ResultMapIr::CACHE_USAGE_READ_WRITE => $normalized,
            default => throw new MapperParseException(
                "Unsupported cacheUsage '{$raw}' in {$context}. Allowed: read_only, nonstrict_read_write, read_write."
            ),
        };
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



    /**
     * @return array<string, string>
     */
    private function parseColumnMap(string $raw, DOMElement $node): array
    {
        $raw = trim($raw);
        if (!str_starts_with($raw, '{') || !str_ends_with($raw, '}')) {
            throw new MapperParseException("Invalid column mapping in <{$node->nodeName}>");
        }
        $inner = trim(substr($raw, 1, -1));
        if ($inner === '') {
            throw new MapperParseException("Column mapping is empty in <{$node->nodeName}>");
        }

        $map = [];
        $pairs = explode(',', $inner);
        foreach ($pairs as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                throw new MapperParseException("Invalid column mapping in <{$node->nodeName}>");
            }
            $parts = array_map('trim', explode('=', $pair));
            if (count($parts) !== 2) {
                throw new MapperParseException("Invalid column mapping pair '{$pair}' in <{$node->nodeName}>");
            }
            [$param, $column] = $parts;
            if (!$this->isValidIdentifier($param) || !$this->isValidIdentifier($column)) {
                throw new MapperParseException("Invalid column mapping pair '{$pair}' in <{$node->nodeName}>");
            }
            if (isset($map[$param])) {
                throw new MapperParseException("Duplicate column mapping param '{$param}' in <{$node->nodeName}>");
            }
            $map[$param] = $column;
        }

        return $map;
    }



    private function resultMapHasField(ResultMapIr $map, string $property): bool
    {
        foreach ($map->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return true;
            }
        }
        foreach ($map->getEmbeddables() as $embeddable) {
            if ($embeddable->getProperty() === $property) {
                return true;
            }
        }
        return false;
    }



    private function embeddableMapHasField(EmbeddableMapIr $map, string $property): bool
    {
        foreach ($map->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return true;
            }
        }
        return false;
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



    private function assertOwnership(string $ownership, string $context): void
    {
        $allowed = [
            RelationMapIr::OWNERSHIP_OWNED,
            RelationMapIr::OWNERSHIP_REFERENCE,
            RelationMapIr::OWNERSHIP_LINK,
        ];
        if (!in_array($ownership, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} ownership '{$ownership}'");
        }
    }



    private function assertDeleteMode(string $mode, string $context): void
    {
        $allowed = [
            RelationMapIr::DELETE_MODE_CASCADE,
            RelationMapIr::DELETE_MODE_DETACH,
        ];
        if (!in_array($mode, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} deleteMode '{$mode}'");
        }
    }



    private function assertInsertOrder(string $order, string $context): void
    {
        $allowed = [
            RelationMapIr::INSERT_ORDER_AFTER,
            RelationMapIr::INSERT_ORDER_BEFORE,
        ];
        if (!in_array($order, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} insertOrder '{$order}'");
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

    private function looksLikeColumnMap(string $value): bool
    {
        $value = trim($value);
        return str_starts_with($value, '{');
    }
}
