<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\EmbeddableRefIr;
use Archetype\Codegen\Ir\CriteriaIr;
use Archetype\Codegen\Ir\CriteriaFieldIr;
use Archetype\Codegen\Ir\CriteriaSortIr;
use Archetype\Codegen\Ir\ProjectionIr;
use Archetype\Codegen\Ir\ProjectionFieldIr;
use Archetype\Codegen\Ir\ProjectionAggregateIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\PaginationFieldIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Ir\PropertyMapFieldIr;
use Archetype\Codegen\Ir\PropertyMapIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteEmbeddableIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Ir\Sql\SqlBindNode;
use Archetype\Codegen\Ir\Sql\SqlChooseNode;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTestExpr;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhenNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use DOMDocument;
use DOMElement;

final class MapperXmlParser
{
    private const int DEFAULT_MAX_MAPPER_XML_BYTES = 10485760; // 10 MiB

    /** @var array<string, DOMElement> */
    private array $sqlFragments = [];
    /** @var array<string, string> */
    private array $sqlFragmentCache = [];
    private ?string $fetchProfile = null;

    public function parseFile(
        string $path,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null
    ): MapperIr
    {
        $maxBytes = $this->maxMapperXmlBytes();
        $size = @filesize($path);
        if ($size !== false && $size > $maxBytes) {
            throw new MapperParseException("Mapper XML exceeds max size ({$size} bytes > {$maxBytes} bytes): {$path}");
        }
        $xml = @file_get_contents($path);
        if ($xml === false) {
            throw new MapperParseException("Failed to read XML file: {$path}");
        }
        if (strlen($xml) > $maxBytes) {
            $size = strlen($xml);
            throw new MapperParseException("Mapper XML exceeds max size ({$size} bytes > {$maxBytes} bytes): {$path}");
        }
        return $this->parseString($xml, $interfaceFqcn, $interfaceOverride, $profile, $fetchProfile);
    }

    public function parseString(
        string $xml,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null
    ): MapperIr
    {
        $maxBytes = $this->maxMapperXmlBytes();
        if (strlen($xml) > $maxBytes) {
            $size = strlen($xml);
            throw new MapperParseException("Mapper XML exceeds max size ({$size} bytes > {$maxBytes} bytes)");
        }

        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = false;
        // Defense-in-depth: keep entity loading/substitution disabled even if defaults change.
        $doc->resolveExternals = false;
        $doc->substituteEntities = false;
        $doc->validateOnParse = false;

        $prevUseErrors = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xml, LIBXML_NOBLANKS | LIBXML_NOCDATA | LIBXML_NONET);
        $errors = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (!$loaded) {
            $msg = $errors ? trim($errors[0]->message) : 'Unknown XML parse error';
            throw new MapperParseException("Invalid XML: {$msg}");
        }

        // DTD/DOCTYPE is not required for Archetype mappers; reject to avoid XXE class issues.
        if ($doc->doctype !== null) {
            throw new MapperParseException('DOCTYPE is not allowed in mapper XML');
        }

        $root = $doc->documentElement;
        if (!$root || $root->nodeName !== 'mapper') {
            throw new MapperParseException('Root element must be <mapper>');
        }

        $this->fetchProfile = $fetchProfile;

        $this->assertAllowedAttributes($root, [
            'namespace',
            'interface',
            'name',
            'classPrefix',
            'readAccess',
            'writeAccess',
            'assign',
            'textSubstitution',
            'constructor',
            'softDeleteColumn',
            'globalFilter',
            'tenantColumn',
            'tenantParam',
            'secretConverter',
            'auditCreatedAtColumn',
            'auditUpdatedAtColumn',
            'auditCreatedByColumn',
            'auditUpdatedByColumn',
            'auditActorParam',
        ]);
        $namespace = $this->normalizeNamespace($this->requireAttribute($root, 'namespace'));
        $interfaceFromXml = $root->getAttribute('interface') ?: null;
        $nameFromXml = $this->readOptionalNonEmptyAttribute($root, 'name');
        $classPrefixFromXml = $this->readOptionalNonEmptyAttribute($root, 'classPrefix');
        $readAccess = $this->readOptionalNonEmptyAttribute($root, 'readAccess');
        $writeAccess = $this->readOptionalNonEmptyAttribute($root, 'writeAccess');
        $assignAccess = $this->readOptionalNonEmptyAttribute($root, 'assign');
        $textSubstitution = $this->readOptionalNonEmptyAttribute($root, 'textSubstitution');
        $constructorMode = $this->readOptionalNonEmptyAttribute($root, 'constructor');
        $softDeleteColumn = $this->readOptionalNonEmptyAttribute($root, 'softDeleteColumn');
        $globalFilter = $this->readOptionalNonEmptyAttribute($root, 'globalFilter');
        $tenantColumn = $this->readOptionalNonEmptyAttribute($root, 'tenantColumn');
        $tenantParam = $this->readOptionalNonEmptyAttribute($root, 'tenantParam');
        $secretConverter = $this->readOptionalNonEmptyAttribute($root, 'secretConverter');
        $auditCreatedAtColumn = $this->readOptionalNonEmptyAttribute($root, 'auditCreatedAtColumn');
        $auditUpdatedAtColumn = $this->readOptionalNonEmptyAttribute($root, 'auditUpdatedAtColumn');
        $auditCreatedByColumn = $this->readOptionalNonEmptyAttribute($root, 'auditCreatedByColumn');
        $auditUpdatedByColumn = $this->readOptionalNonEmptyAttribute($root, 'auditUpdatedByColumn');
        $auditActorParam = $this->readOptionalNonEmptyAttribute($root, 'auditActorParam');
        if ($readAccess !== null) {
            $this->assertReadAccess($readAccess, 'mapper');
        }
        if ($writeAccess !== null) {
            $this->assertWriteAccess($writeAccess, 'mapper');
        }
        if ($assignAccess !== null) {
            $this->assertAssignAccess($assignAccess, 'mapper');
        }
        if ($textSubstitution !== null) {
            $this->assertTextSubstitution($textSubstitution, 'mapper');
        }
        if ($constructorMode !== null) {
            $this->assertConstructorMode($constructorMode, 'mapper');
        }
        if ($softDeleteColumn !== null) {
            $this->assertPolicyColumn($softDeleteColumn, 'mapper');
        }
        if ($globalFilter !== null) {
            $this->assertGlobalFilterClause($globalFilter, 'mapper');
        }
        if ($tenantColumn !== null) {
            $this->assertPolicyColumn($tenantColumn, 'mapper', 'tenantColumn');
        }
        if ($tenantParam !== null && !$this->isValidIdentifier($tenantParam)) {
            throw new MapperParseException("Invalid tenantParam '{$tenantParam}' in mapper");
        }
        if ($secretConverter !== null) {
            $this->assertValidPhpClassName($secretConverter, 'mapper', 'secretConverter');
        }
        if ($auditCreatedAtColumn !== null) {
            $this->assertPolicyColumn($auditCreatedAtColumn, 'mapper', 'auditCreatedAtColumn');
        }
        if ($auditUpdatedAtColumn !== null) {
            $this->assertPolicyColumn($auditUpdatedAtColumn, 'mapper', 'auditUpdatedAtColumn');
        }
        if ($auditCreatedByColumn !== null) {
            $this->assertPolicyColumn($auditCreatedByColumn, 'mapper', 'auditCreatedByColumn');
        }
        if ($auditUpdatedByColumn !== null) {
            $this->assertPolicyColumn($auditUpdatedByColumn, 'mapper', 'auditUpdatedByColumn');
        }
        if ($auditActorParam !== null && !$this->isValidIdentifier($auditActorParam)) {
            throw new MapperParseException("Invalid auditActorParam '{$auditActorParam}' in mapper");
        }

        if ($nameFromXml !== null && $classPrefixFromXml !== null && $nameFromXml !== $classPrefixFromXml) {
            throw new MapperParseException('Attributes name and classPrefix must match when both are set');
        }
        $classPrefix = $nameFromXml ?? $classPrefixFromXml;
        if ($classPrefix !== null) {
            $this->assertValidClassPrefix($classPrefix);
        }

        if ($interfaceOverride && $interfaceFqcn !== null) {
            $interfaceFromXml = $interfaceFqcn;
        } elseif ($interfaceFqcn !== null && $interfaceFromXml !== null && $interfaceFqcn !== $interfaceFromXml) {
            trigger_error(
                'Interface mismatch: XML attribute and parser argument differ; using XML value',
                E_USER_WARNING
            );
        }
        $interfaceFqcn ??= $interfaceFromXml;
        if ($interfaceFqcn !== null) {
            $this->assertValidPhpClassName($interfaceFqcn, 'mapper', 'interface');
        }

        $mapper = new MapperIr($namespace);
        $mapper->setProfile($profile);
        $mapper->setInterface($interfaceFqcn);
        $mapper->setClassPrefix($classPrefix);
        $mapper->setReadAccess($readAccess);
        $mapper->setWriteAccess($writeAccess);
        $mapper->setAssignAccess($assignAccess);
        $mapper->setTextSubstitution($textSubstitution);
        $mapper->setConstructorMode($constructorMode);
        $mapper->setSoftDeleteColumn($softDeleteColumn);
        $mapper->setGlobalFilter($globalFilter);
        $mapper->setTenantColumn($tenantColumn);
        $mapper->setTenantParam($tenantParam);
        $mapper->setSecretConverter($secretConverter);
        $mapper->setAuditCreatedAtColumn($auditCreatedAtColumn);
        $mapper->setAuditUpdatedAtColumn($auditUpdatedAtColumn);
        $mapper->setAuditCreatedByColumn($auditCreatedByColumn);
        $mapper->setAuditUpdatedByColumn($auditUpdatedByColumn);
        $mapper->setAuditActorParam($auditActorParam);

        $this->sqlFragments = [];
        $this->sqlFragmentCache = [];
        $this->collectSqlFragments($root);

        foreach ($root->childNodes as $node) {
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $node */
            $tag = $node->nodeName;
            if ($tag === 'sql') {
                continue;
            }
            if ($tag === 'resultMap') {
                $this->parseResultMap($node, $mapper);
                continue;
            }
            if ($tag === 'embeddableMap') {
                $this->parseEmbeddableMap($node, $mapper);
                continue;
            }
            if ($tag === 'propertyMap') {
                $this->parsePropertyMap($node, $mapper);
                continue;
            }
            if ($tag === 'writeMap') {
                $this->parseWriteMap($node, $mapper);
                continue;
            }
            if ($tag === 'criteria') {
                $this->parseCriteria($node, $mapper);
                continue;
            }
            if ($tag === 'projection') {
                $this->parseProjection($node, $mapper);
                continue;
            }
            if ($tag === 'pagination') {
                $this->parsePagination($node, $mapper);
                continue;
            }
            if (in_array($tag, [StatementIr::KIND_SELECT, StatementIr::KIND_INSERT, StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                $this->parseStatement($node, $mapper);
                continue;
            }
            throw new MapperParseException("Unsupported tag: <{$tag}>");
        }

        $this->validateMapper($mapper);
        $methodParams = [];
        if ($interfaceFqcn !== null) {
            $methodParams = $this->validateInterfaceParams($mapper, $interfaceFqcn);
        }
        $this->validateReturnTypes($mapper);
        $this->validateRelationSelectStatements($mapper, $methodParams);
        $this->validateRelationInsertBatchStatements($mapper, $methodParams);
        $this->validateRelationDeleteBatchStatements($mapper, $methodParams);
        $this->validateRelationDetachBatchStatements($mapper, $methodParams);
        $this->validateRelationUpdateBatchStatements($mapper, $methodParams);
        $this->validateRelationOrphanRemovalByOwnerStatements($mapper, $methodParams);
        $this->validateRelationUnlinkByOwnerStatements($mapper, $methodParams);

        return $mapper;
    }

    private function maxMapperXmlBytes(): int
    {
        $raw = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        if ($raw === false) {
            return self::DEFAULT_MAX_MAPPER_XML_BYTES;
        }
        $raw = trim($raw);
        if ($raw === '') {
            return self::DEFAULT_MAX_MAPPER_XML_BYTES;
        }
        $value = (int)$raw;
        if ($value <= 0) {
            return self::DEFAULT_MAX_MAPPER_XML_BYTES;
        }
        return $value;
    }

    private function parseResultMap(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, [
            'id',
            'type',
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
    }

    private function parseEmbeddableMap(DOMElement $node, MapperIr $mapper): void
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

    private function parseCriteria(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'resultMap']);
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id)) {
            throw new MapperParseException("Invalid criteria id: {$id}");
        }
        $resultMapId = $this->requireAttribute($node, 'resultMap');

        $criteria = new CriteriaIr($id, $resultMapId);
        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName === 'field') {
                $this->assertAllowedAttributes($child, ['name', 'column', 'ops']);
                $name = $this->requireAttribute($child, 'name');
                if (!$this->isValidIdentifier($name)) {
                    throw new MapperParseException("Invalid criteria field name: {$name}");
                }
                $column = $this->requireAttribute($child, 'column');
                $this->assertSqlIdentifier($column, "criteria '{$id}' field '{$name}'");
                $opsRaw = $this->requireAttribute($child, 'ops');
                $ops = array_filter(array_map('trim', explode(',', $opsRaw)), static fn(string $op): bool => $op !== '');
                if ($ops === []) {
                    throw new MapperParseException("criteria field '{$name}' requires ops");
                }
                $allowedOps = [
                    'eq', 'ne', 'gt', 'gte', 'lt', 'lte',
                    'like', 'in', 'between', 'isnull', 'isnotnull',
                ];
                $opsNormalized = [];
                foreach ($ops as $op) {
                    $op = strtolower($op);
                    if (!in_array($op, $allowedOps, true)) {
                        throw new MapperParseException("Unsupported criteria op '{$op}' for field '{$name}'");
                    }
                    if ($op === 'isnull') {
                        $opsNormalized[] = 'isNull';
                        continue;
                    }
                    if ($op === 'isnotnull') {
                        $opsNormalized[] = 'isNotNull';
                        continue;
                    }
                    $opsNormalized[] = $op;
                }
                $opsNormalized = array_values(array_unique($opsNormalized));
                $criteria->addField(new CriteriaFieldIr($name, $column, $opsNormalized));
                continue;
            }
            if ($child->nodeName === 'sort') {
                $this->assertAllowedAttributes($child, ['name', 'column']);
                $name = $this->requireAttribute($child, 'name');
                if (!$this->isValidIdentifier($name)) {
                    throw new MapperParseException("Invalid criteria sort name: {$name}");
                }
                $column = $this->requireAttribute($child, 'column');
                $this->assertSqlIdentifier($column, "criteria '{$id}' sort '{$name}'");
                $criteria->addSort(new CriteriaSortIr($name, $column));
                continue;
            }
            throw new MapperParseException("Unsupported tag in criteria: <{$child->nodeName}>");
        }

        $mapper->addCriteria($criteria);
    }

    private function parseProjection(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'resultMap']);
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id)) {
            throw new MapperParseException("Invalid projection id: {$id}");
        }
        $resultMapId = $this->readOptionalNonEmptyAttribute($node, 'resultMap');

        $projection = new ProjectionIr($id, $resultMapId);
        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName === 'field') {
                $this->assertAllowedAttributes($child, ['name', 'column']);
                $name = $this->requireAttribute($child, 'name');
                if (!$this->isValidIdentifier($name)) {
                    throw new MapperParseException("Invalid projection field name: {$name}");
                }
                $column = $this->requireAttribute($child, 'column');
                if ($column === '') {
                    throw new MapperParseException("projection field '{$name}' requires column");
                }
                $this->assertSqlIdentifier($column, "projection '{$id}' field '{$name}'");
                $projection->addField(new ProjectionFieldIr($name, $column));
                continue;
            }
            if (in_array($child->nodeName, ['count', 'sum', 'min', 'max', 'avg'], true)) {
                $this->assertAllowedAttributes($child, ['name', 'column']);
                $name = $this->requireAttribute($child, 'name');
                if (!$this->isValidIdentifier($name)) {
                    throw new MapperParseException("Invalid projection aggregate name: {$name}");
                }
                $column = $this->requireAttribute($child, 'column');
                if ($column === '') {
                    throw new MapperParseException("projection aggregate '{$name}' requires column");
                }
                $this->assertSqlIdentifierOrStar($column, "projection '{$id}' aggregate '{$name}'");
                $projection->addAggregate(new ProjectionAggregateIr($name, $child->nodeName, $column));
                continue;
            }
            throw new MapperParseException("Unsupported tag in projection: <{$child->nodeName}>");
        }

        $mapper->addProjection($projection);
    }

    private function parsePagination(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'mode']);
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id)) {
            throw new MapperParseException("Invalid pagination id: {$id}");
        }
        $mode = $this->readOptionalNonEmptyAttribute($node, 'mode') ?? PaginationIr::MODE_OFFSET;
        $mode = strtolower($mode);
        if (!in_array($mode, [PaginationIr::MODE_OFFSET, PaginationIr::MODE_KEYSET], true)) {
            throw new MapperParseException("Unsupported pagination mode '{$mode}'");
        }
        $pagination = new PaginationIr($id, $mode);

        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName !== 'field') {
                throw new MapperParseException("Unsupported tag in pagination: <{$child->nodeName}>");
            }
            $this->assertAllowedAttributes($child, ['name', 'column', 'dir']);
            $name = $this->requireAttribute($child, 'name');
            if (!$this->isValidIdentifier($name)) {
                throw new MapperParseException("Invalid pagination field name: {$name}");
            }
            $column = $this->requireAttribute($child, 'column');
            if ($column === '') {
                throw new MapperParseException("pagination field '{$name}' requires column");
            }
            $this->assertSqlIdentifier($column, "pagination '{$id}' field '{$name}'");
            $dir = $this->readOptionalNonEmptyAttribute($child, 'dir') ?? PaginationFieldIr::DIR_ASC;
            $dir = strtoupper($dir);
            if (!in_array($dir, [PaginationFieldIr::DIR_ASC, PaginationFieldIr::DIR_DESC], true)) {
                throw new MapperParseException("Unsupported pagination dir '{$dir}' for field '{$name}'");
            }
            $pagination->addField(new PaginationFieldIr($name, $column, $dir));
        }

        if ($mode === PaginationIr::MODE_OFFSET && $pagination->getFields() !== []) {
            throw new MapperParseException("pagination '{$id}' with mode=offset must not define fields");
        }
        if ($mode === PaginationIr::MODE_KEYSET && $pagination->getFields() === []) {
            throw new MapperParseException("pagination '{$id}' with mode=keyset requires at least one <field>");
        }

        $mapper->addPagination($pagination);
    }

    /**
     * @return array{column: string, cases: array<string, string>, default: string}
     */
    private function parseDiscriminator(DOMElement $node, string $resultMapId): array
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

    private function parsePropertyMap(DOMElement $node, MapperIr $mapper): void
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

    private function parseWriteMap(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'type', 'propertyMap']);
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id)) {
            throw new MapperParseException("Invalid writeMap id: {$id}");
        }
        $type = $this->requireAttribute($node, 'type');
        $this->assertValidPhpClassName($type, "writeMap '{$id}'", 'writeMap type');
        $propertyMapId = $this->readOptionalNonEmptyAttribute($node, 'propertyMap');

        $map = new WriteMapIr($id, $type, $propertyMapId);

        $seenProperties = [];
        $seenColumns = [];
        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName === 'field') {
                $this->assertAllowedAttributes($child, ['property', 'column', 'write']);
                $property = $this->requireAttribute($child, 'property');
                $column = $this->requireAttribute($child, 'column');
                if (!$this->isValidIdentifier($property) || $this->isNestedProperty($property)) {
                    throw new MapperParseException("Invalid writeMap property '{$property}'");
                }
                if (!$this->isValidIdentifier($column)) {
                    throw new MapperParseException("Invalid writeMap column '{$column}'");
                }
                if (isset($seenProperties[$property])) {
                    throw new MapperParseException("Duplicate writeMap property '{$property}'");
                }
                if (isset($seenColumns[$column])) {
                    throw new MapperParseException("Duplicate writeMap column '{$column}'");
                }
                $seenProperties[$property] = true;
                $seenColumns[$column] = true;

                $write = $this->readOptionalNonEmptyAttribute($child, 'write') ?? WriteFieldIr::WRITE_BOTH;
                if (!$this->isSupportedWriteMode($write)) {
                    throw new MapperParseException("Unsupported writeMap mode '{$write}'");
                }

                $map->addField(new WriteFieldIr($property, $column, $write));
                continue;
            }

            if ($child->nodeName === 'embeddable') {
                $this->assertAllowedAttributes($child, ['property', 'map', 'columnPrefix', 'write']);
                $property = $this->requireAttribute($child, 'property');
                if (!$this->isValidIdentifier($property) || $this->isNestedProperty($property)) {
                    throw new MapperParseException("Invalid writeMap property '{$property}'");
                }
                if (isset($seenProperties[$property])) {
                    throw new MapperParseException("Duplicate writeMap property '{$property}'");
                }
                $seenProperties[$property] = true;
                $mapId = $this->requireAttribute($child, 'map');
                $columnPrefix = $this->readOptionalAttribute($child, 'columnPrefix');
                $write = $this->readOptionalNonEmptyAttribute($child, 'write') ?? WriteFieldIr::WRITE_BOTH;
                if (!$this->isSupportedWriteMode($write)) {
                    throw new MapperParseException("Unsupported writeMap mode '{$write}'");
                }
                $map->addEmbeddable(new WriteEmbeddableIr($property, $mapId, $columnPrefix, $write));
                continue;
            }

            throw new MapperParseException("Unsupported tag in writeMap: <{$child->nodeName}>");
        }

        $mapper->addWriteMap($map);
    }

    private function parseRelation(DOMElement $node, string $kind, ResultMapIr $ownerMap): ?RelationMapIr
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

    private function parseStatement(DOMElement $node, MapperIr $mapper): void
    {
        $tag = $node->nodeName;

        $selectKeyNode = null;
        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName === 'selectKey') {
                if ($selectKeyNode !== null) {
                    throw new MapperParseException('Only one <selectKey> is allowed per <insert>');
                }
                $selectKeyNode = $child;
            }
        }
        if ($selectKeyNode !== null && $tag !== StatementIr::KIND_INSERT) {
            throw new MapperParseException('<selectKey> is only allowed inside <insert>');
        }

        $allowed = ['id', 'client', 'textSubstitution', 'profile', 'applyTenantScope'];
        $resultMapId = null;
        $selectResultType = null;
        $criteriaId = null;
        $projectionId = null;
        $paginationId = null;
        $insertKeyProperty = null;
        $insertKeyFromParam = null;
        $insertReturning = null;
        $writeMapId = null;
        $writeParam = null;
        $assignToParam = null;
        $bulkParam = null;
        $bulkChunk = null;
        $optimisticLock = null;
        $versionProperty = null;
        $lockMode = null;
        $lockWait = null;
        $upsertDialect = null;
        $upsertConflictColumns = [];
        $upsertUpdateColumns = [];
        $softDelete = null;
        $withDeletedParam = null;
        $policyScopeParam = null;
        $statementGlobalFilter = null;
        $applyGlobalFilter = true;
        $stream = false;
        $readOnly = false;
        $noIdentity = false;
        $resultCacheTtl = null;
        $resultCacheRegion = null;
        $resultCacheMode = StatementIr::RESULT_CACHE_MODE_NORMAL;
        $rawResultCacheMode = null;
        $resultCacheEvict = true;
        $rawResultCacheEvictRegions = null;
        $resultCacheEvictRegions = [];
        $applyTenantScope = true;
        $effectiveSoftDeleteColumn = null;
        $effectiveTenantColumn = null;
        $effectiveTenantParam = null;
        $effectiveGlobalFilters = [];
        $effectiveGlobalFilterParams = [];
        $effectiveAuditInsertColumns = [];
        $effectiveAuditInsertValues = [];
        $effectiveAuditUpdateAssignments = [];
        $effectiveAuditBindParams = [];

        if ($tag === StatementIr::KIND_SELECT) {
            $allowed[] = 'resultMap';
            $allowed[] = 'resultType';
            $allowed[] = 'lock';
            $allowed[] = 'lockWait';
            $allowed[] = 'stream';
            $allowed[] = 'readOnly';
            $allowed[] = 'noIdentity';
            $allowed[] = 'cacheTtl';
            $allowed[] = 'cacheRegion';
            $allowed[] = 'cacheMode';
            $allowed[] = 'criteria';
            $allowed[] = 'projection';
            $allowed[] = 'pagination';
            $allowed[] = 'softDelete';
            $allowed[] = 'withDeletedParam';
            $allowed[] = 'policyScopeParam';
            $allowed[] = 'globalFilter';
            $allowed[] = 'applyGlobalFilter';
            if ($node->hasAttribute('resultMap')) {
                $resultMapId = $this->requireAttribute($node, 'resultMap');
            }
            $selectResultType = $node->getAttribute('resultType') ?: null;
            if ($selectResultType !== null) {
                $selectResultType = trim($selectResultType);
                if ($selectResultType === '') {
                    $selectResultType = null;
                }
            }
            $lockMode = $this->readOptionalNonEmptyAttribute($node, 'lock');
            $lockWait = $this->readOptionalNonEmptyAttribute($node, 'lockWait');
            $stream = $this->readOptionalBoolAttribute($node, 'stream') ?? false;
            $readOnly = $this->readOptionalBoolAttribute($node, 'readOnly') ?? false;
            $noIdentity = $this->readOptionalBoolAttribute($node, 'noIdentity') ?? false;
            $resultCacheTtl = $this->parsePositiveIntAttribute($node, 'cacheTtl');
            $resultCacheRegion = $this->readOptionalNonEmptyAttribute($node, 'cacheRegion');
            $rawResultCacheMode = $this->readOptionalNonEmptyAttribute($node, 'cacheMode');
            $contextId = $node->getAttribute('id') !== '' ? $node->getAttribute('id') : '?';
            $resultCacheMode = $this->normalizeResultCacheMode($rawResultCacheMode, "<select id=\"{$contextId}\">");
            $softDelete = $this->readOptionalBoolAttribute($node, 'softDelete');
            $withDeletedParam = $this->readOptionalNonEmptyAttribute($node, 'withDeletedParam');
            if ($withDeletedParam !== null && !$this->isValidIdentifier($withDeletedParam)) {
                throw new MapperParseException("Invalid withDeletedParam name: {$withDeletedParam}");
            }
            $policyScopeParam = $this->readOptionalNonEmptyAttribute($node, 'policyScopeParam');
            if ($policyScopeParam !== null && !$this->isValidIdentifier($policyScopeParam)) {
                throw new MapperParseException("Invalid policyScopeParam name: {$policyScopeParam}");
            }
            $statementGlobalFilter = $this->readOptionalNonEmptyAttribute($node, 'globalFilter');
            if ($statementGlobalFilter !== null) {
                $contextId = $node->getAttribute('id') !== '' ? $node->getAttribute('id') : '?';
                $this->assertGlobalFilterClause($statementGlobalFilter, "<select id=\"{$contextId}\">");
            }
            $applyGlobalFilter = $this->readOptionalBoolAttribute($node, 'applyGlobalFilter') ?? true;
            $criteriaId = $this->readOptionalNonEmptyAttribute($node, 'criteria');
            if ($criteriaId !== null && !$this->isValidIdentifier($criteriaId)) {
                throw new MapperParseException("Invalid criteria name: {$criteriaId}");
            }
            $projectionId = $this->readOptionalNonEmptyAttribute($node, 'projection');
            if ($projectionId !== null && !$this->isValidIdentifier($projectionId)) {
                throw new MapperParseException("Invalid projection name: {$projectionId}");
            }
            $paginationId = $this->readOptionalNonEmptyAttribute($node, 'pagination');
            if ($paginationId !== null && !$this->isValidIdentifier($paginationId)) {
                throw new MapperParseException("Invalid pagination name: {$paginationId}");
            }
        } elseif ($tag === StatementIr::KIND_INSERT) {
            $allowed[] = 'keyProperty';
            $allowed[] = 'keyFromParam';
            $allowed[] = 'returning';
            $allowed[] = 'resultMap';
            $allowed[] = 'writeMap';
            $allowed[] = 'writeParam';
            $allowed[] = 'assignToParam';
            $allowed[] = 'bulkParam';
            $allowed[] = 'bulkChunk';
            $allowed[] = 'cacheEvict';
            $allowed[] = 'cacheEvictRegions';
            $allowed[] = 'upsert';
            $allowed[] = 'upsertConflict';
            $allowed[] = 'upsertUpdate';
        } elseif ($tag === StatementIr::KIND_UPDATE || $tag === StatementIr::KIND_DELETE) {
            $allowed[] = 'writeMap';
            $allowed[] = 'writeParam';
            $allowed[] = 'bulkParam';
            $allowed[] = 'bulkChunk';
            $allowed[] = 'cacheEvict';
            $allowed[] = 'cacheEvictRegions';
            if ($tag === StatementIr::KIND_UPDATE) {
                $allowed[] = 'optimisticLock';
                $allowed[] = 'versionProperty';
            }
        } elseif ($node->hasAttribute('resultMap')) {
            throw new MapperParseException("Attribute resultMap is only allowed for <select>");
        }

        $this->assertAllowedAttributes($node, $allowed);
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id)) {
            throw new MapperParseException("Invalid {$tag} id: {$id}");
        }
        $applyTenantScope = $this->readOptionalBoolAttribute($node, 'applyTenantScope') ?? true;
        $client = $node->getAttribute('client') ?: 'default';
        $profile = $this->readOptionalNonEmptyAttribute($node, 'profile');
        if ($profile !== null && !$this->isValidIdentifier($profile)) {
            throw new MapperParseException("Invalid profile name: {$profile}");
        }
        $textSubstitution = $this->readOptionalNonEmptyAttribute($node, 'textSubstitution');
        if ($textSubstitution !== null) {
            $this->assertTextSubstitution($textSubstitution, "{$tag} '{$id}'");
        }
        $effectiveTextSubstitution = $textSubstitution ?? $mapper->getTextSubstitution();
        if ($lockMode !== null) {
            $lockMode = strtolower($lockMode);
            if ($lockMode !== StatementIr::LOCK_UPDATE && $lockMode !== StatementIr::LOCK_SHARE) {
                throw new MapperParseException("Unsupported lock mode '{$lockMode}' for <select id=\"{$id}\">");
            }
        }
        if ($lockWait !== null) {
            if ($lockMode === null) {
                throw new MapperParseException("lockWait requires lock for <select id=\"{$id}\">");
            }
            $lockWait = strtolower(str_replace(['-', ' '], '_', $lockWait));
            if ($lockWait !== StatementIr::LOCK_WAIT_NOWAIT && $lockWait !== StatementIr::LOCK_WAIT_SKIP_LOCKED) {
                throw new MapperParseException("Unsupported lock wait '{$lockWait}' for <select id=\"{$id}\">");
            }
        }

        if ($tag === StatementIr::KIND_INSERT) {
            if ($node->hasAttribute('resultMap')) {
                $resultMapId = $this->requireAttribute($node, 'resultMap');
            }
            $writeMapId = $this->readOptionalNonEmptyAttribute($node, 'writeMap');
            $writeParam = $this->readOptionalNonEmptyAttribute($node, 'writeParam');
            $assignToParam = $this->readOptionalNonEmptyAttribute($node, 'assignToParam');
            $bulkParam = $this->readOptionalNonEmptyAttribute($node, 'bulkParam');
            if ($bulkParam !== null && !$this->isValidIdentifier($bulkParam)) {
                throw new MapperParseException("Invalid bulkParam name: {$bulkParam}");
            }
            $bulkChunk = $this->parsePositiveIntAttribute($node, 'bulkChunk');
            if ($bulkChunk !== null && $bulkParam === null) {
                throw new MapperParseException('bulkChunk requires bulkParam');
            }
            $resultCacheEvict = $this->readOptionalBoolAttribute($node, 'cacheEvict') ?? true;
            $rawResultCacheEvictRegions = $this->readOptionalNonEmptyAttribute($node, 'cacheEvictRegions');
            $upsertRaw = $this->readOptionalNonEmptyAttribute($node, 'upsert');
            if ($upsertRaw !== null) {
                $upsertDialect = $this->normalizeUpsertDialect($upsertRaw, $id);
                $upsertConflictColumns = $this->parseIdentifierList(
                    $this->readOptionalNonEmptyAttribute($node, 'upsertConflict'),
                    'upsertConflict'
                );
                if ($upsertConflictColumns === []) {
                    throw new MapperParseException("upsertConflict requires at least one column for <insert id=\"{$id}\">");
                }
                $upsertUpdateColumns = $this->parseIdentifierList(
                    $this->readOptionalNonEmptyAttribute($node, 'upsertUpdate'),
                    'upsertUpdate'
                );
            } elseif ($node->hasAttribute('upsertConflict') || $node->hasAttribute('upsertUpdate')) {
                throw new MapperParseException("upsertConflict/upsertUpdate require upsert for <insert id=\"{$id}\">");
            }
            $insertKeyProperty = $node->getAttribute('keyProperty') ?: null;
            if ($insertKeyProperty !== null) {
                $insertKeyProperty = trim($insertKeyProperty);
                if ($insertKeyProperty === '') {
                    $insertKeyProperty = null;
                }
            }
            $insertKeyFromParam = $node->getAttribute('keyFromParam') ?: null;
            if ($insertKeyFromParam !== null) {
                $insertKeyFromParam = trim($insertKeyFromParam);
                if ($insertKeyFromParam === '') {
                    $insertKeyFromParam = null;
                }
            }
            $insertReturning = $node->getAttribute('returning') ?: null;
            if ($insertReturning !== null) {
                $insertReturning = trim($insertReturning);
                if ($insertReturning === '') {
                    $insertReturning = null;
                }
            }
        } elseif ($tag === StatementIr::KIND_UPDATE || $tag === StatementIr::KIND_DELETE) {
            $writeMapId = $this->readOptionalNonEmptyAttribute($node, 'writeMap');
            $writeParam = $this->readOptionalNonEmptyAttribute($node, 'writeParam');
            $bulkParam = $this->readOptionalNonEmptyAttribute($node, 'bulkParam');
            if ($bulkParam !== null && !$this->isValidIdentifier($bulkParam)) {
                throw new MapperParseException("Invalid bulkParam name: {$bulkParam}");
            }
            $bulkChunk = $this->parsePositiveIntAttribute($node, 'bulkChunk');
            if ($bulkChunk !== null && $bulkParam === null) {
                throw new MapperParseException('bulkChunk requires bulkParam');
            }
            $resultCacheEvict = $this->readOptionalBoolAttribute($node, 'cacheEvict') ?? true;
            $rawResultCacheEvictRegions = $this->readOptionalNonEmptyAttribute($node, 'cacheEvictRegions');
            if ($tag === StatementIr::KIND_UPDATE) {
                $optimisticLock = $this->readOptionalBoolAttribute($node, 'optimisticLock');
                $versionProperty = $this->readOptionalNonEmptyAttribute($node, 'versionProperty');
                if ($versionProperty !== null && !$this->isValidIdentifier($versionProperty)) {
                    throw new MapperParseException("Invalid versionProperty name: {$versionProperty}");
                }
            }
        }

        $hasDynamic = false;
        $nodes = $this->buildSqlNodes($node, [], $selectKeyNode ? ['selectKey'] : [], true, $hasDynamic);
        $rawSql = $this->concatSqlNodes($nodes);

        if ($selectKeyNode !== null && ($insertKeyFromParam !== null || $insertKeyProperty !== null || $insertReturning !== null)) {
            throw new MapperParseException('selectKey attributes on <insert> are not allowed when <selectKey> exists');
        }
        if ($insertReturning !== null && $insertKeyFromParam !== null) {
            throw new MapperParseException('returning cannot be combined with keyFromParam');
        }
        if ($insertReturning !== null) {
            $this->assertReturningValue($insertReturning);
            if (preg_match('/\\breturning\\b/i', $rawSql) === 1) {
                throw new MapperParseException('returning attribute is not allowed when SQL already contains RETURNING');
            }
            if ($insertReturning === '*' && $insertKeyProperty !== null) {
                throw new MapperParseException('returning "*" cannot be combined with keyProperty');
            }
        }
        if ($tag === StatementIr::KIND_INSERT) {
            if ($resultMapId !== null && $insertReturning === null) {
                throw new MapperParseException('resultMap is only allowed for insert with returning="*"');
            }
            if ($resultMapId !== null && $insertReturning !== '*') {
                throw new MapperParseException('resultMap is only allowed for insert with returning="*"');
            }
            if ($assignToParam !== null && ($insertReturning !== '*' || $resultMapId === null)) {
                throw new MapperParseException('assignToParam requires returning="*" and resultMap');
            }
            if ($writeParam !== null && $writeMapId === null) {
                throw new MapperParseException('writeParam requires writeMap');
            }
            if ($bulkParam !== null) {
                if ($insertReturning !== null) {
                    throw new MapperParseException('bulk insert is not compatible with returning');
                }
                if ($selectKeyNode !== null || $insertKeyProperty !== null || $insertKeyFromParam !== null) {
                    throw new MapperParseException('bulk insert is not compatible with selectKey/keyProperty/keyFromParam');
                }
                if ($assignToParam !== null) {
                    throw new MapperParseException('bulk insert is not compatible with assignToParam');
                }
            }
            if ($upsertDialect !== null) {
                if ($selectKeyNode !== null || $insertKeyProperty !== null || $insertKeyFromParam !== null) {
                    throw new MapperParseException('upsert is not compatible with selectKey/keyProperty/keyFromParam');
                }
                if ($insertReturning !== null && $upsertDialect !== 'pg') {
                    throw new MapperParseException('returning with upsert is supported only for upsert="pg"');
                }
            }
            if ($rawResultCacheEvictRegions !== null && !$resultCacheEvict) {
                throw new MapperParseException(
                    "cacheEvictRegions requires cacheEvict=\"true\" in <{$tag} id=\"{$id}\">"
                );
            }
            $resultCacheEvictRegions = $this->parseRegionList(
                $rawResultCacheEvictRegions,
                'cacheEvictRegions',
                "<{$tag} id=\"{$id}\">"
            );
        } elseif ($tag === StatementIr::KIND_UPDATE || $tag === StatementIr::KIND_DELETE) {
            if ($writeParam !== null && $writeMapId === null) {
                throw new MapperParseException('writeParam requires writeMap');
            }
            if ($rawResultCacheEvictRegions !== null && !$resultCacheEvict) {
                throw new MapperParseException(
                    "cacheEvictRegions requires cacheEvict=\"true\" in <{$tag} id=\"{$id}\">"
                );
            }
            $resultCacheEvictRegions = $this->parseRegionList(
                $rawResultCacheEvictRegions,
                'cacheEvictRegions',
                "<{$tag} id=\"{$id}\">"
            );
            if ($tag === StatementIr::KIND_UPDATE && $versionProperty !== null && $optimisticLock !== true) {
                throw new MapperParseException('versionProperty requires optimisticLock="true"');
            }
        }

        $mapperTenantColumn = $mapper->getTenantColumn();
        $mapperTenantParam = $mapper->getTenantParam();
        if ($applyTenantScope && $mapperTenantColumn !== null && $mapperTenantParam !== null) {
            $effectiveTenantColumn = $mapperTenantColumn;
            $effectiveTenantParam = $mapperTenantParam;
        }

        if ($tag === StatementIr::KIND_SELECT) {
            if ($selectResultType !== null && $resultMapId !== null) {
                throw new MapperParseException('resultType cannot be combined with resultMap');
            }
            if ($stream && $selectResultType === 'array') {
                throw new MapperParseException('stream select is not allowed with resultType="array"');
            }
            if ($resultCacheTtl !== null && $stream) {
                throw new MapperParseException("cacheTtl is not allowed with stream select in <select id=\"{$id}\">");
            }
            if ($resultCacheTtl !== null && $lockMode !== null) {
                throw new MapperParseException("cacheTtl is not allowed with lock select in <select id=\"{$id}\">");
            }
            if ($resultCacheRegion !== null && $resultCacheTtl === null) {
                throw new MapperParseException("cacheRegion requires cacheTtl in <select id=\"{$id}\">");
            }
            if ($rawResultCacheMode !== null && $resultCacheTtl === null) {
                throw new MapperParseException("cacheMode requires cacheTtl in <select id=\"{$id}\">");
            }
            if ($resultCacheTtl !== null && $resultCacheRegion === null) {
                $resultCacheRegion = $mapper->getNamespace();
            }
            if ($criteriaId !== null) {
                if ($selectResultType !== null) {
                    throw new MapperParseException('criteria is only allowed with resultMap select');
                }
                if ($resultMapId === null) {
                    throw new MapperParseException('criteria requires resultMap for select');
                }
            }
            if ($selectResultType !== null) {
                $this->assertSelectResultType($selectResultType);
            }

            $mapperSoftDeleteColumn = $mapper->getSoftDeleteColumn();
            if ($softDelete === true && $mapperSoftDeleteColumn === null) {
                throw new MapperParseException(
                    "softDelete=\"true\" requires mapper softDeleteColumn in <select id=\"{$id}\">"
                );
            }
            if ($softDelete !== false) {
                $effectiveSoftDeleteColumn = $mapperSoftDeleteColumn;
            }
            if ($withDeletedParam !== null && $effectiveSoftDeleteColumn === null) {
                throw new MapperParseException(
                    "withDeletedParam requires soft delete policy in <select id=\"{$id}\">"
                );
            }

            $globalFilterClauses = [];
            if ($applyGlobalFilter) {
                $mapperGlobalFilter = $mapper->getGlobalFilter();
                if ($mapperGlobalFilter !== null) {
                    $globalFilterClauses[] = $mapperGlobalFilter;
                }
            }
            if ($statementGlobalFilter !== null) {
                $globalFilterClauses[] = $statementGlobalFilter;
            }
            foreach ($globalFilterClauses as $rawGlobalFilter) {
                [$normalizedFilter, $filterParams] = $this->normalizeGlobalFilterClause(
                    $rawGlobalFilter,
                    "<select id=\"{$id}\">"
                );
                $effectiveGlobalFilters[] = $normalizedFilter;
                foreach ($filterParams as $filterParam) {
                    $effectiveGlobalFilterParams[] = $filterParam;
                }
            }

            $this->assertNoTopLevelSetOperatorWithAppendedWherePolicies(
                sql: $rawSql,
                statementId: $id,
                hasTenantScope: $effectiveTenantColumn !== null && $effectiveTenantParam !== null,
                hasSoftDelete: $effectiveSoftDeleteColumn !== null,
                hasPolicyScope: $policyScopeParam !== null,
                hasGlobalFilter: $effectiveGlobalFilters !== []
            );
        } elseif ($tag === StatementIr::KIND_INSERT || $tag === StatementIr::KIND_UPDATE) {
            $auditActorParam = $mapper->getAuditActorParam();
            $auditCreatedAtColumn = $mapper->getAuditCreatedAtColumn();
            $auditUpdatedAtColumn = $mapper->getAuditUpdatedAtColumn();
            $auditCreatedByColumn = $mapper->getAuditCreatedByColumn();
            $auditUpdatedByColumn = $mapper->getAuditUpdatedByColumn();

            if ($tag === StatementIr::KIND_INSERT) {
                if ($auditCreatedAtColumn !== null) {
                    $effectiveAuditInsertColumns[] = $auditCreatedAtColumn;
                    $effectiveAuditInsertValues[] = 'CURRENT_TIMESTAMP';
                }
                if ($auditUpdatedAtColumn !== null) {
                    $effectiveAuditInsertColumns[] = $auditUpdatedAtColumn;
                    $effectiveAuditInsertValues[] = 'CURRENT_TIMESTAMP';
                }
                if ($auditCreatedByColumn !== null && $auditActorParam !== null) {
                    $effectiveAuditInsertColumns[] = $auditCreatedByColumn;
                    $effectiveAuditInsertValues[] = ':' . $auditActorParam;
                    $effectiveAuditBindParams[] = $auditActorParam;
                }
                if ($auditUpdatedByColumn !== null && $auditActorParam !== null) {
                    $effectiveAuditInsertColumns[] = $auditUpdatedByColumn;
                    $effectiveAuditInsertValues[] = ':' . $auditActorParam;
                    $effectiveAuditBindParams[] = $auditActorParam;
                }
            }

            if ($tag === StatementIr::KIND_UPDATE) {
                if ($auditUpdatedAtColumn !== null) {
                    $effectiveAuditUpdateAssignments[] = $auditUpdatedAtColumn . ' = CURRENT_TIMESTAMP';
                }
                if ($auditUpdatedByColumn !== null && $auditActorParam !== null) {
                    $effectiveAuditUpdateAssignments[] = $auditUpdatedByColumn . ' = :' . $auditActorParam;
                    $effectiveAuditBindParams[] = $auditActorParam;
                }
            }
        }

        $selectKey = null;
        if ($selectKeyNode !== null) {
            $selectKey = $this->parseSelectKey($selectKeyNode, $effectiveTextSubstitution);
        } elseif ($insertKeyFromParam !== null) {
            $selectKey = new SelectKeyIr('', SelectKeyIr::ORDER_AFTER, null, [], [], $insertKeyProperty, null, $insertKeyFromParam);
        } elseif ($insertKeyProperty !== null) {
            $selectKey = new SelectKeyIr('', SelectKeyIr::ORDER_AFTER, null, [], [], $insertKeyProperty, null, null);
        }

        if ($nodes === []) {
            throw new MapperParseException("Empty SQL in <{$tag} id=\"{$id}\">");
        }
        if ($insertReturning !== null && $hasDynamic) {
            $nodes[] = new SqlTextNode(' RETURNING ' . $insertReturning, [], []);
        }

        [$params, $textParams, $testParams, $foreachCollections, $bindNames, $bindParams] = $this->collectSqlNodeParams($nodes);
        if ($effectiveGlobalFilterParams !== []) {
            $params = array_values(array_unique(array_merge($params, $effectiveGlobalFilterParams)));
        }
        $sql = '';
        $staticFromNodes = false;
        if ($hasDynamic) {
            $staticSql = $this->tryRenderStaticSql($nodes);
            if ($staticSql !== null) {
                $hasDynamic = false;
                $sql = $staticSql;
                $staticFromNodes = true;
            }
        }
        if (!$hasDynamic && $sql === '') {
            $sql = $this->normalizeSqlWhitespace($this->concatSqlNodes($nodes));
            if ($sql === '') {
                throw new MapperParseException("Empty SQL in <{$tag} id=\"{$id}\">");
            }
        }
        if ($bulkParam !== null) {
            if ($hasDynamic) {
                throw new MapperParseException("bulkParam is not supported with dynamic SQL in <{$tag} id=\"{$id}\">");
            }
            if ($textParams !== []) {
                throw new MapperParseException("bulkParam is not supported with text substitution in <{$tag} id=\"{$id}\">");
            }
        }
        if ($upsertDialect !== null) {
            if ($hasDynamic) {
                throw new MapperParseException("upsert is not supported with dynamic SQL in <insert id=\"{$id}\">");
            }
            if (preg_match('/\\bon\\s+conflict\\b/i', $sql) === 1 || preg_match('/\\bon\\s+duplicate\\s+key\\b/i', $sql) === 1) {
                throw new MapperParseException("upsert is not allowed when SQL already contains conflict clause in <insert id=\"{$id}\">");
            }
            $sql = $this->appendUpsertClause($sql, $upsertDialect, $upsertConflictColumns, $upsertUpdateColumns);
        }
        if (!$hasDynamic && $projectionId !== null && strpos($sql, '/*projection*/') === false) {
            throw new MapperParseException("projection '{$projectionId}' requires /*projection*/ placeholder in SQL for '{$id}'");
        }
        if ($insertReturning !== null && !$staticFromNodes) {
            $sql = $sql !== '' ? $sql . ' RETURNING ' . $insertReturning : '';
        }
        if ($textParams !== [] && ($effectiveTextSubstitution === null || $effectiveTextSubstitution === 'none')) {
            throw new MapperParseException("Text substitution requires textSubstitution for <{$tag} id=\"{$id}\">");
        }

        $statement = new StatementIr($tag, $id, $sql, $client, $resultMapId);
        $statement->setProfile($profile);
        if ($hasDynamic) {
            $statement->setSqlNodes($nodes);
        }
        $statement->setTestParams($testParams);
        $statement->setForeachCollections($foreachCollections);
        $statement->setBindNames($bindNames);
        $statement->setBindParams($bindParams);
        $statement->setTextParams($textParams);
        $statement->setTextSubstitution($effectiveTextSubstitution === 'none' ? null : $effectiveTextSubstitution);
        if ($selectResultType !== null) {
            $statement->setSelectResultType($selectResultType);
            $statement->setReturnType($selectResultType, false);
        }
        if ($insertReturning !== null) {
            $statement->setReturning($insertReturning);
        }
        $statement->setWriteMapId($writeMapId);
        $statement->setWriteParam($writeParam);
        $statement->setAssignToParam($assignToParam);
        $statement->setBulkParam($bulkParam);
        $statement->setBulkChunk($bulkChunk);
        if ($tag !== StatementIr::KIND_SELECT) {
            $statement->setResultCacheEvict($resultCacheEvict);
            $statement->setResultCacheEvictRegions($resultCacheEvictRegions);
        }
        if ($upsertDialect !== null) {
            $statement->setUpsert($upsertDialect, $upsertConflictColumns, $upsertUpdateColumns);
        }
        if ($optimisticLock !== null) {
            $statement->setOptimisticLock($optimisticLock);
        }
        if ($versionProperty !== null) {
            $statement->setVersionProperty($versionProperty);
        }
        if ($lockMode !== null) {
            $statement->setLockMode($lockMode);
        }
        if ($lockWait !== null) {
            $statement->setLockWait($lockWait);
        }
        if ($tag === StatementIr::KIND_SELECT) {
            $statement->setStream($stream);
            $statement->setReadOnly($readOnly);
            $statement->setNoIdentity($noIdentity);
            $statement->setResultCacheTtl($resultCacheTtl);
            if ($resultCacheTtl !== null) {
                $statement->setResultCacheRegion($resultCacheRegion);
                $statement->setResultCacheMode($resultCacheMode);
            }
            $statement->setSoftDeleteColumn($effectiveSoftDeleteColumn);
            $statement->setWithDeletedParam($withDeletedParam);
            $statement->setPolicyScopeParam($policyScopeParam);
            $statement->setGlobalFilters($effectiveGlobalFilters);
            $statement->setGlobalFilterParams(array_values(array_unique($effectiveGlobalFilterParams)));
        }
        if ($effectiveTenantColumn !== null && $effectiveTenantParam !== null) {
            $statement->setTenantScope($effectiveTenantColumn, $effectiveTenantParam);
        }
        if ($effectiveAuditInsertColumns !== [] || $effectiveAuditInsertValues !== []) {
            $statement->setAuditInsertPairs($effectiveAuditInsertColumns, $effectiveAuditInsertValues);
        }
        if ($effectiveAuditUpdateAssignments !== []) {
            $statement->setAuditUpdateAssignments($effectiveAuditUpdateAssignments);
        }
        if ($effectiveAuditBindParams !== []) {
            $statement->setAuditBindParams(array_values(array_unique($effectiveAuditBindParams)));
        }
        if ($criteriaId !== null) {
            $statement->setCriteriaId($criteriaId);
        }
        if ($projectionId !== null) {
            $statement->setProjectionId($projectionId);
        }
        if ($paginationId !== null) {
            $statement->setPaginationId($paginationId);
        }
        if ($selectKey !== null) {
            $statement->setSelectKey($selectKey);
        }
        foreach ($params as $index => $name) {
            $statement->addParam(new ParamIr($name, $index + 1));
        }

        $mapper->addStatement($statement);
    }

    private function extractSqlText(DOMElement $node, array $ignoreTags = []): string
    {
        $sql = $this->renderSqlNode($node, [], $ignoreTags);
        return $this->normalizeSqlWhitespace($sql);
    }

    /** @return string[] */
    private function extractParams(string $sql): array
    {
        return self::extractParamsStatic($sql);
    }

    /** @return string[] */
    public static function extractParamsStatic(string $sql): array
    {
        if (!preg_match_all('/#\\{([a-zA-Z_][a-zA-Z0-9_]*(?:\\.[a-zA-Z_][a-zA-Z0-9_]*)*)\\}/', $sql, $m)) {
            return [];
        }
        /** @var string[] $params */
        $params = $m[1];
        // Enforce placeholder depth (spec: depth 1). This must be validated even when mapper interface is not configured.
        foreach ($params as $param) {
            self::validatePropertyPath($param, 'SQL placeholder');
        }
        return $params;
    }

    /** @return string[] */
    private function extractTextParams(string $sql): array
    {
        return self::extractTextParamsStatic($sql);
    }

    /** @return string[] */
    public static function extractTextParamsStatic(string $sql): array
    {
        if (!preg_match_all('/\\$\\{([a-zA-Z_][a-zA-Z0-9_]*(?:\\.[a-zA-Z_][a-zA-Z0-9_]*)*)\\}/', $sql, $m)) {
            return [];
        }
        /** @var string[] $params */
        $params = $m[1];
        // Keep ${...} placeholder depth consistent with #{...} (spec: depth 1).
        foreach ($params as $param) {
            self::validatePropertyPath($param, 'text placeholder');
        }
        return $params;
    }

    /**
     * @return array{0:string, 1:?string}
     */
    private static function validatePropertyPath(string $raw, string $context): array
    {
        $raw = trim($raw);
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MapperParseException("Property path is too deep for {$context}: {$raw}");
        }
        foreach ($parts as $part) {
            if ($part === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $part)) {
                throw new MapperParseException("Invalid {$context} parameter '{$raw}'");
            }
        }
        return [$parts[0], $parts[1] ?? null];
    }

    private function convertSqlPlaceholders(string $sql): string
    {
        return self::convertSqlPlaceholdersStatic($sql);
    }

    public static function convertSqlPlaceholdersStatic(string $sql): string
    {
        return preg_replace('/#\\{([a-zA-Z_][a-zA-Z0-9_]*(?:\\.[a-zA-Z_][a-zA-Z0-9_]*)*)\\}/', ':$1', $sql) ?? $sql;
    }

    private function validateMapper(MapperIr $mapper): void
    {
        $tenantColumn = $mapper->getTenantColumn();
        $tenantParam = $mapper->getTenantParam();
        if (($tenantColumn !== null) !== ($tenantParam !== null)) {
            throw new MapperParseException(
                'tenantColumn and tenantParam must be configured together'
            );
        }

        $auditCreatedBy = $mapper->getAuditCreatedByColumn();
        $auditUpdatedBy = $mapper->getAuditUpdatedByColumn();
        $auditActorParam = $mapper->getAuditActorParam();
        if (($auditCreatedBy !== null || $auditUpdatedBy !== null) && $auditActorParam === null) {
            throw new MapperParseException(
                'auditActorParam is required when auditCreatedByColumn/auditUpdatedByColumn is configured'
            );
        }
        if ($auditActorParam !== null && $auditCreatedBy === null && $auditUpdatedBy === null) {
            throw new MapperParseException(
                'auditActorParam requires auditCreatedByColumn or auditUpdatedByColumn'
            );
        }

        $this->validateGeneratedDataAccessMethodNames($mapper);
        $this->validateGeneratedMapperMethodNames($mapper);
        $this->validateGeneratedObjectConstructorMethodNames($mapper);
        $this->validateGeneratedOverlayMethodNames($mapper);

        foreach ($mapper->getCriteriaList() as $criteria) {
            $resultMapId = $criteria->getResultMapId();
            if ($mapper->getResultMap($resultMapId) === null) {
                throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
            }
        }

        foreach ($mapper->getProjectionList() as $projection) {
            $resultMapId = $projection->getResultMapId();
            if ($resultMapId !== null && $mapper->getResultMap($resultMapId) === null) {
                throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
            }
            if ($resultMapId !== null) {
                $resultMap = $mapper->getResultMap($resultMapId);
                if ($resultMap !== null) {
                    $columns = array_flip($this->resultMapColumns($mapper, $resultMap));
                    foreach ($projection->getFields() as $field) {
                        $alias = $field->getName();
                        if (!isset($columns[$alias])) {
                            throw new MapperParseException(
                                "projection '{$projection->getId()}' field '{$field->getName()}' not mapped in resultMap '{$resultMapId}'"
                            );
                        }
                    }
                    foreach ($projection->getAggregates() as $agg) {
                        $alias = $agg->getName();
                        if (!isset($columns[$alias])) {
                            throw new MapperParseException(
                                "projection '{$projection->getId()}' aggregate '{$alias}' not mapped in resultMap '{$resultMapId}'"
                            );
                        }
                    }
                }
            }
        }

        foreach ($mapper->getWriteMaps() as $writeMap) {
            $propertyMapId = $writeMap->getPropertyMapId();
            if ($propertyMapId !== null && $mapper->getPropertyMap($propertyMapId) === null) {
                throw new MapperParseException("Unknown propertyMap id: {$propertyMapId}");
            }
        }

        $this->validateEmbeddables($mapper);
        $this->validateDiscriminators($mapper);

        foreach ($mapper->getStatements() as $statement) {
            $writeMapId = $statement->getWriteMapId();
            if ($writeMapId !== null && $mapper->getWriteMap($writeMapId) === null) {
                throw new MapperParseException("Unknown writeMap id: {$writeMapId}");
            }
        }

        foreach ($mapper->getStatements() as $statement) {
            $id = $statement->getResultMapId();
            $criteriaId = $statement->getCriteriaId();
            $projectionId = $statement->getProjectionId();
            $paginationId = $statement->getPaginationId();
            if ($criteriaId !== null) {
                $criteria = $mapper->getCriteria($criteriaId);
                if ($criteria === null) {
                    throw new MapperParseException("Unknown criteria id: {$criteriaId}");
                }
                if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                    throw new MapperParseException('criteria is only allowed for <select>');
                }
                if ($id === null) {
                    throw new MapperParseException("criteria '{$criteriaId}' requires resultMap");
                }
                if ($criteria->getResultMapId() !== $id) {
                    throw new MapperParseException("criteria '{$criteriaId}' must target resultMap '{$id}'");
                }
            }
            if ($projectionId !== null) {
                $projection = $mapper->getProjection($projectionId);
                if ($projection === null) {
                    throw new MapperParseException("Unknown projection id: {$projectionId}");
                }
                if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                    throw new MapperParseException('projection is only allowed for <select>');
                }
                $projectionMapId = $projection->getResultMapId();
                if ($projectionMapId !== null) {
                    if ($id === null) {
                        throw new MapperParseException("projection '{$projectionId}' requires resultMap");
                    }
                    if ($projectionMapId !== $id) {
                        throw new MapperParseException("projection '{$projectionId}' must target resultMap '{$id}'");
                    }
                    if ($statement->getSelectResultType() !== null) {
                        throw new MapperParseException('projection with resultMap cannot be combined with resultType');
                    }
                }
            }
            if ($paginationId !== null) {
                $pagination = $mapper->getPagination($paginationId);
                if ($pagination === null) {
                    throw new MapperParseException("Unknown pagination id: {$paginationId}");
                }
                if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                    throw new MapperParseException('pagination is only allowed for <select>');
                }
            }
            if ($statement->getKind() === StatementIr::KIND_SELECT) {
                $resultMap = null;
                if ($id !== null) {
                    $resultMap = $mapper->getResultMap($id);
                    if ($resultMap === null) {
                        throw new MapperParseException("Unknown resultMap id: {$id}");
                    }
                } elseif ($statement->getSelectResultType() === null) {
                    throw new MapperParseException('Select without resultMap or resultType is not allowed');
                }
                if ($statement->isStream() && $resultMap !== null) {
                    $hasRelations = $resultMap->getAssociations() !== [] || $resultMap->getCollections() !== [];
                    if ($hasRelations) {
                        throw new MapperParseException(
                            "stream select does not support relations in resultMap '{$resultMap->getId()}'"
                        );
                    }
                }
                if (($statement->isReadOnly() || $statement->isNoIdentity()) && $resultMap !== null) {
                    $hasRelations = $resultMap->getAssociations() !== [] || $resultMap->getCollections() !== [];
                    if ($hasRelations) {
                        throw new MapperParseException(
                            "readOnly/noIdentity select does not support relations in resultMap '{$resultMap->getId()}'"
                        );
                    }
                }
                continue;
            }
            if ($id !== null && $mapper->getResultMap($id) === null) {
                throw new MapperParseException("Unknown resultMap id: {$id}");
            }
        }
        $this->validateResultCacheEvictRegions($mapper);

        foreach ($mapper->getResultMaps() as $resultMap) {
            $this->validateResultMapCrudLinks($mapper, $resultMap);
            $hasRelations = $resultMap->getAssociations() !== [] || $resultMap->getCollections() !== [];
            $idColumns = $this->resultMapIdColumns($resultMap);
            if ($hasRelations && $idColumns === []) {
                throw new MapperParseException(
                    "resultMap '{$resultMap->getId()}' with associations/collections requires at least one <id>"
                );
            }
            if ($resultMap->hasCache() && $idColumns === []) {
                throw new MapperParseException(
                    "resultMap '{$resultMap->getId()}' with cacheUsage requires at least one <id>"
                );
            }

            $this->validateSiblingRelationPrefixes($resultMap);

            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                $this->validateCachedCollectionRelation($mapper, $resultMap, $relation);
                $resultMapId = $relation->getResultMapId();
                if ($resultMapId === null) {
                    if ($relation->isLazy()) {
                        $selectId = $relation->getSelectId();
                        if ($selectId === null) {
                            throw new MapperParseException(
                                "lazy relation '{$relation->getProperty()}' requires select"
                            );
                        }
                        $statement = $mapper->getStatement($selectId);
                        if ($statement === null) {
                            throw new MapperParseException("Unknown select statement: {$selectId}");
                        }
                        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                            throw new MapperParseException("lazy relation '{$relation->getProperty()}' requires select statement");
                        }
                        $selectResultMapId = $statement->getResultMapId();
                        if ($selectResultMapId === null) {
                            throw new MapperParseException(
                                "lazy relation '{$relation->getProperty()}' requires select with resultMap"
                            );
                        }
                        $target = $mapper->getResultMap($selectResultMapId);
                        if ($target === null) {
                            throw new MapperParseException("Unknown resultMap id: {$selectResultMapId}");
                        }
                        if ($target->getAssociations() !== [] || $target->getCollections() !== []) {
                            throw new MapperParseException(
                                "lazy relation '{$relation->getProperty()}' requires target resultMap '{$selectResultMapId}' without relations"
                            );
                        }
                    }
                    continue;
                }
                $target = $mapper->getResultMap($resultMapId);
                if ($target === null) {
                    throw new MapperParseException("Unknown resultMap id: {$relation->getResultMapId()}");
                }
                if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $this->resultMapIdColumns($target) === []) {
                    throw new MapperParseException(
                        "collection '{$relation->getProperty()}' requires target resultMap '{$relation->getResultMapId()}' to have <id>"
                    );
                }
                $prefix = $relation->getColumnPrefix();
                if ($prefix === null && $relation->getSelectId() === null) {
                    $dup = array_intersect(
                        $this->resultMapColumns($mapper, $resultMap),
                        $this->resultMapColumns($mapper, $target)
                    );
                    if ($dup !== []) {
                        throw new MapperParseException(
                            "association/collection '{$relation->getProperty()}' requires columnPrefix to avoid column collisions"
                        );
                    }
                }
            }
        }

        $this->validateRelationDetachLinks($mapper);
        $this->validateRelationLinkStatements($mapper);
        $this->validateOwnedRelationGraph($mapper);
        $this->validateRelationGraph($mapper);
        $this->validateRelationColumnCollisions($mapper);
    }

    private function validateResultCacheEvictRegions(MapperIr $mapper): void
    {
        $knownRegions = [];
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() !== StatementIr::KIND_SELECT || $statement->getResultCacheTtl() === null) {
                continue;
            }
            $region = $statement->getResultCacheRegion() ?? $mapper->getNamespace();
            $knownRegions[$region] = true;
        }

        if ($knownRegions === []) {
            return;
        }

        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT) {
                continue;
            }
            foreach ($statement->getResultCacheEvictRegions() as $region) {
                if (isset($knownRegions[$region])) {
                    continue;
                }
                $kind = $statement->getKind();
                $id = $statement->getId();
                throw new MapperParseException(
                    "Unknown cacheEvictRegions region '{$region}' in <{$kind} id=\"{$id}\">"
                );
            }
        }
    }

    private function validateGeneratedDataAccessMethodNames(MapperIr $mapper): void
    {
        $seen = [];

        $this->registerGeneratedDataAccessMethodName(
            $seen,
            '__construct',
            "data-access infrastructure method '__construct'"
        );
        if ($this->mapperUsesResultCache($mapper)) {
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheKey',
                "data-access infrastructure method 'resultCacheKey'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheGet',
                "data-access infrastructure method 'resultCacheGet'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCachePut',
                "data-access infrastructure method 'resultCachePut'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheClear',
                "data-access infrastructure method 'resultCacheClear'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheModeReadAllowed',
                "data-access infrastructure method 'resultCacheModeReadAllowed'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheModeWriteAllowed',
                "data-access infrastructure method 'resultCacheModeWriteAllowed'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheResolveTtl',
                "data-access infrastructure method 'resultCacheResolveTtl'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheRegionTimestamp',
                "data-access infrastructure method 'resultCacheRegionTimestamp'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheTouchRegion',
                "data-access infrastructure method 'resultCacheTouchRegion'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheInvalidateQueryRegions',
                "data-access infrastructure method 'resultCacheInvalidateQueryRegions'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheInvalidateNow',
                "data-access infrastructure method 'resultCacheInvalidateNow'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheNormalizeRegions',
                "data-access infrastructure method 'resultCacheNormalizeRegions'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'l2QueryCacheRegions',
                "data-access infrastructure method 'l2QueryCacheRegions'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'l2EvictQueryRegions',
                "data-access infrastructure method 'l2EvictQueryRegions'"
            );
        }
        if ($this->mapperUsesEntityCache($mapper) || $this->mapperUsesCollectionCache($mapper)) {
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'l2CacheTransactionExecutor',
                "data-access infrastructure method 'l2CacheTransactionExecutor'"
            );
        }

        foreach ($mapper->getStatements() as $statement) {
            $statementId = $statement->getId();
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                $statementId,
                "statement '{$statementId}'"
            );

            $selectKey = $statement->getSelectKey();
            if ($selectKey !== null && $selectKey->getKeyFromParam() === null && $selectKey->getSql() !== '') {
                $selectKeyMethod = '__selectKeyFor' . ucfirst($statementId);
                $this->registerGeneratedDataAccessMethodName(
                    $seen,
                    $selectKeyMethod,
                    "selectKey helper for statement '{$statementId}'"
                );
            }
        }
    }

    private function validateGeneratedMapperMethodNames(MapperIr $mapper): void
    {
        $seen = [];

        $this->registerGeneratedMapperMethodName(
            $seen,
            '__construct',
            "mapper infrastructure method '__construct'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'setIdentityMap',
            "mapper infrastructure method 'setIdentityMap'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'setSnapshotMap',
            "mapper infrastructure method 'setSnapshotMap'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'identityGet',
            "mapper infrastructure method 'identityGet'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'identityPut',
            "mapper infrastructure method 'identityPut'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'identityRemove',
            "mapper infrastructure method 'identityRemove'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'snapshotPut',
            "mapper infrastructure method 'snapshotPut'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'snapshotGet',
            "mapper infrastructure method 'snapshotGet'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'snapshotRemove',
            "mapper infrastructure method 'snapshotRemove'"
        );
        if ($this->mapperUsesL2CacheApi($mapper)) {
            $this->registerGeneratedMapperMethodName(
                $seen,
                'containsEntity',
                "mapper infrastructure method 'containsEntity'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictEntity',
                "mapper infrastructure method 'evictEntity'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictEntityRegion',
                "mapper infrastructure method 'evictEntityRegion'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'entityCacheRegions',
                "mapper infrastructure method 'entityCacheRegions'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'containsCollection',
                "mapper infrastructure method 'containsCollection'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictCollection',
                "mapper infrastructure method 'evictCollection'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictCollectionRegion',
                "mapper infrastructure method 'evictCollectionRegion'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'collectionCacheRegions',
                "mapper infrastructure method 'collectionCacheRegions'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'queryCacheRegions',
                "mapper infrastructure method 'queryCacheRegions'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictQueryRegions',
                "mapper infrastructure method 'evictQueryRegions'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictAllRegions',
                "mapper infrastructure method 'evictAllRegions'"
            );
        }

        foreach ($mapper->getStatements() as $statement) {
            $statementId = $statement->getId();
            $this->registerGeneratedMapperMethodName(
                $seen,
                $statementId,
                "statement '{$statementId}'"
            );
        }

        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                if (!$relation->isLazy()) {
                    continue;
                }
                $loaderMethod = 'load' . $this->studlyIdentifier($relation->getProperty());
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    $loaderMethod,
                    "lazy loader for relation '{$resultMap->getId()}.{$relation->getProperty()}'"
                );
            }
        }

        $hasIdentityMethods = false;
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($this->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            $hasIdentityMethods = true;
            $short = $this->shortClassName($resultMap->getType());
            $this->registerGeneratedMapperMethodName(
                $seen,
                'attach' . $short,
                "identity-map method for resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'merge' . $short,
                "identity-map method for resultMap '{$resultMap->getId()}'"
            );
        }
        if ($hasIdentityMethods
            && !$this->hasStatementIdExact($mapper, 'attach')
            && !$this->hasStatementIdExact($mapper, 'merge')
        ) {
            $this->registerGeneratedMapperMethodName(
                $seen,
                'attach',
                "identity-map interface method 'attach'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'merge',
                "identity-map interface method 'merge'"
            );
        }

        $hasWriteGraphInterfaceMethods = false;
        foreach ($mapper->getResultMaps() as $resultMap) {
            $short = $this->shortClassName($resultMap->getType());
            $insertIds = $resultMap->getInsertIds();
            $updateIds = $resultMap->getUpdateIds();
            $deleteIds = $resultMap->getDeleteIds();
            $hasOwnedUpdates = $this->mapperHasOwnedUpdates($mapper, $resultMap);

            if ($insertIds !== [] || $updateIds !== [] || $deleteIds !== []) {
                $hasWriteGraphInterfaceMethods = true;
            }
            if ($insertIds !== []) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'insert' . $short . 'Graph',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            if ($updateIds !== [] || $hasOwnedUpdates) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'Graph',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            if ($updateIds !== [] && $hasOwnedUpdates) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'GraphFields',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            if ($updateIds !== []) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'Self',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'Fields',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'supportsUpdate' . $short . 'Fields',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'FieldsAllowlist',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            $this->registerGeneratedMapperMethodName(
                $seen,
                'persist' . $short . 'MissingId',
                "write-graph method for resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'snapshot' . $short,
                "write-graph/identity method for resultMap '{$resultMap->getId()}'"
            );
            if ($deleteIds !== []) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'delete' . $short . 'Graph',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            foreach ($resultMap->getCollections() as $relation) {
                if (!$relation->isOrphanRemoval() || $relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                $relationStudly = $this->studlyIdentifier($relation->getProperty());
                if ($relation->getOrphanRemovalByOwnerId() !== null) {
                    $this->registerGeneratedMapperMethodName(
                        $seen,
                        'delete' . $short . $relationStudly . 'OrphansByOwner',
                        "write-graph orphanRemovalByOwner method for relation '{$resultMap->getId()}.{$relation->getProperty()}'"
                    );
                }
                $target = $this->resolveRelationTargetResultMap($mapper, $relation);
                if ($relation->getDeleteBatchId() === null && ($target === null || $target->getDeleteIds() === [])) {
                    continue;
                }
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'delete' . $short . $relationStudly . 'Orphans',
                    "write-graph orphanRemoval method for relation '{$resultMap->getId()}.{$relation->getProperty()}'"
                );
            }
        }
        if ($hasWriteGraphInterfaceMethods) {
            $this->registerGeneratedMapperMethodName(
                $seen,
                'insertGraph',
                "write-graph interface method 'insertGraph'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'updateGraph',
                "write-graph interface method 'updateGraph'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'deleteGraph',
                "write-graph interface method 'deleteGraph'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'removeOrphans',
                "write-graph interface method 'removeOrphans'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'removeOrphansByOwner',
                "write-graph interface method 'removeOrphansByOwner'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'extractId',
                "write-graph interface method 'extractId'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'identityType',
                "write-graph interface method 'identityType'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'persistMissingIdPolicy',
                "write-graph interface method 'persistMissingIdPolicy'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'snapshotEntity',
                "write-graph interface method 'snapshotEntity'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'supportsFieldUpdate',
                "write-graph interface method 'supportsFieldUpdate'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'updateFieldsAllowlist',
                "write-graph interface method 'updateFieldsAllowlist'"
            );
        }
    }

    private function validateGeneratedObjectConstructorMethodNames(MapperIr $mapper): void
    {
        $seen = [];

        foreach ($mapper->getEmbeddableMaps() as $embeddableMap) {
            $short = $this->shortClassName($embeddableMap->getType());
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'buildEmbeddableFor' . $short,
                "embeddableMap '{$embeddableMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'refEmbeddable' . $short,
                "embeddableMap '{$embeddableMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'builderEmbeddable' . $short,
                "embeddableMap '{$embeddableMap->getId()}'"
            );
        }

        foreach ($mapper->getResultMaps() as $resultMap) {
            $short = $this->shortClassName($resultMap->getType());
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'buildFor' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'hydrateFor' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'ref' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'builder' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'hydrator' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
        }
    }

    private function validateGeneratedOverlayMethodNames(MapperIr $mapper): void
    {
        $this->validateGeneratedCriteriaMethodNames($mapper);
        $this->validateGeneratedProjectionMethodNames($mapper);
        $this->validateGeneratedPaginationMethodNames($mapper);
    }

    private function validateGeneratedCriteriaMethodNames(MapperIr $mapper): void
    {
        foreach ($mapper->getCriteriaList() as $criteria) {
            $criteriaId = $criteria->getId();
            $seen = [];

            $this->registerGeneratedMethodName(
                $seen,
                'limit',
                "criteria '{$criteriaId}' infrastructure method 'limit'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'offset',
                "criteria '{$criteriaId}' infrastructure method 'offset'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'apply',
                "criteria '{$criteriaId}' infrastructure method 'apply'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendWhere',
                "criteria '{$criteriaId}' infrastructure method 'appendWhere'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendOrder',
                "criteria '{$criteriaId}' infrastructure method 'appendOrder'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendLimit',
                "criteria '{$criteriaId}' infrastructure method 'appendLimit'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendOffset',
                "criteria '{$criteriaId}' infrastructure method 'appendOffset'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'nextParamName',
                "criteria '{$criteriaId}' infrastructure method 'nextParamName'",
                'criteria'
            );

            foreach ($criteria->getFields() as $field) {
                $fieldName = $field->getName();
                $fieldStudly = $this->studlyIdentifier($fieldName);
                foreach ($field->getOps() as $op) {
                    $opStudly = $this->studlyIdentifier($op);
                    $method = 'where' . $fieldStudly . $opStudly;
                    $this->registerGeneratedMethodName(
                        $seen,
                        $method,
                        "criteria '{$criteriaId}' field '{$fieldName}' op '{$op}'",
                        'criteria'
                    );
                }
            }

            foreach ($criteria->getSorts() as $sort) {
                $sortName = $sort->getName();
                $sortStudly = $this->studlyIdentifier($sortName);
                $this->registerGeneratedMethodName(
                    $seen,
                    'orderBy' . $sortStudly . 'Asc',
                    "criteria '{$criteriaId}' sort '{$sortName}' (ASC)",
                    'criteria'
                );
                $this->registerGeneratedMethodName(
                    $seen,
                    'orderBy' . $sortStudly . 'Desc',
                    "criteria '{$criteriaId}' sort '{$sortName}' (DESC)",
                    'criteria'
                );
            }
        }
    }

    private function validateGeneratedProjectionMethodNames(MapperIr $mapper): void
    {
        foreach ($mapper->getProjectionList() as $projection) {
            $projectionId = $projection->getId();
            $seen = [];

            $this->registerGeneratedMethodName(
                $seen,
                'apply',
                "projection '{$projectionId}' infrastructure method 'apply'",
                'projection'
            );

            foreach ($projection->getFields() as $field) {
                $fieldName = $field->getName();
                $fieldStudly = $this->studlyIdentifier($fieldName);
                $this->registerGeneratedMethodName(
                    $seen,
                    'select' . $fieldStudly,
                    "projection '{$projectionId}' field '{$fieldName}' select method",
                    'projection'
                );
                $this->registerGeneratedMethodName(
                    $seen,
                    'groupBy' . $fieldStudly,
                    "projection '{$projectionId}' field '{$fieldName}' group method",
                    'projection'
                );
            }

            foreach ($projection->getAggregates() as $aggregate) {
                $aggregateName = $aggregate->getName();
                $aggregateStudly = $this->studlyIdentifier($aggregateName);
                $this->registerGeneratedMethodName(
                    $seen,
                    'select' . $aggregateStudly,
                    "projection '{$projectionId}' aggregate '{$aggregateName}' select method",
                    'projection'
                );
            }
        }
    }

    private function validateGeneratedPaginationMethodNames(MapperIr $mapper): void
    {
        foreach ($mapper->getPaginationList() as $pagination) {
            $paginationId = $pagination->getId();
            $seen = [];

            $this->registerGeneratedMethodName(
                $seen,
                'page',
                "pagination '{$paginationId}' infrastructure method 'page'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'limit',
                "pagination '{$paginationId}' infrastructure method 'limit'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'offset',
                "pagination '{$paginationId}' infrastructure method 'offset'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'apply',
                "pagination '{$paginationId}' infrastructure method 'apply'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendWhere',
                "pagination '{$paginationId}' infrastructure method 'appendWhere'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendOrder',
                "pagination '{$paginationId}' infrastructure method 'appendOrder'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendLimit',
                "pagination '{$paginationId}' infrastructure method 'appendLimit'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendOffset',
                "pagination '{$paginationId}' infrastructure method 'appendOffset'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'nextParamName',
                "pagination '{$paginationId}' infrastructure method 'nextParamName'",
                'pagination'
            );

            if ($pagination->getMode() === PaginationIr::MODE_KEYSET) {
                $this->registerGeneratedMethodName(
                    $seen,
                    'after',
                    "pagination '{$paginationId}' infrastructure method 'after'",
                    'pagination'
                );
                foreach ($pagination->getFields() as $field) {
                    $fieldName = $field->getName();
                    $fieldStudly = $this->studlyIdentifier($fieldName);
                    $this->registerGeneratedMethodName(
                        $seen,
                        'after' . $fieldStudly,
                        "pagination '{$paginationId}' field '{$fieldName}' cursor method",
                        'pagination'
                    );
                }
            }
        }
    }

    /**
     * @param array<string, array{name:string, origin:string}> $seen
     */
    private function registerGeneratedDataAccessMethodName(array &$seen, string $name, string $origin): void
    {
        $this->registerGeneratedMethodName($seen, $name, $origin, 'data-access');
    }

    /**
     * @param array<string, array{name:string, origin:string}> $seen
     */
    private function registerGeneratedMapperMethodName(array &$seen, string $name, string $origin): void
    {
        $this->registerGeneratedMethodName($seen, $name, $origin, 'mapper');
    }

    /**
     * @param array<string, array{name:string, origin:string}> $seen
     */
    private function registerGeneratedObjectConstructorMethodName(array &$seen, string $name, string $origin): void
    {
        $this->registerGeneratedMethodName($seen, $name, $origin, 'object-constructor');
    }

    /**
     * @param array<string, array{name:string, origin:string}> $seen
     */
    private function registerGeneratedMethodName(
        array &$seen,
        string $name,
        string $origin,
        string $surface
    ): void {
        $normalized = strtolower($name);
        $prev = $seen[$normalized] ?? null;
        if ($prev !== null) {
            throw new MapperParseException(
                "Generated {$surface} method name collision (case-insensitive): "
                . "'{$prev['name']}' ({$prev['origin']}) and '{$name}' ({$origin})"
            );
        }

        $seen[$normalized] = ['name' => $name, 'origin' => $origin];
    }

    private function studlyIdentifier(string $value): string
    {
        $value = str_replace(['-', '_'], ' ', $value);
        $value = ucwords($value);
        return str_replace(' ', '', $value);
    }

    private function shortClassName(string $fqcn): string
    {
        $fqcn = trim($fqcn, '\\');
        $parts = explode('\\', $fqcn);
        return end($parts) ?: '';
    }

    private function mapperUsesResultCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT && $statement->getResultCacheTtl() !== null) {
                return true;
            }
        }

        return false;
    }

    private function mapperUsesEntityCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if (!$resultMap->hasCache()) {
                continue;
            }
            if ($this->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            return true;
        }

        return false;
    }

    private function mapperUsesCollectionCache(MapperIr $mapper): bool
    {
        return (new L2CollectionCachePlanner(new GeneratorContext()))->usesCollectionCache($mapper);
    }

    private function mapperUsesL2CacheApi(MapperIr $mapper): bool
    {
        return $this->mapperUsesResultCache($mapper)
            || $this->mapperUsesEntityCache($mapper)
            || $this->mapperUsesCollectionCache($mapper);
    }

    private function hasStatementIdExact(MapperIr $mapper, string $statementId): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getId() === $statementId) {
                return true;
            }
        }

        return false;
    }

    private function mapperHasOwnedUpdates(MapperIr $mapper, ResultMapIr $resultMap): bool
    {
        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
            if ($relation->getOwnership() === RelationMapIr::OWNERSHIP_LINK) {
                return true;
            }
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $relation->getUpdateBatchId() !== null) {
                return true;
            }
            $target = $this->resolveRelationTargetResultMap($mapper, $relation);
            if ($target !== null && $target->getUpdateIds() !== []) {
                return true;
            }
        }

        return false;
    }

    private function resolveRelationTargetResultMap(MapperIr $mapper, RelationMapIr $relation): ?ResultMapIr
    {
        $resultMapId = $relation->getResultMapId();
        if ($resultMapId !== null) {
            return $mapper->getResultMap($resultMapId);
        }

        $selectId = $relation->getSelectId();
        if ($selectId === null) {
            return null;
        }
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            return null;
        }
        $selectResultMapId = $statement->getResultMapId();
        if ($selectResultMapId === null) {
            return null;
        }

        return $mapper->getResultMap($selectResultMapId);
    }

    private function validateDiscriminators(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if (!$resultMap->hasDiscriminator()) {
                continue;
            }
            $baseId = $resultMap->getId();
            $baseType = $resultMap->getType();
            $idProps = $this->resultMapIdProperties($resultMap);
            if ($idProps === []) {
                throw new MapperParseException(
                    "resultMap '{$baseId}' with discriminator requires at least one <id>"
                );
            }
            $column = $resultMap->getDiscriminatorColumn();
            if ($column !== null) {
                $columns = $this->resultMapColumns($mapper, $resultMap);
                if (!in_array($column, $columns, true)) {
                    throw new MapperParseException(
                        "discriminator column '{$column}' must be mapped in resultMap '{$baseId}'"
                    );
                }
            }
            foreach ($resultMap->getDiscriminatorCases() as $value => $targetId) {
                $target = $mapper->getResultMap($targetId);
                if ($target === null) {
                    throw new MapperParseException(
                        "discriminator case '{$value}' references unknown resultMap '{$targetId}'"
                    );
                }
                if ($target->hasDiscriminator()) {
                    throw new MapperParseException(
                        "Nested discriminator is not supported: resultMap '{$targetId}'"
                    );
                }
                $targetRoot = $target->getDiscriminatorRootId();
                if ($targetRoot !== null && $targetRoot !== $baseId) {
                    throw new MapperParseException(
                        "resultMap '{$targetId}' is already used by discriminator '{$targetRoot}'"
                    );
                }
                $targetIdProps = $this->resultMapIdProperties($target);
                if ($targetIdProps !== $idProps) {
                    throw new MapperParseException(
                        "discriminator resultMap '{$targetId}' must use same <id> properties as '{$baseId}'"
                    );
                }
                $target->setDiscriminatorRootId($baseId);
                $target->setIdentityType($baseType);
            }
            $resultMap->setIdentityType($baseType);
        }
        foreach ($mapper->getResultMaps() as $resultMap) {
            $resultMap->setIdentityType($resultMap->getIdentityType());
        }
    }

    private function validateEmbeddables(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getEmbeddables() as $embeddable) {
                if ($mapper->getEmbeddableMap($embeddable->getMapId()) === null) {
                    throw new MapperParseException("Unknown embeddableMap id: {$embeddable->getMapId()}");
                }
            }
            $this->validateResultMapEmbeddableColumns($mapper, $resultMap);
        }

        foreach ($mapper->getWriteMaps() as $writeMap) {
            foreach ($writeMap->getEmbeddables() as $embeddable) {
                if ($mapper->getEmbeddableMap($embeddable->getMapId()) === null) {
                    throw new MapperParseException("Unknown embeddableMap id: {$embeddable->getMapId()}");
                }
            }
            $this->validateWriteMapEmbeddableColumns($mapper, $writeMap);
        }
    }

    private function validateResultMapEmbeddableColumns(MapperIr $mapper, ResultMapIr $resultMap): void
    {
        $seen = [];
        foreach ($this->resultMapColumns($mapper, $resultMap) as $column) {
            if (isset($seen[$column])) {
                throw new MapperParseException(
                    "Duplicate column '{$column}' in resultMap '{$resultMap->getId()}'"
                );
            }
            $seen[$column] = true;
        }
    }

    private function validateWriteMapEmbeddableColumns(MapperIr $mapper, WriteMapIr $writeMap): void
    {
        $seen = [];
        foreach ($writeMap->getFields() as $field) {
            $column = $field->getColumn();
            if (isset($seen[$column])) {
                throw new MapperParseException("Duplicate writeMap column '{$column}'");
            }
            $seen[$column] = true;
        }
        foreach ($writeMap->getEmbeddables() as $embeddable) {
            $map = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($map === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($map->getFields() as $field) {
                $column = $prefix . $field->getColumn();
                if (isset($seen[$column])) {
                    throw new MapperParseException("Duplicate writeMap column '{$column}'");
                }
                $seen[$column] = true;
            }
        }
    }

    private function validateResultMapCrudLinks(MapperIr $mapper, ResultMapIr $resultMap): void
    {
        foreach ($resultMap->getInsertIds() as $statementId) {
            $this->validateResultMapCrudLink($mapper, $resultMap, $statementId, StatementIr::KIND_INSERT, 'insert');
        }
        foreach ($resultMap->getUpdateIds() as $statementId) {
            $this->validateResultMapCrudLink($mapper, $resultMap, $statementId, StatementIr::KIND_UPDATE, 'update');
        }
        foreach ($resultMap->getDeleteIds() as $statementId) {
            $this->validateResultMapCrudLink($mapper, $resultMap, $statementId, StatementIr::KIND_DELETE, 'delete');
        }
    }

    private function validateResultMapCrudLink(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ?string $statementId,
        string $kind,
        string $label
    ): void {
        if ($statementId === null) {
            return;
        }
        $statement = $mapper->getStatement($statementId);
        if ($statement === null) {
            throw new MapperParseException(
                "resultMap '{$resultMap->getId()}' {$label} references unknown statement '{$statementId}'"
            );
        }
        if ($statement->getKind() !== $kind) {
            throw new MapperParseException(
                "resultMap '{$resultMap->getId()}' {$label} must reference <{$kind}> statement '{$statementId}'"
            );
        }
    }

    private function validateRelationDetachLinks(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
            foreach ($relations as $relation) {
                $detachId = $relation->getDetachId();
                if ($detachId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($detachId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' detach references unknown statement '{$detachId}'"
                    );
                }
                $kind = $statement->getKind();
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' detach must reference <update> or <delete> statement '{$detachId}'"
                    );
                }
            }
        }
    }

    private function validateRelationLinkStatements(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
            foreach ($relations as $relation) {
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                    continue;
                }
                $linkId = $relation->getLinkId();
                if ($linkId === null) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' link is required for ownership=\"link\""
                    );
                }
                $statement = $mapper->getStatement($linkId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' link references unknown statement '{$linkId}'"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_INSERT) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' link must reference <insert> statement '{$linkId}'"
                    );
                }
                $target = null;
                $targetId = $relation->getResultMapId();
                if ($targetId !== null) {
                    $target = $mapper->getResultMap($targetId);
                } elseif ($relation->getSelectId() !== null) {
                    $select = $mapper->getStatement($relation->getSelectId());
                    if ($select !== null && $select->getResultMapId() !== null) {
                        $target = $mapper->getResultMap($select->getResultMapId());
                    }
                }
                if ($target === null) {
                    throw new MapperParseException(
                        "relation '{$relation->getProperty()}' link requires a resultMap (directly or via select)"
                    );
                }
                $unlinkId = $relation->getUnlinkId();
                if ($unlinkId !== null) {
                    $unlink = $mapper->getStatement($unlinkId);
                    if ($unlink === null) {
                        throw new MapperParseException(
                            "relation '{$relation->getProperty()}' unlink references unknown statement '{$unlinkId}'"
                        );
                    }
                    $kind = $unlink->getKind();
                    if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                        throw new MapperParseException(
                            "relation '{$relation->getProperty()}' unlink must reference <update> or <delete> statement '{$unlinkId}'"
                        );
                    }
                }
                $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
                if ($unlinkByOwnerId !== null) {
                    $unlinkByOwner = $mapper->getStatement($unlinkByOwnerId);
                    if ($unlinkByOwner === null) {
                        throw new MapperParseException(
                            "relation '{$relation->getProperty()}' unlinkByOwner references unknown statement '{$unlinkByOwnerId}'"
                        );
                    }
                    $kind = $unlinkByOwner->getKind();
                    if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                        throw new MapperParseException(
                            "relation '{$relation->getProperty()}' unlinkByOwner must reference <update> or <delete> statement '{$unlinkByOwnerId}'"
                        );
                    }
                }
            }
        }
    }

    private function validateSiblingRelationPrefixes(ResultMapIr $resultMap): void
    {
        $seen = [];
        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        foreach ($relations as $relation) {
            if ($relation->getSelectId() !== null) {
                continue;
            }
            $prefix = $relation->getColumnPrefix();
            if ($prefix === null) {
                continue;
            }
            $prev = $seen[$prefix] ?? null;
            if ($prev !== null) {
                throw new MapperParseException(
                    "Duplicate columnPrefix '{$prefix}' for relations '{$prev}' and '{$relation->getProperty()}' in resultMap '{$resultMap->getId()}'"
                );
            }
            $seen[$prefix] = $relation->getProperty();
        }
    }

    private function validateRelationGraph(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $this->validateRelationGraphRecursive($mapper, $resultMap, []);
        }
    }

    private function validateOwnedRelationGraph(MapperIr $mapper): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $this->validateOwnedRelationGraphRecursive($mapper, $resultMap, []);
        }
    }

    /**
     * @param string[] $path
     */
    private function validateRelationGraphRecursive(MapperIr $mapper, ResultMapIr $resultMap, array $path): void
    {
        $id = $resultMap->getId();
        if (in_array($id, $path, true)) {
            $path[] = $id;
            throw new MapperParseException('Cyclic resultMap relation: ' . implode(' -> ', $path));
        }

        $path[] = $id;
        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
            $resultMapId = $relation->getResultMapId();
            if ($resultMapId === null || $relation->getSelectId() !== null) {
                continue;
            }
            $target = $mapper->getResultMap($resultMapId);
            if ($target === null) {
                continue;
            }
            $this->validateRelationGraphRecursive($mapper, $target, $path);
        }
    }

    /**
     * @param string[] $path
     */
    private function validateOwnedRelationGraphRecursive(MapperIr $mapper, ResultMapIr $resultMap, array $path): void
    {
        $id = $resultMap->getId();
        if (in_array($id, $path, true)) {
            $path[] = $id;
            throw new MapperParseException('Cyclic owned relation: ' . implode(' -> ', $path));
        }
        $path[] = $id;

        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            if ($target === null) {
                continue;
            }
            $this->validateOwnedRelationGraphRecursive($mapper, $target, $path);
        }
    }

    private function validateRelationColumnCollisions(MapperIr $mapper): void
    {
        $roots = [];
        foreach ($mapper->getStatements() as $statement) {
            $id = $statement->getResultMapId();
            if ($id === null) {
                continue;
            }
            $root = $mapper->getResultMap($id);
            if ($root !== null) {
                $roots[$id] = $root;
            }
        }

        foreach ($roots as $root) {
            $used = [];
            $this->collectEffectiveColumns($mapper, $root, '', $used, [$root->getId()]);
        }
    }

    /**
     * @param array<string, string> $used
     * @param string[] $path
     */
    private function collectEffectiveColumns(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $prefix,
        array &$used,
        array $path
    ): void {
        foreach ($resultMap->getFields() as $field) {
            $effective = $prefix . $field->getColumn();
            if (isset($used[$effective])) {
                $current = implode(' -> ', $path);
                throw new MapperParseException(
                    "Column collision for '{$effective}' between '{$used[$effective]}' and '{$current}'"
                );
            }
            $used[$effective] = implode(' -> ', $path);
        }

        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
            $resultMapId = $relation->getResultMapId();
            if ($resultMapId === null || $relation->getSelectId() !== null) {
                continue;
            }
            $target = $mapper->getResultMap($resultMapId);
            if ($target === null) {
                continue;
            }
            $childPrefix = $prefix . ($relation->getColumnPrefix() ?? '');
            $nextPath = [...$path, $relation->getProperty() . '(' . $target->getId() . ')'];
            $this->collectEffectiveColumns($mapper, $target, $childPrefix, $used, $nextPath);
        }
    }

    private function resolveRelationTargetMap(MapperIr $mapper, RelationMapIr $relation): ?ResultMapIr
    {
        $resultMapId = $relation->getResultMapId();
        if ($resultMapId !== null) {
            return $mapper->getResultMap($resultMapId);
        }
        $selectId = $relation->getSelectId();
        if ($selectId === null) {
            return null;
        }
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            return null;
        }
        $selectResultMapId = $statement->getResultMapId();
        if ($selectResultMapId === null) {
            return null;
        }
        return $mapper->getResultMap($selectResultMapId);
    }

    private function validateCachedCollectionRelation(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation
    ): void {
        if (
            !$relation->hasCache()
            || $relation->getKind() !== RelationMapIr::KIND_COLLECTION
            || $relation->getSelectId() === null
        ) {
            return;
        }

        $target = $this->resolveRelationTargetMap($mapper, $relation);
        if ($target === null) {
            return;
        }

        foreach (array_merge($target->getAssociations(), $target->getCollections()) as $targetRelation) {
            if ($targetRelation->getSelectId() !== null) {
                continue;
            }

            throw new MapperParseException(
                "cached collection relation '{$ownerMap->getId()}.{$relation->getProperty()}' "
                . "requires target resultMap '{$target->getId()}' to use select-based nested relations only"
            );
        }
    }

    /**
     * @return array<string, array{
     *   params:string[],
     *   paramTypes:array<string, array{type:?string, allowsNull:bool, builtin:bool}>,
     *   returnType:?string,
     *   returnAllowsNull:bool
     * }>
     */
    private function validateInterfaceParams(MapperIr $mapper, string $interfaceFqcn): array
    {
        $reader = new InterfaceSignatureReader();
        $methodParams = $reader->read($interfaceFqcn);

        foreach ($mapper->getStatements() as $statement) {
            $method = $statement->getId();
            if (!isset($methodParams[$method])) {
                throw new MapperParseException("Method not found in interface {$interfaceFqcn}: {$method}");
            }
            $info = $methodParams[$method];
            $allowed = $info['params'];
            $paramTypes = $info['paramTypes'];
            $objectParams = $this->collectObjectParamNames($paramTypes);
            $bulkParam = $statement->getBulkParam();
            $bulkParamType = null;
            if ($bulkParam !== null) {
                if (!in_array($bulkParam, $allowed, true)) {
                    throw new MapperParseException("Unknown bulkParam '{$bulkParam}' for method {$method} in {$interfaceFqcn}");
                }
                $bulkParamType = $paramTypes[$bulkParam] ?? null;
                if ($bulkParamType === null) {
                    throw new MapperParseException("Missing type info for bulkParam '{$bulkParam}' in {$interfaceFqcn}");
                }
                if (!$this->isAllowedForeachCollectionType($bulkParamType)) {
                    throw new MapperParseException(
                        "bulkParam '{$bulkParam}' must be array/iterable in {$interfaceFqcn}"
                    );
                }
            }
            $statementParams = array_values(array_unique(array_merge($statement->getParamNames(), $statement->getTextParams())));
            $bindNames = $statement->getBindNames();
            if ($bindNames !== []) {
                $collisions = array_values(array_intersect($bindNames, $allowed));
                if ($collisions !== []) {
                    throw new MapperParseException(
                        'Bind name collides with method parameter for ' . $method . ': ' . implode(', ', $collisions)
                    );
                }
            }
            $statementParamRoots = [];
            foreach ($statementParams as $param) {
                [$root, $property] = $this->splitPropertyPath($param, 'SQL placeholder');
                if ($bulkParam !== null) {
                    if ($root === $bulkParam) {
                        if ($property === null) {
                            throw new MapperParseException(
                                "Placeholder '#{{$param}}' cannot reference bulkParam directly; use item fields"
                            );
                        }
                        if (str_contains($property, '.')) {
                            throw new MapperParseException(
                                "Nested bulk placeholder '{$param}' is not supported in {$interfaceFqcn}"
                            );
                        }
                        if (!$this->isValidIdentifier($property)) {
                            throw new MapperParseException("Invalid bulk placeholder '{$param}' in {$interfaceFqcn}");
                        }
                        continue;
                    }
                    if ($property === null && !in_array($root, $allowed, true)) {
                        if (!$this->isValidIdentifier($root)) {
                            throw new MapperParseException("Invalid bulk placeholder '{$param}' in {$interfaceFqcn}");
                        }
                        continue;
                    }
                    if ($property !== null && !in_array($root, $allowed, true)) {
                        throw new MapperParseException(
                            "Bulk placeholder '{$param}' must reference method parameter or bulk item field in {$interfaceFqcn}"
                        );
                    }
                }
                if ($property !== null) {
                    if (!in_array($root, $allowed, true)) {
                        throw new MapperParseException("Unknown parameter '{$root}' for method {$method} in {$interfaceFqcn}");
                    }
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isObjectParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for SQL placeholder '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $statementParamRoots[] = $root;
                    continue;
                }

                if (in_array($root, $allowed, true)) {
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isAllowedScalarParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for SQL placeholder '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $statementParamRoots[] = $root;
                    continue;
                }

                if ($bulkParam !== null) {
                    if (!$this->isValidIdentifier($root)) {
                        throw new MapperParseException("Invalid bulk placeholder '{$param}' in {$interfaceFqcn}");
                    }
                    continue;
                }

                if ($objectParams === []) {
                    throw new MapperParseException("Unknown parameter '{$param}' for method {$method} in {$interfaceFqcn}");
                }
                if (count($objectParams) > 1) {
                    throw new MapperParseException(
                        "Ambiguous property '{$param}' for SQL placeholder in {$interfaceFqcn}; use param.property"
                    );
                }
                $statementParamRoots[] = $objectParams[0];
            }

            $criteriaId = $statement->getCriteriaId();
            $criteriaParamName = null;
            if ($criteriaId !== null) {
                $criteriaClass = $mapper->getNamespace() . '\\' . $criteriaId;
                $foundCriteriaParam = false;
                foreach ($paramTypes as $paramName => $typeInfo) {
                    $type = $typeInfo['type'] ?? null;
                    if ($type === null) {
                        continue;
                    }
                    if (ltrim($type, '\\') === ltrim($criteriaClass, '\\')) {
                        $foundCriteriaParam = true;
                        $criteriaParamName = $paramName;
                        break;
                    }
                }
                if (!$foundCriteriaParam) {
                    throw new MapperParseException(
                        "criteria '{$criteriaId}' requires parameter of type '{$criteriaClass}'"
                    );
                }
            }

            $projectionId = $statement->getProjectionId();
            $projectionParamName = null;
            if ($projectionId !== null) {
                $projectionClass = $mapper->getNamespace() . '\\' . $projectionId;
                $foundProjectionParam = false;
                foreach ($paramTypes as $paramName => $typeInfo) {
                    $type = $typeInfo['type'] ?? null;
                    if ($type === null) {
                        continue;
                    }
                    if (ltrim($type, '\\') === ltrim($projectionClass, '\\')) {
                        $foundProjectionParam = true;
                        $projectionParamName = $paramName;
                        break;
                    }
                }
                if (!$foundProjectionParam) {
                    throw new MapperParseException(
                        "projection '{$projectionId}' requires parameter of type '{$projectionClass}'"
                    );
                }
            }

            $paginationId = $statement->getPaginationId();
            $paginationParamName = null;
            if ($paginationId !== null) {
                $paginationClass = $mapper->getNamespace() . '\\' . $paginationId;
                $foundPaginationParam = false;
                foreach ($paramTypes as $paramName => $typeInfo) {
                    $type = $typeInfo['type'] ?? null;
                    if ($type === null) {
                        continue;
                    }
                    if (ltrim($type, '\\') === ltrim($paginationClass, '\\')) {
                        $foundPaginationParam = true;
                        $paginationParamName = $paramName;
                        break;
                    }
                }
                if (!$foundPaginationParam) {
                    throw new MapperParseException(
                        "pagination '{$paginationId}' requires parameter of type '{$paginationClass}'"
                    );
                }
            }
            $withDeletedParam = $statement->getWithDeletedParam();
            if ($withDeletedParam !== null) {
                if (!in_array($withDeletedParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$withDeletedParam}' for withDeletedParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$withDeletedParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$withDeletedParam}' in {$interfaceFqcn}"
                    );
                }
                $type = strtolower((string)($typeInfo['type'] ?? ''));
                if ($type !== 'bool' && $type !== 'boolean') {
                    throw new MapperParseException(
                        "withDeletedParam '{$withDeletedParam}' must be bool in {$interfaceFqcn}"
                    );
                }
            }
            $policyScopeParamRoots = [];
            $policyScopeParam = $statement->getPolicyScopeParam();
            if ($policyScopeParam !== null) {
                if (!in_array($policyScopeParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$policyScopeParam}' for policyScopeParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$policyScopeParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$policyScopeParam}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isPolicyScopeProviderType($typeInfo)) {
                    throw new MapperParseException(
                        "policyScopeParam '{$policyScopeParam}' must implement \\Archetype\\Policy\\PolicyScopeProvider in {$interfaceFqcn}"
                    );
                }
                $policyScopeParamRoots[] = $policyScopeParam;
            }
            $tenantParamRoots = [];
            $tenantParam = $statement->getTenantParam();
            if ($tenantParam !== null) {
                if (!in_array($tenantParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$tenantParam}' for tenantParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$tenantParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$tenantParam}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "tenantParam '{$tenantParam}' must be scalar in {$interfaceFqcn}"
                    );
                }
                $tenantParamRoots[] = $tenantParam;
            }
            $auditBindParamRoots = [];
            foreach ($statement->getAuditBindParams() as $auditBindParam) {
                if (!in_array($auditBindParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$auditBindParam}' for auditActorParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$auditBindParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$auditBindParam}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "auditActorParam '{$auditBindParam}' must be scalar in {$interfaceFqcn}"
                    );
                }
                $auditBindParamRoots[] = $auditBindParam;
            }
            if ($bindNames !== [] && $statement->isDynamic()) {
                $this->validateBindExpressions($statement, $allowed, $paramTypes, $method, $interfaceFqcn);
            }
            $bindParamRoots = [];
            foreach ($statement->getBindParams() as $param) {
                if (in_array($param, $bindNames, true)) {
                    continue;
                }
                [$root, $property] = $this->splitPropertyPath($param, 'bind');
                if ($property !== null) {
                    if (!in_array($root, $allowed, true)) {
                        throw new MapperParseException("Unknown parameter '{$root}' for bind in {$interfaceFqcn}");
                    }
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isObjectParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for bind '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $bindParamRoots[] = $root;
                    continue;
                }

                if (!in_array($root, $allowed, true)) {
                    throw new MapperParseException("Unknown parameter '{$param}' for bind in {$interfaceFqcn}");
                }
                $typeInfo = $paramTypes[$root] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "Unsupported parameter type for bind '{$param}' in {$interfaceFqcn}"
                    );
                }
                $bindParamRoots[] = $root;
            }

            $selectKey = $statement->getSelectKey();
            $selectKeyParams = $selectKey ? array_merge($selectKey->getParams(), $selectKey->getTextParams()) : [];
            $keyFromParam = $selectKey?->getKeyFromParam();
            $testParams = $statement->getTestParams();
            $foreachCollections = $statement->getForeachCollections();
            $bindParams = $bindParamRoots;
            $keyParam = null;
            if ($selectKey !== null && $selectKey->getKeyProperty() !== null) {
                [$keyParam, $keyProperty] = $this->resolveKeyPropertyTarget(
                    $selectKey->getKeyProperty(),
                    $paramTypes,
                    [...$statementParams, ...$selectKeyParams]
                );
                $selectKey = new SelectKeyIr(
                    $selectKey->getSql(),
                    $selectKey->getOrder(),
                    $selectKey->getResultType(),
                    $selectKey->getParams(),
                    $selectKey->getTextParams(),
                    $keyProperty,
                    $keyParam,
                    $selectKey->getKeyFromParam()
                );
                $statement->setSelectKey($selectKey);
            }
            $selectKeyParamRoots = [];
            foreach ($selectKeyParams as $param) {
                [$root, $property] = $this->splitPropertyPath($param, 'selectKey placeholder');
                if ($property !== null) {
                    if (!in_array($root, $allowed, true)) {
                        throw new MapperParseException("Unknown parameter '{$root}' for selectKey in {$interfaceFqcn}");
                    }
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isObjectParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for selectKey placeholder '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $selectKeyParamRoots[] = $root;
                    continue;
                }

                if (!in_array($root, $allowed, true)) {
                    throw new MapperParseException("Unknown parameter '{$param}' for selectKey in {$interfaceFqcn}");
                }
                $typeInfo = $paramTypes[$root] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "Unsupported parameter type for selectKey placeholder '{$param}' in {$interfaceFqcn}"
                    );
                }
                $selectKeyParamRoots[] = $root;
            }

            $testParamRoots = [];
            foreach ($testParams as $param) {
                [$root, $property] = $this->splitPropertyPath($param, 'test expression');
                if ($property !== null) {
                    if (!in_array($root, $allowed, true)) {
                        throw new MapperParseException(
                            "Unknown parameter '{$root}' for test expression in {$interfaceFqcn}"
                        );
                    }
                    $typeInfo = $paramTypes[$root] ?? null;
                    if ($typeInfo === null) {
                        throw new MapperParseException("Missing type info for parameter '{$root}' in {$interfaceFqcn}");
                    }
                    if (!$this->isObjectOrArrayParamType($typeInfo)) {
                        throw new MapperParseException(
                            "Unsupported parameter type for test expression '{$param}' in {$interfaceFqcn}"
                        );
                    }
                    $testParamRoots[] = $root;
                    continue;
                }
                if (!in_array($root, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$param}' for test expression in {$interfaceFqcn}"
                    );
                }
                $testParamRoots[] = $root;
            }

            foreach ($foreachCollections as $param) {
                if (!in_array($param, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$param}' for foreach collection in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$param] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$param}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                    throw new MapperParseException(
                        "Unsupported parameter type for foreach collection '{$param}' in {$interfaceFqcn}"
                    );
                }
            }

            if ($keyFromParam !== null) {
                if (!in_array($keyFromParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$keyFromParam}' for selectKey keyFromParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$keyFromParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException(
                        "Missing type info for parameter '{$keyFromParam}' in {$interfaceFqcn}"
                    );
                }
                if (!$this->isAllowedScalarParamType($typeInfo)) {
                    throw new MapperParseException(
                        "Unsupported parameter type for selectKey keyFromParam '{$keyFromParam}' in {$interfaceFqcn}"
                    );
                }
            }

            $writeMapId = $statement->getWriteMapId();
            if ($writeMapId !== null) {
                $writeMap = $mapper->getWriteMap($writeMapId);
                if ($writeMap === null) {
                    throw new MapperParseException("Unknown writeMap id: {$writeMapId}");
                }
                $targetType = $this->normalizeClassName($writeMap->getType());
                $candidates = [];
                foreach ($paramTypes as $paramName => $typeInfo) {
                    if ($typeInfo['type'] === null || $typeInfo['builtin']) {
                        continue;
                    }
                    if ($this->normalizeClassName($typeInfo['type']) === $targetType) {
                        $candidates[] = $paramName;
                    }
                }
                $writeParam = $statement->getWriteParam();
                if ($writeParam !== null) {
                    if (!in_array($writeParam, $allowed, true)) {
                        throw new MapperParseException("Unknown parameter '{$writeParam}' for writeMap in {$interfaceFqcn}");
                    }
                    if (!in_array($writeParam, $candidates, true)) {
                        throw new MapperParseException(
                            "writeParam '{$writeParam}' does not match writeMap type '{$writeMap->getType()}'"
                        );
                    }
                } else {
                    if ($candidates === []) {
                        throw new MapperParseException(
                            "writeMap '{$writeMapId}' requires parameter of type '{$writeMap->getType()}'"
                        );
                    }
                    if (count($candidates) > 1) {
                        throw new MapperParseException(
                            "writeMap '{$writeMapId}' is ambiguous; use writeParam"
                        );
                    }
                    $statement->setWriteParam($candidates[0]);
                }
            }

            $assignToParam = $statement->getAssignToParam();
            if ($assignToParam !== null) {
                if (!in_array($assignToParam, $allowed, true)) {
                    throw new MapperParseException(
                        "Unknown parameter '{$assignToParam}' for assignToParam in {$interfaceFqcn}"
                    );
                }
                $typeInfo = $paramTypes[$assignToParam] ?? null;
                if ($typeInfo === null) {
                    throw new MapperParseException("Missing type info for parameter '{$assignToParam}' in {$interfaceFqcn}");
                }
                if (!$this->isObjectParamType($typeInfo)) {
                    throw new MapperParseException(
                        "assignToParam '{$assignToParam}' must reference an object parameter in {$interfaceFqcn}"
                    );
                }

                $returnType = $info['returnType'];
                if ($returnType !== null && $returnType !== 'mixed' && $returnType !== 'void') {
                    if ($this->isBuiltinType($returnType)) {
                        throw new MapperParseException(
                            "Unsupported return type '{$returnType}' with assignToParam in {$interfaceFqcn}"
                        );
                    }
                    if ($typeInfo['type'] === null || $typeInfo['builtin']) {
                        throw new MapperParseException(
                            "assignToParam '{$assignToParam}' requires class-typed parameter in {$interfaceFqcn}"
                        );
                    }
                    if ($this->normalizeClassName($typeInfo['type']) !== $this->normalizeClassName($returnType)) {
                        throw new MapperParseException(
                            "Return type '{$returnType}' does not match assignToParam '{$assignToParam}' in {$interfaceFqcn}"
                        );
                    }
                }
            }

            $used = array_values(array_unique([
                ...$statementParamRoots,
                ...$selectKeyParamRoots,
                ...$testParamRoots,
                ...$foreachCollections,
                ...$bindParams,
                ...$policyScopeParamRoots,
                ...$tenantParamRoots,
                ...$auditBindParamRoots,
            ]));
            if ($writeMapId !== null && $statement->getWriteParam() !== null) {
                $used[] = $statement->getWriteParam();
            }
            if ($assignToParam !== null) {
                $used[] = $assignToParam;
            }
            if ($criteriaParamName !== null) {
                $used[] = $criteriaParamName;
            }
            if ($projectionParamName !== null) {
                $used[] = $projectionParamName;
            }
            if ($paginationParamName !== null) {
                $used[] = $paginationParamName;
            }
            if ($bulkParam !== null) {
                $used[] = $bulkParam;
            }
            if ($withDeletedParam !== null) {
                $used[] = $withDeletedParam;
            }
            $used = array_values(array_unique($used));
            if ($keyFromParam !== null) {
                $used[] = $keyFromParam;
            }
            $extra = array_values(array_diff($allowed, $used));
            if ($keyParam !== null) {
                $extra = array_values(array_diff($extra, [$keyParam]));
            }
            if ($selectKey !== null && $selectKey->getKeyProperty() !== null) {
                $extra = $this->filterUnusedObjectParams($extra, $paramTypes);
            }
            if ($extra !== []) {
                throw new MapperParseException(
                    'Interface parameters not used in SQL for ' . $method . ': ' . implode(', ', $extra)
                );
            }
            $statement->setReturnType($info['returnType'], $info['returnAllowsNull']);
            $statement->setParamOrder($allowed);
        }

        return $methodParams;
    }

    /**
     * @param string[] $methodParams
     * @param array<string, array{type:?string, allowsNull:bool, builtin:bool}> $paramTypes
     */
    private function validateBindExpressions(
        StatementIr $statement,
        array $methodParams,
        array $paramTypes,
        string $method,
        string $interfaceFqcn
    ): void {
        $nodes = $statement->getSqlNodes();
        if ($nodes === null) {
            return;
        }
        $bindNames = $statement->getBindNames();
        if ($bindNames === []) {
            return;
        }

        $methodParamSet = array_fill_keys($methodParams, true);
        $bindNameSet = array_fill_keys($bindNames, true);
        $seen = [];
        $this->validateBindNodes(
            $nodes,
            $methodParamSet,
            $paramTypes,
            $bindNameSet,
            $seen,
            [],
            [],
            $method,
            $interfaceFqcn
        );
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @param array<string,bool> $methodParams
     * @param array<string, array{type:?string, allowsNull:bool, builtin:bool}> $paramTypes
     * @param array<string,bool> $bindNames
     * @param array<string,bool> $seen
     * @param array<string,bool> $availableBinds
     * @param array<string,string> $locals
     */
    private function validateBindNodes(
        array $nodes,
        array $methodParams,
        array $paramTypes,
        array $bindNames,
        array &$seen,
        array $availableBinds,
        array $locals,
        string $method,
        string $interfaceFqcn
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlBindNode) {
                $name = $node->getName();
                if (isset($seen[$name])) {
                    throw new MapperParseException("Duplicate <bind> name: {$name}");
                }
                foreach ($node->getExpr()->getParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    [$root, $property] = $this->splitPropertyPath($param, 'bind');
                    if ($property !== null) {
                        if (isset($methodParams[$root])) {
                            $typeInfo = $paramTypes[$root] ?? null;
                            if ($typeInfo === null) {
                                throw new MapperParseException(
                                    "Missing type info for parameter '{$root}' in {$interfaceFqcn}"
                                );
                            }
                            if (!$this->isObjectParamType($typeInfo)) {
                                throw new MapperParseException(
                                    "Unsupported parameter type for bind '{$param}' in {$interfaceFqcn}"
                                );
                            }
                            continue;
                        }
                        throw new MapperParseException("Unknown parameter '{$root}' for bind in {$interfaceFqcn}");
                    }
                    if (isset($methodParams[$root])) {
                        $typeInfo = $paramTypes[$root] ?? null;
                        if ($typeInfo === null) {
                            throw new MapperParseException(
                                "Missing type info for parameter '{$root}' in {$interfaceFqcn}"
                            );
                        }
                        if (!$this->isAllowedScalarParamType($typeInfo)) {
                            throw new MapperParseException(
                                "Unsupported parameter type for bind '{$param}' in {$interfaceFqcn}"
                            );
                        }
                        continue;
                    }
                    if (isset($availableBinds[$root])) {
                        continue;
                    }
                    if (isset($bindNames[$root])) {
                        throw new MapperParseException(
                            "Bind '{$root}' used before definition in {$method}"
                        );
                    }
                    throw new MapperParseException("Unknown parameter '{$param}' for bind in {$interfaceFqcn}");
                }
                $seen[$name] = true;
                $availableBinds[$name] = true;
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlTextNode) {
                $nodeParams = array_merge($node->getParams(), $node->getTextParams());
                foreach ($nodeParams as $param) {
                    if ($this->isLocalParam($param, $locals)
                        || isset($methodParams[$param])
                        || isset($availableBinds[$param])
                    ) {
                        continue;
                    }
                    if (isset($bindNames[$param])) {
                        throw new MapperParseException(
                            "Bind '{$param}' used before definition in {$method}"
                        );
                    }
                }
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlIfNode) {
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $locals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    $this->validateBindNodes(
                        $when->getChildren(),
                        $methodParams,
                        $paramTypes,
                        $bindNames,
                        $seen,
                        $availableBinds,
                        $locals,
                        $method,
                        $interfaceFqcn
                    );
                }
                $otherwise = $node->getOtherwise();
                if ($otherwise !== null) {
                    $this->validateBindNodes(
                        $otherwise,
                        $methodParams,
                        $paramTypes,
                        $bindNames,
                        $seen,
                        $availableBinds,
                        $locals,
                        $method,
                        $interfaceFqcn
                    );
                }
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlWhereNode) {
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $locals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlSetNode) {
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $locals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlTrimNode) {
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $locals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
            if ($node instanceof \Archetype\Codegen\Ir\Sql\SqlForeachNode) {
                $nextLocals = $locals;
                $nextLocals[$node->getItem()] = 'item';
                if ($node->getIndex() !== null) {
                    $nextLocals[$node->getIndex()] = 'index';
                }
                $this->validateBindNodes(
                    $node->getChildren(),
                    $methodParams,
                    $paramTypes,
                    $bindNames,
                    $seen,
                    $availableBinds,
                    $nextLocals,
                    $method,
                    $interfaceFqcn
                );
                continue;
            }
        }
    }

    private function validateReturnTypes(MapperIr $mapper): void
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT) {
                $this->validateSelectReturnType($mapper, $statement);
                $this->validateInsertReturningScalar($statement);
                continue;
            }
            if ($statement->getKind() === StatementIr::KIND_INSERT && $statement->getReturning() === '*') {
                if ($statement->getResultMapId() !== null) {
                    $this->validateInsertReturningObjectType($mapper, $statement);
                } else {
                    $this->validateInsertReturningRawType($statement);
                }
            } else {
                $this->validateDmlReturnType($statement);
            }
            $this->validateInsertReturningScalar($statement);
        }
        $this->validateSelectKeys($mapper);
    }

    /**
     * @param array<string, array{
     *   params:string[],
     *   paramTypes:array<string, array{type:?string, allowsNull:bool, builtin:bool}>,
     *   returnType:?string,
     *   returnAllowsNull:bool
     * }> $methodParams
     */
    private function validateRelationSelectStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                $selectId = $relation->getSelectId();
                if ($selectId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($selectId);
                if ($statement === null) {
                    throw new MapperParseException("Unknown select statement for relation '{$relation->getProperty()}': {$selectId}");
                }
                if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                    throw new MapperParseException("Relation select '{$selectId}' must reference a <select> statement");
                }
                $usedParams = $this->statementUsedParams($statement);
                $paramMap = $relation->getSelectParamMap();
                if ($paramMap === null) {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException("Relation select '{$selectId}' must have exactly one parameter");
                    }
                } else {
                    if (count($usedParams) !== count($paramMap)) {
                        throw new MapperParseException(
                            "Relation select '{$selectId}' parameter mapping does not match select parameters"
                        );
                    }
                    foreach (array_keys($paramMap) as $paramName) {
                        if (!in_array($paramName, $usedParams, true)) {
                            throw new MapperParseException(
                                "Relation select '{$selectId}' parameter mapping references unknown param '{$paramName}'"
                            );
                        }
                    }
                }
                $returnType = $statement->getReturnType() ?? 'mixed';
                if ($relation->isSelectBatch()) {
                    $batchSelectId = $relation->getSelectBatchId() ?? $selectId;
                    $batchStatement = $mapper->getStatement($batchSelectId);
                    if ($batchStatement === null) {
                        throw new MapperParseException(
                            "Unknown batch select statement for relation '{$relation->getProperty()}': {$batchSelectId}"
                        );
                    }
                    if ($batchStatement->getKind() !== StatementIr::KIND_SELECT) {
                        throw new MapperParseException(
                            "Relation batch select '{$batchSelectId}' must reference a <select> statement"
                        );
                    }
                    $batchParams = $this->statementUsedParams($batchStatement);
                    $batchParam = $relation->getBatchParam();
                    if ($batchParam !== null) {
                        if ($batchParams !== [$batchParam]) {
                            throw new MapperParseException(
                                "Relation batch select '{$batchSelectId}' must use only parameter '{$batchParam}'"
                            );
                        }
                    } else {
                        if (count($batchParams) !== 1) {
                            throw new MapperParseException(
                                "Relation batch select '{$batchSelectId}' must have exactly one parameter"
                            );
                        }
                        $batchParam = $batchParams[0];
                    }
                    if ($methodParams !== []) {
                        $methodInfo = $methodParams[$batchSelectId] ?? null;
                        if ($methodInfo === null) {
                            throw new MapperParseException(
                                "Method not found in interface for relation select '{$batchSelectId}'"
                            );
                        }
                        $typeInfo = $batchParam !== null
                            ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                            : null;
                        if ($typeInfo === null) {
                            throw new MapperParseException(
                                "Missing type info for parameter '{$batchParam}' in {$batchSelectId}"
                            );
                        }
                        if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                            $interface = $mapper->getInterface();
                            $suffix = $interface ? " in {$interface}" : '';
                            throw new MapperParseException(
                                "Relation batch select '{$batchSelectId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                            );
                        }
                    }
                    $batchReturnType = $batchStatement->getReturnType() ?? 'mixed';
                    if ($batchReturnType !== 'mixed' && !in_array($batchReturnType, ['array', 'iterable'], true)) {
                        throw new MapperParseException(
                            "Relation batch select '{$batchSelectId}' must return array/iterable for '{$relation->getProperty()}'"
                        );
                    }
                    $resultMapId = $batchStatement->getResultMapId();
                    if ($resultMapId === null) {
                        throw new MapperParseException(
                            "Relation batch select '{$batchSelectId}' requires a resultMap to map the key column"
                        );
                    }
                    $target = $mapper->getResultMap($resultMapId);
                    if ($target === null) {
                        throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
                    }
                    $columns = $paramMap === null
                        ? [$relation->getSelectColumn()]
                        : array_values($paramMap);
                    foreach ($columns as $column) {
                        $found = false;
                        foreach ($target->getFields() as $field) {
                            if ($field->getColumn() === $column) {
                                $found = true;
                                break;
                            }
                        }
                        if (!$found) {
                            throw new MapperParseException(
                                "Relation batch select '{$batchSelectId}' requires column '{$column}' in resultMap '{$resultMapId}'"
                            );
                        }
                    }
                    continue;
                }
                if ($relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                    if ($returnType !== 'mixed' && !in_array($returnType, ['array', 'iterable'], true)) {
                        throw new MapperParseException(
                            "Relation select '{$selectId}' must return array/iterable for collection '{$relation->getProperty()}'"
                        );
                    }
                } else {
                    if (in_array($returnType, ['array', 'iterable'], true)) {
                        throw new MapperParseException(
                            "Relation select '{$selectId}' must not return array/iterable for association '{$relation->getProperty()}'"
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<string, array{
     *   paramTypes: array<string, array{type:?string, allowsNull:bool, builtin:bool}>,
     *   returnType: string,
     * }> $methodParams
     */
    private function validateRelationUpdateBatchStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $updateBatchId = $relation->getUpdateBatchId();
                if ($updateBatchId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($updateBatchId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown updateBatch statement for relation '{$relation->getProperty()}': {$updateBatchId}"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
                    throw new MapperParseException(
                        "updateBatch statement '{$updateBatchId}' must reference an <update> statement"
                    );
                }
                $usedParams = $this->statementUsedParams($statement);
                $batchParam = $relation->getUpdateBatchParam();
                if ($batchParam !== null) {
                    if ($usedParams !== [$batchParam]) {
                        throw new MapperParseException(
                            "updateBatch statement '{$updateBatchId}' must use only parameter '{$batchParam}'"
                        );
                    }
                } else {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException(
                            "updateBatch statement '{$updateBatchId}' must have exactly one parameter"
                        );
                    }
                    $batchParam = $usedParams[0];
                }
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$updateBatchId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for updateBatch '{$updateBatchId}'"
                        );
                    }
                    $typeInfo = $batchParam !== null
                        ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                        : null;
                    if ($typeInfo === null) {
                        throw new MapperParseException(
                            "Missing type info for parameter '{$batchParam}' in {$updateBatchId}"
                        );
                    }
                    if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                        $interface = $mapper->getInterface();
                        $suffix = $interface ? " in {$interface}" : '';
                        throw new MapperParseException(
                            "updateBatch '{$updateBatchId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<string, array{
     *   paramTypes: array<string, array{type:?string, allowsNull:bool, builtin:bool}>,
     *   returnType: string,
     * }> $methodParams
     */
    private function validateRelationInsertBatchStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $insertBatchId = $relation->getInsertBatchId();
                if ($insertBatchId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($insertBatchId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown insertBatch statement for relation '{$relation->getProperty()}': {$insertBatchId}"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_INSERT) {
                    throw new MapperParseException(
                        "insertBatch statement '{$insertBatchId}' must reference an <insert> statement"
                    );
                }
                $usedParams = $this->statementUsedParams($statement);
                $batchParam = $relation->getInsertBatchParam();
                if ($batchParam !== null) {
                    if ($usedParams !== [$batchParam]) {
                        throw new MapperParseException(
                            "insertBatch statement '{$insertBatchId}' must use only parameter '{$batchParam}'"
                        );
                    }
                } else {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException(
                            "insertBatch statement '{$insertBatchId}' must have exactly one parameter"
                        );
                    }
                    $batchParam = $usedParams[0];
                }
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$insertBatchId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for insertBatch '{$insertBatchId}'"
                        );
                    }
                    $typeInfo = $batchParam !== null
                        ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                        : null;
                    if ($typeInfo === null) {
                        throw new MapperParseException(
                            "Missing type info for parameter '{$batchParam}' in {$insertBatchId}"
                        );
                    }
                    if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                        $interface = $mapper->getInterface();
                        $suffix = $interface ? " in {$interface}" : '';
                        throw new MapperParseException(
                            "insertBatch '{$insertBatchId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<string, array{
     *   paramTypes: array<string, array{type:?string, allowsNull:bool, builtin:bool}>,
     *   returnType: string,
     * }> $methodParams
     */
    private function validateRelationDeleteBatchStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $deleteBatchId = $relation->getDeleteBatchId();
                if ($deleteBatchId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($deleteBatchId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown deleteBatch statement for relation '{$relation->getProperty()}': {$deleteBatchId}"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_DELETE) {
                    throw new MapperParseException(
                        "deleteBatch statement '{$deleteBatchId}' must reference a <delete> statement"
                    );
                }
                $usedParams = $this->statementUsedParams($statement);
                $batchParam = $relation->getDeleteBatchParam();
                if ($batchParam !== null) {
                    if ($usedParams !== [$batchParam]) {
                        throw new MapperParseException(
                            "deleteBatch statement '{$deleteBatchId}' must use only parameter '{$batchParam}'"
                        );
                    }
                } else {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException(
                            "deleteBatch statement '{$deleteBatchId}' must have exactly one parameter"
                        );
                    }
                    $batchParam = $usedParams[0];
                }
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$deleteBatchId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for deleteBatch '{$deleteBatchId}'"
                        );
                    }
                    $typeInfo = $batchParam !== null
                        ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                        : null;
                    if ($typeInfo === null) {
                        throw new MapperParseException(
                            "Missing type info for parameter '{$batchParam}' in {$deleteBatchId}"
                        );
                    }
                    if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                        $interface = $mapper->getInterface();
                        $suffix = $interface ? " in {$interface}" : '';
                        throw new MapperParseException(
                            "deleteBatch '{$deleteBatchId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<string, array{
     *   paramTypes: array<string, array{type:?string, allowsNull:bool, builtin:bool}>,
     *   returnType: string,
     * }> $methodParams
     */
    private function validateRelationDetachBatchStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $detachBatchId = $relation->getDetachBatchId();
                if ($detachBatchId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($detachBatchId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown detachBatch statement for relation '{$relation->getProperty()}': {$detachBatchId}"
                    );
                }
                $kind = $statement->getKind();
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MapperParseException(
                        "detachBatch statement '{$detachBatchId}' must reference an <update> or <delete> statement"
                    );
                }
                $usedParams = $this->statementUsedParams($statement);
                $batchParam = $relation->getDetachBatchParam();
                if ($batchParam !== null) {
                    if ($usedParams !== [$batchParam]) {
                        throw new MapperParseException(
                            "detachBatch statement '{$detachBatchId}' must use only parameter '{$batchParam}'"
                        );
                    }
                } else {
                    if (count($usedParams) !== 1) {
                        throw new MapperParseException(
                            "detachBatch statement '{$detachBatchId}' must have exactly one parameter"
                        );
                    }
                    $batchParam = $usedParams[0];
                }
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$detachBatchId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for detachBatch '{$detachBatchId}'"
                        );
                    }
                    $typeInfo = $batchParam !== null
                        ? ($methodInfo['paramTypes'][$batchParam] ?? null)
                        : null;
                    if ($typeInfo === null) {
                        throw new MapperParseException(
                            "Missing type info for parameter '{$batchParam}' in {$detachBatchId}"
                        );
                    }
                    if (!$this->isAllowedForeachCollectionType($typeInfo)) {
                        $interface = $mapper->getInterface();
                        $suffix = $interface ? " in {$interface}" : '';
                        throw new MapperParseException(
                            "detachBatch '{$detachBatchId}' parameter '{$batchParam}' must be array/iterable{$suffix}"
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<string, array{
     *   paramTypes: array<string, array{type:?string, allowsNull:bool, builtin:bool}>,
     *   returnType: string,
     * }> $methodParams
     */
    private function validateRelationOrphanRemovalByOwnerStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                $deleteByOwnerId = $relation->getOrphanRemovalByOwnerId();
                if ($deleteByOwnerId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($deleteByOwnerId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown orphanRemovalByOwner statement for relation '{$relation->getProperty()}': {$deleteByOwnerId}"
                    );
                }
                if ($statement->getKind() !== StatementIr::KIND_DELETE) {
                    throw new MapperParseException(
                        "orphanRemovalByOwner statement '{$deleteByOwnerId}' must reference a <delete> statement"
                    );
                }
                $objectParams = [];
                $ownerType = $this->normalizeClassName($resultMap->getType());
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$deleteByOwnerId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for orphanRemovalByOwner '{$deleteByOwnerId}'"
                        );
                    }
                    foreach ($methodInfo['paramTypes'] as $name => $typeInfo) {
                        if (!$this->isObjectParamType($typeInfo)) {
                            continue;
                        }
                        $type = $typeInfo['type'];
                        $objectParams[$name] = $type !== null ? $this->normalizeClassName($type) : null;
                    }
                }
                $ownerFields = [];
                foreach ($resultMap->getFields() as $field) {
                    $ownerFields[$field->getProperty()] = true;
                }
                $writeMapColumns = [];
                $writeMapId = $statement->getWriteMapId();
                if ($writeMapId !== null) {
                    $writeMap = $mapper->getWriteMap($writeMapId);
                    if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === $ownerType) {
                        foreach ($writeMap->getFields() as $field) {
                            $writeMapColumns[$field->getColumn()] = true;
                        }
                    }
                }
                $usedParams = $this->statementUsedParams($statement);
                foreach ($usedParams as $param) {
                    [$root, $property] = $this->splitPropertyPath($param, 'orphanRemovalByOwner');
                    if (array_key_exists($root, $objectParams)) {
                        $rootType = $objectParams[$root];
                        if ($rootType !== $ownerType) {
                            $typeLabel = $rootType ?? 'object';
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' must not use child parameter '{$root}' ({$typeLabel})"
                            );
                        }
                        if ($property !== null && !isset($ownerFields[$property])) {
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        if ($property === null) {
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' must use owner property for '{$root}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null && $objectParams === []) {
                        if (!isset($ownerFields[$property])) {
                            throw new MapperParseException(
                                "orphanRemovalByOwner statement '{$deleteByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null) {
                        throw new MapperParseException(
                            "orphanRemovalByOwner statement '{$deleteByOwnerId}' must reference owner parameter '{$root}'"
                        );
                    }
                    if (isset($ownerFields[$root]) || isset($writeMapColumns[$root])) {
                        continue;
                    }
                    throw new MapperParseException(
                        "orphanRemovalByOwner statement '{$deleteByOwnerId}' uses unsupported parameter '{$root}'"
                    );
                }
            }
        }
    }

    /**
     * @param array<string, array{
     *   paramTypes: array<string, array{type:?string, allowsNull:bool, builtin:bool}>,
     *   returnType: string,
     * }> $methodParams
     */
    private function validateRelationUnlinkByOwnerStatements(MapperIr $mapper, array $methodParams): void
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
            foreach ($relations as $relation) {
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                    continue;
                }
                $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
                if ($unlinkByOwnerId === null) {
                    continue;
                }
                $statement = $mapper->getStatement($unlinkByOwnerId);
                if ($statement === null) {
                    throw new MapperParseException(
                        "Unknown unlinkByOwner statement for relation '{$relation->getProperty()}': {$unlinkByOwnerId}"
                    );
                }
                $kind = $statement->getKind();
                if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                    throw new MapperParseException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' must reference an <update> or <delete> statement"
                    );
                }
                $objectParams = [];
                $ownerType = $this->normalizeClassName($resultMap->getType());
                if ($methodParams !== []) {
                    $methodInfo = $methodParams[$unlinkByOwnerId] ?? null;
                    if ($methodInfo === null) {
                        throw new MapperParseException(
                            "Method not found in interface for unlinkByOwner '{$unlinkByOwnerId}'"
                        );
                    }
                    foreach ($methodInfo['paramTypes'] as $name => $typeInfo) {
                        if (!$this->isObjectParamType($typeInfo)) {
                            continue;
                        }
                        $type = $typeInfo['type'];
                        $objectParams[$name] = $type !== null ? $this->normalizeClassName($type) : null;
                    }
                }
                $ownerFields = [];
                foreach ($resultMap->getFields() as $field) {
                    $ownerFields[$field->getProperty()] = true;
                }
                $writeMapColumns = [];
                $writeMapId = $statement->getWriteMapId();
                if ($writeMapId !== null) {
                    $writeMap = $mapper->getWriteMap($writeMapId);
                    if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === $ownerType) {
                        foreach ($writeMap->getFields() as $field) {
                            $writeMapColumns[$field->getColumn()] = true;
                        }
                    }
                }
                $usedParams = $this->statementUsedParams($statement);
                foreach ($usedParams as $param) {
                    [$root, $property] = $this->splitPropertyPath($param, 'unlinkByOwner');
                    if (array_key_exists($root, $objectParams)) {
                        $rootType = $objectParams[$root];
                        if ($rootType !== $ownerType) {
                            $typeLabel = $rootType ?? 'object';
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' must not use child parameter '{$root}' ({$typeLabel})"
                            );
                        }
                        if ($property !== null && !isset($ownerFields[$property])) {
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        if ($property === null) {
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' must use owner property for '{$root}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null && $objectParams === []) {
                        if (!isset($ownerFields[$property])) {
                            throw new MapperParseException(
                                "unlinkByOwner statement '{$unlinkByOwnerId}' uses unknown owner property '{$property}'"
                            );
                        }
                        continue;
                    }
                    if ($property !== null) {
                        throw new MapperParseException(
                            "unlinkByOwner statement '{$unlinkByOwnerId}' must reference owner parameter '{$root}'"
                        );
                    }
                    if (isset($ownerFields[$root]) || isset($writeMapColumns[$root])) {
                        continue;
                    }
                    throw new MapperParseException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' uses unsupported parameter '{$root}'"
                    );
                }
            }
        }
    }

    /**
     * @return string[]
     */
    private function statementUsedParams(StatementIr $statement): array
    {
        $used = [
            ...$statement->getParamNames(),
            ...$statement->getForeachCollections(),
            ...$statement->getBindParams(),
            ...$statement->getTestParams(),
        ];
        if ($statement->getBulkParam() !== null) {
            $used[] = $statement->getBulkParam();
        }
        return array_values(array_unique($used));
    }

    private function validateSelectReturnType(MapperIr $mapper, StatementIr $statement): void
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $kind = $statement->getKind();
        $selectResultType = $statement->getSelectResultType();

        if ($statement->isStream() && $type !== 'iterable' && $type !== 'mixed') {
            throw new MapperParseException(
                "stream select requires return type 'iterable' (or 'mixed'): {$statement->getId()}"
            );
        }

        if (in_array($type, ['self', 'static', 'parent'], true)) {
            throw new MapperParseException("Unsupported return type '{$type}' for {$kind}");
        }

        if ($selectResultType !== null) {
            $this->assertSelectResultType($selectResultType);

            if ($selectResultType === 'array') {
                if ($type === 'mixed') {
                    trigger_error(
                        "Return type 'mixed' for select is allowed but not recommended: {$statement->getId()}",
                        E_USER_WARNING
                    );
                    return;
                }
                if ($type === 'array' || $type === 'iterable') {
                    return;
                }
                throw new MapperParseException("Unsupported return type for select resultType: {$type}");
            }

            if ($type === 'mixed') {
                trigger_error(
                    "Return type 'mixed' for select is allowed but not recommended: {$statement->getId()}",
                    E_USER_WARNING
                );
                return;
            }

            if ($type === 'array' || $type === 'iterable') {
                return;
            }

            if (!$this->isBuiltinType($type) || $type === 'null' || $type === 'void') {
                throw new MapperParseException("Unsupported return type for select resultType: {$type}");
            }

            if ($type !== $selectResultType) {
                throw new MapperParseException(
                    "Select resultType '{$selectResultType}' does not match return type '{$type}'"
                );
            }
            return;
        }

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for select is allowed but not recommended: {$statement->getId()}",
                E_USER_WARNING
            );
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            return;
        }

        if ($this->isBuiltinType($type)) {
            throw new MapperParseException("Unsupported return type for select: {$type}");
        }

        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            throw new MapperParseException('Select without resultMap is not allowed');
        }

        $resultMap = $mapper->getResultMap($resultMapId);
        if ($resultMap === null) {
            throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
        }

        $expected = $this->normalizeClassName($resultMap->getType());
        $actual = $this->normalizeClassName($type);
        if ($expected !== $actual) {
            throw new MapperParseException(
                "Select return type '{$type}' does not match resultMap type '{$resultMap->getType()}'"
            );
        }
    }

    private function validateDmlReturnType(StatementIr $statement): void
    {
        $type = $statement->getReturnType() ?? 'mixed';
        $kind = $statement->getKind();

        if (in_array($type, ['self', 'static', 'parent'], true)) {
            throw new MapperParseException("Unsupported return type '{$type}' for {$kind}");
        }

        if ($type === 'mixed' || $type === 'void' || $type === 'bool') {
            return;
        }

        if ($kind === StatementIr::KIND_INSERT) {
            if (in_array($type, ['int', 'string'], true)) {
                return;
            }
            throw new MapperParseException("Unsupported return type for insert: {$type}");
        }

        if (in_array($type, ['int'], true)) {
            return;
        }

        throw new MapperParseException("Unsupported return type for {$kind}: {$type}");
    }

    private function validateSelectKeys(MapperIr $mapper): void
    {
        foreach ($mapper->getStatements() as $statement) {
            $selectKey = $statement->getSelectKey();
            if ($selectKey === null) {
                continue;
            }
            if ($statement->getKind() !== StatementIr::KIND_INSERT) {
                throw new MapperParseException('<selectKey> is only allowed inside <insert>');
            }
            if ($selectKey->getKeyProperty() !== null && $mapper->getInterface() === null) {
                throw new MapperParseException('<selectKey keyProperty> requires mapper interface');
            }
            if ($selectKey->getKeyFromParam() !== null && $mapper->getInterface() === null) {
                throw new MapperParseException('<selectKey keyFromParam> requires mapper interface');
            }

            $type = $statement->getReturnType() ?? 'mixed';
            if ($type === 'mixed') {
                continue;
            }
            if (in_array($type, ['void', 'bool', 'array', 'iterable', 'null'], true)) {
                throw new MapperParseException("Unsupported return type with selectKey: {$type}");
            }
            if ($this->isBuiltinType($type) && !in_array($type, ['int', 'string'], true)) {
                throw new MapperParseException("Unsupported return type with selectKey: {$type}");
            }

            $resultType = $selectKey->getResultType();
            if ($resultType !== null && $resultType !== $type) {
                throw new MapperParseException(
                    "selectKey resultType '{$resultType}' does not match method return type '{$type}'"
                );
            }
            if ($selectKey->getKeyProperty() !== null && $selectKey->getKeyParam() === null) {
                throw new MapperParseException('selectKey keyProperty could not be resolved');
            }
        }
    }

    private function validateInsertReturningScalar(StatementIr $statement): void
    {
        $returning = $statement->getReturning();
        if ($returning === null || $returning === '*') {
            return;
        }
        if ($statement->getKind() !== StatementIr::KIND_INSERT) {
            throw new MapperParseException('returning is only allowed inside <insert>');
        }
        if ($statement->getResultMapId() !== null) {
            throw new MapperParseException('returning scalar cannot be combined with resultMap');
        }

        $type = $statement->getReturnType() ?? 'mixed';
        if ($type === 'mixed') {
            return;
        }
        if (in_array($type, ['void', 'bool', 'array', 'iterable', 'null'], true)) {
            throw new MapperParseException("Unsupported return type with returning: {$type}");
        }
        if ($this->isBuiltinType($type) && !in_array($type, ['int', 'string'], true)) {
            throw new MapperParseException("Unsupported return type with returning: {$type}");
        }
    }

    private function validateInsertReturningObjectType(MapperIr $mapper, StatementIr $statement): void
    {
        if ($statement->getReturning() !== '*') {
            return;
        }
        if ($statement->getKind() !== StatementIr::KIND_INSERT) {
            throw new MapperParseException('returning is only allowed inside <insert>');
        }

        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            throw new MapperParseException('insert returning="*" requires resultMap');
        }
        $resultMap = $mapper->getResultMap($resultMapId);
        if ($resultMap === null) {
            throw new MapperParseException("Unknown resultMap id: {$resultMapId}");
        }

        $type = $statement->getReturnType() ?? 'mixed';
        $assignToParam = $statement->getAssignToParam();
        if (in_array($type, ['self', 'static', 'parent'], true)) {
            throw new MapperParseException("Unsupported return type '{$type}' for insert returning");
        }

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for insert returning is allowed but not recommended: {$statement->getId()}",
                E_USER_WARNING
            );
            return;
        }

        if ($assignToParam !== null && $type === 'void') {
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            if ($assignToParam !== null) {
                throw new MapperParseException("Unsupported return type '{$type}' with assignToParam");
            }
            return;
        }

        if ($this->isBuiltinType($type)) {
            throw new MapperParseException("Unsupported return type with returning: {$type}");
        }

        $expected = $this->normalizeClassName($resultMap->getType());
        $actual = $this->normalizeClassName($type);
        if ($expected !== $actual) {
            throw new MapperParseException(
                "Insert returning type '{$type}' does not match resultMap type '{$resultMap->getType()}'"
            );
        }
    }

    private function validateInsertReturningRawType(StatementIr $statement): void
    {
        if ($statement->getReturning() !== '*' || $statement->getResultMapId() !== null) {
            return;
        }
        if ($statement->getKind() !== StatementIr::KIND_INSERT) {
            throw new MapperParseException('returning is only allowed inside <insert>');
        }

        $type = $statement->getReturnType() ?? 'mixed';
        if (in_array($type, ['self', 'static', 'parent'], true)) {
            throw new MapperParseException("Unsupported return type '{$type}' for insert returning");
        }

        if ($type === 'mixed') {
            trigger_error(
                "Return type 'mixed' for insert returning is allowed but not recommended: {$statement->getId()}",
                E_USER_WARNING
            );
            return;
        }

        if ($type === 'array' || $type === 'iterable') {
            return;
        }

        if ($this->isBuiltinType($type)) {
            throw new MapperParseException("Unsupported return type with returning: {$type}");
        }

        throw new MapperParseException("Unsupported return type with returning: {$type}");
    }

    private function assertAllowedAttributes(DOMElement $node, array $allowed): void
    {
        $set = array_fill_keys($allowed, true);
        foreach ($node->attributes ?? [] as $attr) {
            if ($this->isIgnorableXmlAttribute($attr->nodeName, $attr->prefix ?? '', $attr->namespaceURI ?? '', $attr->localName ?? '')) {
                continue;
            }
            if (!isset($set[$attr->nodeName])) {
                throw new MapperParseException("Unsupported attribute '{$attr->nodeName}' in <{$node->nodeName}>");
            }
        }
    }

    private function isIgnorableXmlAttribute(
        string $nodeName,
        string $prefix,
        string $namespaceUri,
        string $localName
    ): bool {
        if ($nodeName === 'xmlns' || $prefix === 'xmlns' || $namespaceUri === 'http://www.w3.org/2000/xmlns/') {
            return true;
        }
        if ($namespaceUri !== 'http://www.w3.org/2001/XMLSchema-instance') {
            return false;
        }

        return $localName === 'noNamespaceSchemaLocation' || $localName === 'schemaLocation';
    }

    private function requireAttribute(DOMElement $node, string $name): string
    {
        $value = $node->getAttribute($name);
        if ($value === '') {
            throw new MapperParseException("Missing required attribute '{$name}' in <{$node->nodeName}>");
        }
        return $value;
    }

    private function readOptionalNonEmptyAttribute(DOMElement $node, string $name): ?string
    {
        if (!$node->hasAttribute($name)) {
            return null;
        }
        $value = trim($node->getAttribute($name));
        if ($value === '') {
            throw new MapperParseException("Attribute '{$name}' is empty in <{$node->nodeName}>");
        }
        return $value;
    }

    private function parsePositiveIntAttribute(DOMElement $node, string $name): ?int
    {
        $raw = $this->readOptionalNonEmptyAttribute($node, $name);
        if ($raw === null) {
            return null;
        }
        if (!ctype_digit($raw)) {
            throw new MapperParseException("Invalid integer value for attribute '{$name}' in <{$node->nodeName}>");
        }
        $value = (int)$raw;
        if ($value <= 0) {
            throw new MapperParseException("Attribute '{$name}' must be a positive integer in <{$node->nodeName}>");
        }
        return $value;
    }

    private function normalizeUpsertDialect(string $value, string $statementId): string
    {
        $normalized = strtolower(str_replace('-', '_', trim($value)));
        return match ($normalized) {
            'pg', 'postgres', 'postgresql' => 'pg',
            'mysql', 'mariadb' => 'mysql',
            default => throw new MapperParseException(
                "Unsupported upsert dialect '{$value}' for <insert id=\"{$statementId}\">"
            ),
        };
    }

    private function normalizeResultCacheMode(?string $raw, string $context): string
    {
        if ($raw === null) {
            return StatementIr::RESULT_CACHE_MODE_NORMAL;
        }

        $normalized = strtolower(str_replace('-', '_', trim($raw)));
        if (str_starts_with($normalized, 'mode_')) {
            $normalized = substr($normalized, 5);
        }

        return match ($normalized) {
            StatementIr::RESULT_CACHE_MODE_NORMAL,
            StatementIr::RESULT_CACHE_MODE_GET,
            StatementIr::RESULT_CACHE_MODE_PUT,
            StatementIr::RESULT_CACHE_MODE_REFRESH => $normalized,
            default => throw new MapperParseException(
                "Unsupported cacheMode '{$raw}' in {$context}. Allowed: normal, get, put, refresh."
            ),
        };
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

    /**
     * @return string[]
     */
    private function parseRegionList(?string $raw, string $attribute, string $context): array
    {
        if ($raw === null) {
            return [];
        }

        $items = explode(',', $raw);
        $seen = [];
        $result = [];
        foreach ($items as $item) {
            $name = trim($item);
            if ($name === '') {
                throw new MapperParseException("Empty region name in {$attribute} for {$context}");
            }
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $result[] = $name;
        }

        return $result;
    }

    /**
     * @return string[]
     */
    private function parseIdentifierList(?string $raw, string $attribute): array
    {
        if ($raw === null) {
            return [];
        }
        $items = array_map('trim', explode(',', $raw));
        $items = array_values(array_filter($items, static fn(string $item): bool => $item !== ''));
        if ($items === []) {
            return [];
        }
        $seen = [];
        $result = [];
        foreach ($items as $item) {
            if (!$this->isValidIdentifier($item)) {
                throw new MapperParseException("Invalid identifier '{$item}' in {$attribute}");
            }
            if (isset($seen[$item])) {
                continue;
            }
            $seen[$item] = true;
            $result[] = $item;
        }
        return $result;
    }

    private function isNestedProperty(string $property): bool
    {
        return str_contains($property, '.') || str_contains($property, '[') || str_contains($property, ']');
    }

    private function looksLikeColumnMap(string $value): bool
    {
        $value = trim($value);
        return str_starts_with($value, '{');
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

    /**
     * @return string[]
     */
    private function resultMapColumns(MapperIr $mapper, ResultMapIr $map): array
    {
        $columns = [];
        foreach ($map->getFields() as $field) {
            $columns[] = $field->getColumn();
        }
        foreach ($map->getEmbeddables() as $embeddable) {
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $columns[] = $prefix . $field->getColumn();
            }
        }
        return $columns;
    }

    /**
     * @return string[]
     */
    private function resultMapIdColumns(ResultMapIr $map): array
    {
        $columns = [];
        foreach ($map->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                $columns[] = $field->getColumn();
            }
        }
        return $columns;
    }

    /**
     * @return string[]
     */
    private function resultMapIdProperties(ResultMapIr $map): array
    {
        $props = [];
        foreach ($map->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                $props[] = $field->getProperty();
            }
        }
        return $props;
    }

    private function assertValidClassPrefix(string $value): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value)) {
            throw new MapperParseException("Invalid mapper name/classPrefix: {$value}");
        }
    }

    private function isBuiltinType(string $type): bool
    {
        return in_array($type, [
            'int',
            'float',
            'string',
            'bool',
            'array',
            'iterable',
            'mixed',
            'void',
            'object',
            'callable',
            'null',
        ], true);
    }

    private function isAllowedScalarParamType(array $typeInfo): bool
    {
        $type = $typeInfo['type'];
        $builtin = $typeInfo['builtin'];

        if ($type === null) {
            return true;
        }
        if (!$builtin) {
            return false;
        }
        return in_array($type, ['int', 'float', 'string', 'bool', 'null'], true);
    }

    private function isAllowedForeachCollectionType(array $typeInfo): bool
    {
        $type = $typeInfo['type'];
        $builtin = $typeInfo['builtin'];

        if ($type === null) {
            return true;
        }
        if (!$builtin) {
            return false;
        }
        return in_array($type, ['array', 'iterable'], true);
    }

    /**
     * @param array<string, array{type:?string, allowsNull:bool, builtin:bool}> $paramTypes
     * @return string[]
     */
    private function collectObjectParamNames(array $paramTypes): array
    {
        $names = [];
        foreach ($paramTypes as $name => $info) {
            if ($this->isObjectParamType($info)) {
                $names[] = $name;
            }
        }
        return $names;
    }

    private function isObjectParamType(array $typeInfo): bool
    {
        $type = $typeInfo['type'];
        if ($type === null) {
            return false;
        }
        if (!$typeInfo['builtin']) {
            return true;
        }
        return $type === 'object';
    }

    private function isObjectOrArrayParamType(array $typeInfo): bool
    {
        if ($this->isObjectParamType($typeInfo)) {
            return true;
        }
        if (!$typeInfo['builtin']) {
            return false;
        }
        return in_array($typeInfo['type'], ['array', 'iterable'], true);
    }

    private function isPolicyScopeProviderType(array $typeInfo): bool
    {
        $type = $typeInfo['type'] ?? null;
        if ($type === null || ($typeInfo['builtin'] ?? false)) {
            return false;
        }
        $normalized = ltrim($type, '\\');
        if ($normalized === 'Archetype\\Policy\\PolicyScopeProvider') {
            return true;
        }
        if (!class_exists($normalized) && !interface_exists($normalized)) {
            return false;
        }
        return is_subclass_of($normalized, 'Archetype\\Policy\\PolicyScopeProvider');
    }

    /**
     * @return array{0:string,1:?string}
     */
    private function splitPropertyPath(string $raw, string $context): array
    {
        $raw = trim($raw);
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MapperParseException("Property path is too deep for {$context}: {$raw}");
        }
        foreach ($parts as $part) {
            if ($part === '' || !$this->isValidIdentifier($part)) {
                throw new MapperParseException("Invalid {$context} parameter '{$raw}'");
            }
        }
        return [$parts[0], $parts[1] ?? null];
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

    private function assertReadAccess(string $access, string $context): void
    {
        $allowed = ['reflection', 'getter', 'mixed'];
        if (!in_array($access, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} readAccess '{$access}'");
        }
    }

    private function assertWriteAccess(string $access, string $context): void
    {
        $allowed = ['reflection', 'setter', 'mixed'];
        if (!in_array($access, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} writeAccess '{$access}'");
        }
    }

    private function assertAssignAccess(string $access, string $context): void
    {
        $allowed = ['reflection', 'setter'];
        if (!in_array($access, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} assign '{$access}'");
        }
    }

    private function assertConstructorMode(string $mode, string $context): void
    {
        $allowed = ['auto', 'explicit', 'none'];
        if (!in_array($mode, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} constructor '{$mode}'");
        }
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

    private function assertTextSubstitution(string $mode, string $context): void
    {
        $allowed = ['raw', 'identifier', 'none'];
        if (!in_array($mode, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} textSubstitution '{$mode}'");
        }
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

    private function isSupportedResultMapCast(string $cast): bool
    {
        return $this->isSupportedCast($cast);
    }

    private function isValidClassName(string $class): bool
    {
        $class = ltrim($class, '\\');
        $parts = explode('\\', $class);
        foreach ($parts as $part) {
            if ($part === '' || !$this->isValidIdentifier($part)) {
                return false;
            }
        }
        return true;
    }

    private function normalizeNamespace(string $value): string
    {
        $namespace = trim($value);
        $namespace = trim($namespace, '\\');
        if ($namespace === '' || !$this->isValidClassName($namespace)) {
            throw new MapperParseException("Invalid namespace '{$value}' in mapper");
        }
        return $namespace;
    }

    private function assertValidPhpClassName(string $value, string $context, string $name = 'type'): void
    {
        if (!$this->isValidClassName($value)) {
            throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
        }
        $normalized = ltrim($value, '\\');
        $parts = explode('\\', $normalized);
        $short = end($parts) ?: '';
        if ($short === '' || $this->isReservedPhpIdentifier($short)) {
            throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
        }
    }

    private function isReservedPhpIdentifier(string $identifier): bool
    {
        $lower = strtolower($identifier);

        // Reserved in class/interface/enum names.
        if ($this->isBuiltinType($lower)) {
            return true;
        }
        if (in_array($lower, ['self', 'parent', 'static', 'true', 'false', 'never'], true)) {
            return true;
        }

        // Other reserved keywords that tokenize as non-T_STRING (e.g. class, trait, match, readonly, etc).
        $tokens = token_get_all('<?php ' . $identifier . ';');
        foreach ($tokens as $idx => $token) {
            if ($idx === 0) {
                continue; // open tag
            }
            if (is_array($token) && $token[0] === T_WHITESPACE) {
                continue;
            }
            return !is_array($token) || $token[0] !== T_STRING;
        }

        return false;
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

    private function isSupportedWriteMode(string $mode): bool
    {
        return in_array($mode, [
            WriteFieldIr::WRITE_INSERT,
            WriteFieldIr::WRITE_UPDATE,
            WriteFieldIr::WRITE_BOTH,
            WriteFieldIr::WRITE_NEVER,
        ], true);
    }

    /**
     * @param array<string, array{type:?string, allowsNull:bool, builtin:bool}> $paramTypes
     * @param string[] $placeholderParams
     * @return array{0:string,1:string}
     */
    private function resolveKeyPropertyTarget(
        string $raw,
        array $paramTypes,
        array $placeholderParams
    ): array {
        $raw = trim($raw);
        if ($raw === '') {
            throw new MapperParseException('selectKey keyProperty is empty');
        }

        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MapperParseException("Unsupported keyProperty path: {$raw}");
        }

        if (count($parts) === 2) {
            [$paramName, $property] = $parts;
            if (!$this->isValidIdentifier($paramName) || !$this->isValidIdentifier($property)) {
                throw new MapperParseException("Invalid keyProperty: {$raw}");
            }
        } else {
            $paramName = null;
            $property = $parts[0];
            if (!$this->isValidIdentifier($property)) {
                throw new MapperParseException("Invalid keyProperty: {$raw}");
            }
        }

        if ($paramName === null) {
            $objectParams = [];
            foreach ($paramTypes as $name => $info) {
                if ($this->isObjectParamType($info)) {
                    $objectParams[] = $name;
                }
            }
            if (count($objectParams) === 1) {
                $paramName = $objectParams[0];
            } elseif ($objectParams === []) {
                throw new MapperParseException("keyProperty '{$raw}' requires an object parameter");
            } else {
                throw new MapperParseException("Ambiguous keyProperty '{$raw}'; use param.property");
            }
        }

        $typeInfo = $paramTypes[$paramName] ?? null;
        if ($typeInfo === null || !$this->isObjectParamType($typeInfo)) {
            throw new MapperParseException("keyProperty '{$raw}' must reference an object parameter");
        }

        if (in_array($paramName, $placeholderParams, true)) {
            throw new MapperParseException(
                "Object parameter '{$paramName}' cannot be used in SQL placeholders"
            );
        }

        return [$paramName, $property];
    }

    private function isValidIdentifier(string $value): bool
    {
        return (bool)preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value);
    }

    private function assertPolicyColumn(string $column, string $context, string $name = 'softDeleteColumn'): void
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(?:\\.[a-zA-Z_][a-zA-Z0-9_]*)?$/', $column) !== 1) {
            throw new MapperParseException("Invalid {$name} '{$column}' in {$context}");
        }
    }

    private function assertSqlIdentifier(string $value, string $context, string $name = 'column'): void
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
        }

        // SQL fragments in these "safe overlays" must be identifiers (or safe identifier expressions),
        // not arbitrary SQL. Validate with the same allowlist as textSubstitution=identifier.
        try {
            \Archetype\Codegen\Runtime\SqlHelper::identifier($trimmed);
        } catch (\RuntimeException $e) {
            throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
        }

        // Disallow lists / aliasing / ordering: this is a single column/expression slot.
        $len = strlen($trimmed);
        $depth = 0;
        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];
            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                $depth--;
                if ($depth < 0) {
                    throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
                }
                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            if ($ch === ',') {
                throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
            }
            if (ctype_space($ch)) {
                $j = $i;
                while ($j < $len && ctype_space($trimmed[$j])) {
                    $j++;
                }
                // Only allow whitespace between function name and '(' (SqlHelper grammar allows this).
                if ($j < $len && $trimmed[$j] === '(') {
                    $i = $j - 1;
                    continue;
                }
                throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
            }
        }

        if ($depth !== 0) {
            throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
        }
    }

    private function assertSqlIdentifierOrStar(string $value, string $context, string $name = 'column'): void
    {
        if (trim($value) === '*') {
            return;
        }
        $this->assertSqlIdentifier($value, $context, $name);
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

    private function assertGlobalFilterClause(string $clause, string $context): void
    {
        $trimmed = trim($clause);
        if ($trimmed === '') {
            throw new MapperParseException("globalFilter must not be empty in {$context}");
        }
        if (str_contains($trimmed, ';')) {
            throw new MapperParseException("globalFilter must not contain ';' in {$context}");
        }
        if (str_contains($trimmed, '${')) {
            throw new MapperParseException('globalFilter does not support text substitution ${...} in ' . $context);
        }
        if (preg_match('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\\b/', $trimmed) === 1) {
            throw new MapperParseException(
                "globalFilter uses ':param' placeholder in {$context}; use '#{param}' so bindings are generated"
            );
        }
    }

    /**
     * @return array{0:string,1:string[]}
     */
    private function normalizeGlobalFilterClause(string $clause, string $context): array
    {
        $this->assertGlobalFilterClause($clause, $context);
        $params = $this->extractParams($clause);
        $sql = $this->convertSqlPlaceholders($clause);
        $sql = $this->normalizeSqlWhitespace($sql);
        return [$sql, array_values(array_unique($params))];
    }

    private function assertNoTopLevelSetOperatorWithAppendedWherePolicies(
        string $sql,
        string $statementId,
        bool $hasTenantScope,
        bool $hasSoftDelete,
        bool $hasPolicyScope,
        bool $hasGlobalFilter
    ): void {
        if (!$hasTenantScope && !$hasSoftDelete && !$hasPolicyScope && !$hasGlobalFilter) {
            return;
        }
        if (!\Archetype\Codegen\Runtime\SqlHelper::hasTopLevelSetOperator($sql)) {
            return;
        }

        $features = [];
        if ($hasTenantScope) {
            $features[] = 'tenantScope';
        }
        if ($hasSoftDelete) {
            $features[] = 'softDelete';
        }
        if ($hasPolicyScope) {
            $features[] = 'policyScopeParam';
        }
        if ($hasGlobalFilter) {
            $features[] = 'globalFilter';
        }

        throw new MapperParseException(
            'Top-level UNION/INTERSECT/EXCEPT is not supported with '
            . implode(', ', $features)
            . " in <select id=\"{$statementId}\">; apply filters in each branch"
        );
    }

    private function assertReturningValue(string $value): void
    {
        if ($value === '*') {
            return;
        }
        $parts = explode('.', $value);
        foreach ($parts as $part) {
            if ($part === '' || !$this->isValidIdentifier($part)) {
                throw new MapperParseException("Invalid returning value: {$value}");
            }
        }
    }

    private function assertSelectResultType(string $type): void
    {
        if (!in_array($type, ['int', 'float', 'string', 'bool', 'array'], true)) {
            throw new MapperParseException("Unsupported select resultType: {$type}");
        }
    }

    /**
     * @param string[] $extra
     * @param array<string, array{type:?string, allowsNull:bool, builtin:bool}> $paramTypes
     * @return string[]
     */
    private function filterUnusedObjectParams(array $extra, array $paramTypes): array
    {
        $remaining = [];
        foreach ($extra as $name) {
            $info = $paramTypes[$name] ?? null;
            if ($info === null) {
                $remaining[] = $name;
                continue;
            }
            if ($this->isObjectParamType($info)) {
                continue;
            }
            $remaining[] = $name;
        }
        return $remaining;
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }

    private function rootParamName(string $name): string
    {
        $pos = strpos($name, '.');
        if ($pos === false) {
            return $name;
        }
        return substr($name, 0, $pos);
    }

    private function normalizeSqlWhitespace(string $sql): string
    {
        return self::normalizeSqlWhitespaceStatic($sql);
    }

    public static function normalizeSqlWhitespaceStatic(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $lastWasSpace = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inSingle) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $out .= "'";
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }

            if ($inDouble) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $out .= '"';
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }

            if ($inBacktick) {
                $out .= $ch;
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $out .= '`';
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }

            if (ctype_space($ch)) {
                if (!$lastWasSpace) {
                    $out .= ' ';
                    $lastWasSpace = true;
                }
                continue;
            }

            $out .= $ch;
            $lastWasSpace = false;
        }

        return trim($out);
    }

    /**
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>
     */
    public function buildSqlNodesFromString(string $sql): array
    {
        $xml = '<root>' . $sql . '</root>';
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml);
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new MapperParseException('Failed to parse SQL with dynamic tags');
        }
        /** @var \DOMElement $root */
        $root = $doc->documentElement;
        $hasDynamic = false;
        return $this->buildSqlNodes($root, [], [], true, $hasDynamic);
    }

    /**
     * @param string[] $conflictColumns
     * @param string[] $updateColumns
     */
    private function appendUpsertClause(
        string $sql,
        string $dialect,
        array $conflictColumns,
        array $updateColumns
    ): string {
        $trimmed = rtrim($sql);
        $hasSemicolon = false;
        if ($trimmed !== '' && str_ends_with($trimmed, ';')) {
            $hasSemicolon = true;
            $trimmed = rtrim(substr($trimmed, 0, -1));
        }

        $conflictList = implode(', ', $conflictColumns);
        if ($dialect === 'pg') {
            if ($updateColumns === []) {
                $clause = " ON CONFLICT ({$conflictList}) DO NOTHING";
            } else {
                $assignments = [];
                foreach ($updateColumns as $column) {
                    $assignments[] = $column . ' = EXCLUDED.' . $column;
                }
                $clause = " ON CONFLICT ({$conflictList}) DO UPDATE SET " . implode(', ', $assignments);
            }
            return $trimmed . $clause . ($hasSemicolon ? ';' : '');
        }

        if ($updateColumns === []) {
            $column = $conflictColumns[0];
            $clause = ' ON DUPLICATE KEY UPDATE ' . $column . ' = ' . $column;
        } else {
            $assignments = [];
            foreach ($updateColumns as $column) {
                $assignments[] = $column . ' = VALUES(' . $column . ')';
            }
            $clause = ' ON DUPLICATE KEY UPDATE ' . implode(', ', $assignments);
        }
        return $trimmed . $clause . ($hasSemicolon ? ';' : '');
    }

    private function collectSqlFragments(DOMElement $root): void
    {
        foreach ($root->childNodes as $node) {
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $node */
            if ($node->nodeName !== 'sql') {
                continue;
            }
            $this->assertAllowedAttributes($node, ['id']);
            $id = $this->requireAttribute($node, 'id');
            if (isset($this->sqlFragments[$id])) {
                throw new MapperParseException("Duplicate <sql> id: {$id}");
            }
            $this->sqlFragments[$id] = $node;
        }
    }

    private function renderSqlNode(DOMElement $node, array $stack, array $ignoreTags): string
    {
        $parts = [];
        foreach ($node->childNodes as $child) {
            $type = $child->nodeType;
            if ($type === XML_ELEMENT_NODE) {
                /** @var DOMElement $child */
                if (in_array($child->nodeName, $ignoreTags, true)) {
                    continue;
                }
                if ($child->nodeName === 'include') {
                    $parts[] = $this->renderInclude($child, $stack);
                    continue;
                }
                throw new MapperParseException("Nested tag is not allowed inside <{$node->nodeName}>");
            }
            if ($type === XML_TEXT_NODE || $type === XML_CDATA_SECTION_NODE) {
                $parts[] = $child->nodeValue ?? '';
            }
        }
        return implode('', $parts);
    }

    /**
     * @param string[] $ignoreTags
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>
     */
    private function buildSqlNodes(DOMElement $node, array $stack, array $ignoreTags, bool $allowDynamic, bool &$hasDynamic): array
    {
        $nodes = [];
        foreach ($node->childNodes as $child) {
            $type = $child->nodeType;
            if ($type === XML_ELEMENT_NODE) {
                /** @var DOMElement $child */
                if (in_array($child->nodeName, $ignoreTags, true)) {
                    continue;
                }
                if ($child->nodeName === 'include') {
                    $nodes = array_merge($nodes, $this->buildIncludeNodes($child, $stack, $allowDynamic, $hasDynamic));
                    continue;
                }
                if ($allowDynamic) {
                    if ($child->nodeName === 'if') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseIfNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'choose') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseChooseNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'where') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseWhereNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'set') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseSetNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'trim') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseTrimNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'foreach') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseForeachNode($child, $stack, $allowDynamic, $hasDynamic);
                        continue;
                    }
                    if ($child->nodeName === 'bind') {
                        $hasDynamic = true;
                        $nodes[] = $this->parseBindNode($child);
                        continue;
                    }
                }
                throw new MapperParseException("Nested tag is not allowed inside <{$node->nodeName}>");
            }
            if ($type === XML_TEXT_NODE || $type === XML_CDATA_SECTION_NODE) {
                $text = $child->nodeValue ?? '';
                if ($text === '') {
                    continue;
                }
                $nodes[] = $this->makeTextNode($text);
            }
        }
        return $nodes;
    }

    /**
     * @return array<\Archetype\Codegen\Ir\Sql\SqlNode>
     */
    private function buildIncludeNodes(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): array
    {
        $this->assertAllowedAttributes($node, ['refid']);
        $refid = $this->requireAttribute($node, 'refid');

        if (!isset($this->sqlFragments[$refid])) {
            throw new MapperParseException("Unknown <sql> fragment id: {$refid}");
        }

        if (in_array($refid, $stack, true)) {
            $path = implode(' -> ', [...$stack, $refid]);
            throw new MapperParseException("Circular <include> reference: {$path}");
        }

        return $this->buildSqlNodes($this->sqlFragments[$refid], [...$stack, $refid], [], $allowDynamic, $hasDynamic);
    }

    private function parseIfNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlIfNode
    {
        $this->assertAllowedAttributes($node, ['test']);
        $test = $this->requireAttribute($node, 'test');
        $expr = $this->parseTestExpr($test);
        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlIfNode($expr, $children);
    }

    private function parseChooseNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlChooseNode
    {
        $this->assertAllowedAttributes($node, []);
        $whens = [];
        $otherwise = null;

        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            if ($child->nodeName === 'when') {
                $this->assertAllowedAttributes($child, ['test']);
                $test = $this->requireAttribute($child, 'test');
                $expr = $this->parseTestExpr($test);
                $children = $this->buildSqlNodes($child, $stack, [], $allowDynamic, $hasDynamic);
                $whens[] = new SqlWhenNode($expr, $children);
                continue;
            }
            if ($child->nodeName === 'otherwise') {
                if ($otherwise !== null) {
                    throw new MapperParseException('Only one <otherwise> is allowed in <choose>');
                }
                $this->assertAllowedAttributes($child, []);
                $otherwise = $this->buildSqlNodes($child, $stack, [], $allowDynamic, $hasDynamic);
                continue;
            }
            throw new MapperParseException("Unsupported tag in <choose>: <{$child->nodeName}>");
        }

        if ($whens === []) {
            throw new MapperParseException('<choose> requires at least one <when>');
        }

        return new SqlChooseNode($whens, $otherwise);
    }

    private function parseWhereNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlWhereNode
    {
        $this->assertAllowedAttributes($node, []);
        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlWhereNode($children);
    }

    private function parseSetNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlSetNode
    {
        $this->assertAllowedAttributes($node, []);
        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlSetNode($children);
    }

    private function parseTrimNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlTrimNode
    {
        $this->assertAllowedAttributes($node, ['prefix', 'suffix', 'prefixOverrides', 'suffixOverrides']);
        $prefix = $this->readOptionalAttribute($node, 'prefix');
        $suffix = $this->readOptionalAttribute($node, 'suffix');
        $prefixOverrides = $this->parseOverrideList($node->getAttribute('prefixOverrides'));
        $suffixOverrides = $this->parseOverrideList($node->getAttribute('suffixOverrides'));
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($prefix, '<trim>', 'prefix');
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($suffix, '<trim>', 'suffix');
        foreach ($prefixOverrides as $token) {
            $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($token, '<trim>', 'prefixOverrides');
        }
        foreach ($suffixOverrides as $token) {
            $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($token, '<trim>', 'suffixOverrides');
        }
        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlTrimNode($children, $prefix, $suffix, $prefixOverrides, $suffixOverrides);
    }

    private function parseForeachNode(DOMElement $node, array $stack, bool $allowDynamic, bool &$hasDynamic): SqlForeachNode
    {
        $this->assertAllowedAttributes($node, [
            'collection',
            'item',
            'index',
            'key',
            'value',
            'open',
            'close',
            'separator',
            'empty',
        ]);
        $collection = $this->requireAttribute($node, 'collection');
        if (!$this->isValidIdentifier($collection)) {
            throw new MapperParseException("Invalid foreach collection: {$collection}");
        }

        $index = $this->readOptionalAttribute($node, 'index');
        $key = $this->readOptionalAttribute($node, 'key');
        if ($index !== null && $key !== null) {
            throw new MapperParseException('foreach attributes index and key cannot be used together');
        }
        $index = $key ?? $index;
        if ($index !== null && !$this->isValidIdentifier($index)) {
            throw new MapperParseException("Invalid foreach index name: {$index}");
        }

        $item = $this->readOptionalAttribute($node, 'item');
        $value = $this->readOptionalAttribute($node, 'value');
        if ($item !== null && $value !== null) {
            throw new MapperParseException('foreach attributes item and value cannot be used together');
        }
        $item = $value ?? $item ?? 'item';
        if ($item === '' || !$this->isValidIdentifier($item)) {
            throw new MapperParseException("Invalid foreach item name: {$item}");
        }

        $open = $this->readOptionalAttribute($node, 'open');
        $close = $this->readOptionalAttribute($node, 'close');
        $separator = null;
        if ($node->hasAttribute('separator')) {
            $rawSeparator = $node->getAttribute('separator');
            $separator = $rawSeparator !== '' ? $rawSeparator : null;
        }
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($open, '<foreach>', 'open');
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($close, '<foreach>', 'close');
        $this->assertNoPlaceholderSyntaxInStaticSqlAttribute($separator, '<foreach>', 'separator');
        $empty = $this->readOptionalAttribute($node, 'empty');
        $emptyMode = 'skip';
        $emptySql = null;
        if ($empty !== null) {
            $lower = strtolower($empty);
            if (in_array($lower, ['skip', 'error', 'null'], true)) {
                $emptyMode = $lower;
            } else {
                $emptyMode = 'sql';
                $emptySql = $this->makeTextNode($empty);
                if ($this->isForeachEmptyBindOnly() && $emptySql->getTextParams() !== []) {
                    throw new MapperParseException(
                        "Placeholder '\${...}' is not allowed in <foreach empty=\"...\"> when ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=1; use '#{...}'"
                    );
                }
            }
        }

        $children = $this->buildSqlNodes($node, $stack, [], $allowDynamic, $hasDynamic);
        return new SqlForeachNode($collection, $item, $index, $open, $close, $separator, $emptyMode, $emptySql, $children);
    }

    private function parseBindNode(DOMElement $node): SqlBindNode
    {
        $this->assertAllowedAttributes($node, ['name', 'value']);
        $name = $this->requireAttribute($node, 'name');
        if (!$this->isValidIdentifier($name)) {
            throw new MapperParseException("Invalid bind name: {$name}");
        }
        $value = $this->requireAttribute($node, 'value');
        $parser = new BindExpressionParser();
        $expr = $parser->parse($value);

        return new SqlBindNode($name, $expr);
    }

    private function parseTestExpr(string $test): SqlTestExpr
    {
        $parser = new TestExpressionParser();
        return $parser->parse($test);
    }

    private function readOptionalAttribute(DOMElement $node, string $name): ?string
    {
        $value = $node->getAttribute($name);
        if ($value === '') {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private function readOptionalBoolAttribute(DOMElement $node, string $name): ?bool
    {
        if (!$node->hasAttribute($name)) {
            return null;
        }
        $raw = $this->readOptionalNonEmptyAttribute($node, $name);
        if ($raw === null) {
            return null;
        }
        $value = strtolower($raw);
        if ($value === 'true' || $value === '1') {
            return true;
        }
        if ($value === 'false' || $value === '0') {
            return false;
        }
        throw new MapperParseException("Invalid boolean value for attribute '{$name}' in <{$node->nodeName}>");
    }

    /**
     * @return string[]
     */
    private function parseOverrideList(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $parts = array_map('trim', explode('|', $raw));
        $parts = array_filter($parts, static fn(string $part): bool => $part !== '');
        return array_values($parts);
    }

    private function assertNoPlaceholderSyntaxInStaticSqlAttribute(
        ?string $value,
        string $nodeContext,
        string $attribute
    ): void {
        if ($value === null || $value === '') {
            return;
        }
        if (str_contains($value, '#{') || str_contains($value, '${')) {
            throw new MapperParseException(
                "Placeholder syntax is not supported in {$nodeContext} attribute '{$attribute}'; use literal SQL token"
            );
        }
    }

    private function isForeachEmptyBindOnly(): bool
    {
        $raw = getenv('ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY');
        if ($raw === false) {
            return false;
        }

        $value = strtolower(trim($raw));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    private function makeTextNode(string $text): SqlTextNode
    {
        $params = $this->extractParams($text);
        $textParams = $this->extractTextParams($text);
        $sql = $this->convertSqlPlaceholders($text);
        return new SqlTextNode($sql, $params, $textParams);
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @return array{0:string[],1:string[],2:string[],3:string[],4:string[],5:string[]}
     */
    public function collectSqlNodeParams(array $nodes): array
    {
        $params = [];
        $textParams = [];
        $tests = [];
        $collections = [];
        $bindNames = [];
        $bindParams = [];
        $this->collectSqlNodeParamsRecursive(
            $nodes,
            $params,
            $textParams,
            $tests,
            $collections,
            $bindNames,
            $bindParams,
            []
        );
        $params = array_values(array_unique($params));
        $textParams = array_values(array_unique($textParams));
        $tests = array_values(array_unique($tests));
        $collections = array_values(array_unique($collections));
        $bindNames = array_values(array_unique($bindNames));
        $bindParams = array_values(array_unique($bindParams));
        if ($bindNames !== []) {
            $params = array_values(array_diff($params, $bindNames));
            $bindParams = array_values(array_diff($bindParams, $bindNames));
            $textParams = array_values(array_diff($textParams, $bindNames));
        }
        return [$params, $textParams, $tests, $collections, $bindNames, $bindParams];
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     * @param string[] $params
     * @param string[] $textParams
     * @param string[] $tests
     * @param string[] $collections
     * @param string[] $bindNames
     * @param string[] $bindParams
     * @param array<string,string> $locals
     */
    private function collectSqlNodeParamsRecursive(
        array $nodes,
        array &$params,
        array &$textParams,
        array &$tests,
        array &$collections,
        array &$bindNames,
        array &$bindParams,
        array $locals
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                foreach ($node->getParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    $params[] = $param;
                }
                foreach ($node->getTextParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    $textParams[] = $param;
                }
                continue;
            }
            if ($node instanceof SqlBindNode) {
                $bindNames[] = $node->getName();
                foreach ($node->getExpr()->getParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    $bindParams[] = $param;
                }
                continue;
            }
            if ($node instanceof SqlIfNode) {
                foreach ($node->getTest()->getParams() as $param) {
                    if ($this->isLocalParam($param, $locals)) {
                        continue;
                    }
                    $tests[] = $param;
                }
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                continue;
            }
            if ($node instanceof SqlChooseNode) {
                foreach ($node->getWhens() as $when) {
                    foreach ($when->getTest()->getParams() as $param) {
                        if ($this->isLocalParam($param, $locals)) {
                            continue;
                        }
                        $tests[] = $param;
                    }
                    $this->collectSqlNodeParamsRecursive($when->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                }
                $otherwise = $node->getOtherwise();
                if ($otherwise !== null) {
                    $this->collectSqlNodeParamsRecursive($otherwise, $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                }
                continue;
            }
            if ($node instanceof SqlWhereNode) {
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                continue;
            }
            if ($node instanceof SqlSetNode) {
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                continue;
            }
            if ($node instanceof SqlTrimNode) {
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $locals);
                continue;
            }
            if ($node instanceof SqlForeachNode) {
                $collections[] = $node->getCollection();
                $emptySql = $node->getEmptySql();
                if ($emptySql !== null) {
                    foreach ($emptySql->getParams() as $param) {
                        if ($this->isLocalParam($param, $locals)) {
                            continue;
                        }
                        $params[] = $param;
                    }
                    foreach ($emptySql->getTextParams() as $param) {
                        if ($this->isLocalParam($param, $locals)) {
                            continue;
                        }
                        $textParams[] = $param;
                    }
                }
                $nextLocals = $locals;
                $nextLocals[$node->getItem()] = 'item';
                if ($node->getIndex() !== null) {
                    $nextLocals[$node->getIndex()] = 'index';
                }
                $this->collectSqlNodeParamsRecursive($node->getChildren(), $params, $textParams, $tests, $collections, $bindNames, $bindParams, $nextLocals);
                continue;
            }
        }
    }

    /**
     * @param array<string,string> $locals
     */
    private function isLocalParam(string $param, array $locals): bool
    {
        if (isset($locals[$param])) {
            return true;
        }
        $dotPos = strpos($param, '.');
        if ($dotPos === false) {
            return false;
        }
        $root = substr($param, 0, $dotPos);
        $kind = $locals[$root] ?? null;
        if ($kind === null) {
            return false;
        }
        if ($kind !== 'item') {
            throw new MapperParseException("Property paths are only allowed for foreach item: {$param}");
        }
        return true;
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     */
    private function concatSqlNodes(array $nodes): string
    {
        $parts = [];
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $parts[] = $node->getSql();
            }
        }
        return implode('', $parts);
    }

    /**
     * @param array<\Archetype\Codegen\Ir\Sql\SqlNode> $nodes
     */
    private function tryRenderStaticSql(array $nodes): ?string
    {
        $parts = [];
        foreach ($nodes as $node) {
            if ($node instanceof SqlTextNode) {
                $parts[] = $node->getSql();
                continue;
            }
            if ($node instanceof SqlWhereNode) {
                $inner = $this->tryRenderStaticSql($node->getChildren());
                if ($inner === null) {
                    return null;
                }
                $parts[] = \Archetype\Codegen\Runtime\SqlHelper::applyWhere($inner);
                continue;
            }
            if ($node instanceof SqlSetNode) {
                $inner = $this->tryRenderStaticSql($node->getChildren());
                if ($inner === null) {
                    return null;
                }
                $parts[] = \Archetype\Codegen\Runtime\SqlHelper::applySet($inner);
                continue;
            }
            if ($node instanceof SqlTrimNode) {
                $inner = $this->tryRenderStaticSql($node->getChildren());
                if ($inner === null) {
                    return null;
                }
                $parts[] = \Archetype\Codegen\Runtime\SqlHelper::applyTrim(
                    $inner,
                    $node->getPrefix(),
                    $node->getSuffix(),
                    $node->getPrefixOverrides(),
                    $node->getSuffixOverrides()
                );
                continue;
            }
            return null;
        }
        return $this->normalizeSqlWhitespace(implode('', $parts));
    }

    private function renderInclude(DOMElement $node, array $stack): string
    {
        $this->assertAllowedAttributes($node, ['refid']);
        $refid = $this->requireAttribute($node, 'refid');

        if (!isset($this->sqlFragments[$refid])) {
            throw new MapperParseException("Unknown <sql> fragment id: {$refid}");
        }

        if (in_array($refid, $stack, true)) {
            $path = implode(' -> ', [...$stack, $refid]);
            throw new MapperParseException("Circular <include> reference: {$path}");
        }

        if (isset($this->sqlFragmentCache[$refid])) {
            return $this->sqlFragmentCache[$refid];
        }

        $sql = $this->renderSqlNode($this->sqlFragments[$refid], [...$stack, $refid], []);
        $this->sqlFragmentCache[$refid] = $sql;

        return $sql;
    }

    private function parseSelectKey(DOMElement $node, ?string $textSubstitution): SelectKeyIr
    {
        $this->assertAllowedAttributes($node, ['order', 'resultType', 'keyProperty', 'keyFromParam']);
        $order = strtoupper($node->getAttribute('order') ?: SelectKeyIr::ORDER_AFTER);
        if ($order !== SelectKeyIr::ORDER_AFTER) {
            throw new MapperParseException("Unsupported selectKey order: {$order}");
        }

        $resultType = $node->getAttribute('resultType') ?: null;
        if ($resultType !== null) {
            $resultType = trim($resultType);
            if ($resultType === '') {
                $resultType = null;
            }
        }
        if ($resultType !== null && !in_array($resultType, ['int', 'string'], true)) {
            throw new MapperParseException("Unsupported selectKey resultType: {$resultType}");
        }

        $keyProperty = $node->getAttribute('keyProperty') ?: null;
        if ($keyProperty !== null) {
            $keyProperty = trim($keyProperty);
            if ($keyProperty === '') {
                $keyProperty = null;
            }
        }

        $keyFromParam = $node->getAttribute('keyFromParam') ?: null;
        if ($keyFromParam !== null) {
            $keyFromParam = trim($keyFromParam);
            if ($keyFromParam === '') {
                $keyFromParam = null;
            }
        }

        $sql = $this->extractSqlText($node);
        if ($keyFromParam !== null) {
            if ($sql !== '') {
                throw new MapperParseException('selectKey with keyFromParam must be empty');
            }
            return new SelectKeyIr('', $order, $resultType, [], [], $keyProperty, null, $keyFromParam);
        }

        if ($sql === '') {
            throw new MapperParseException('Empty SQL in <selectKey>');
        }

        $params = $this->extractParams($sql);
        $textParams = $this->extractTextParams($sql);
        if ($textParams !== [] && ($textSubstitution === null || $textSubstitution === 'none')) {
            throw new MapperParseException('Text substitution ${...} is not allowed');
        }
        $sql = $this->convertSqlPlaceholders($sql);

        return new SelectKeyIr($sql, $order, $resultType, $params, $textParams, $keyProperty);
    }
}
