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
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Runtime\SqlHelper;
use DOMDocument;
use DOMElement;

final class MapperXmlParser
{
    use MapperParserHelpers;

    private const int DEFAULT_MAX_MAPPER_XML_BYTES = 10485760; // 10 MiB

    /** @var array<string, DOMElement> */
    private array $sqlFragments = [];
    private ?string $fetchProfile = null;
    private ?ResultMapParser $resultMapParser = null;
    private ?\Archetype\Schema\Ir\MapperSchemaIr $lastSchemaIr = null;
    private ?SqlNodeBuilder $sqlNodeBuilder = null;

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
        // Whitespace-only nodes can separate SQL fragments, including inside a literal.
        // Defense-in-depth: keep entity loading/substitution disabled even if defaults change.
        $doc->resolveExternals = false;
        $doc->substituteEntities = false;
        $doc->validateOnParse = false;

        $prevUseErrors = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xml, LIBXML_NOCDATA | LIBXML_NONET);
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
        $this->resultMapParser = null;
        $this->sqlNodeBuilder = null;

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
            $globalFilter = $this->parseGlobalFilterClause($globalFilter, 'mapper');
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

        if ($interfaceFromXml !== null && (!$interfaceOverride || $interfaceFqcn === null)) {
            if ($interfaceFqcn !== null && $interfaceFqcn !== $interfaceFromXml) {
                trigger_error(
                    'Interface mismatch: XML attribute and parser argument differ; using XML value',
                    E_USER_WARNING
                );
            }
            $interfaceFqcn = $interfaceFromXml;
        }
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
        $this->collectSqlFragments($root);
        $lookups = [];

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
                $this->getResultMapParser()->parseResultMap($node, $mapper);
                continue;
            }
            if ($tag === 'embeddableMap') {
                $this->getResultMapParser()->parseEmbeddableMap($node, $mapper);
                continue;
            }
            if ($tag === 'propertyMap') {
                $this->getResultMapParser()->parsePropertyMap($node, $mapper);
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
                $statement = $this->parseStatement($node, $mapper);
                if ($node->hasAttribute('lookup')) {
                    $lookups[] = [$statement, $this->requireAttribute($node, 'lookup')];
                }
                continue;
            }
            throw new MapperParseException("Unsupported tag: <{$tag}>");
        }

        (new MapperValidator())->validate($mapper, $interfaceFqcn, $lookups);

        $this->lastSchemaIr = $this->resultMapParser !== null
            ? $this->resultMapParser->getCollectedSchema()
            : new \Archetype\Schema\Ir\MapperSchemaIr();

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

    public function getLastSchemaIr(): \Archetype\Schema\Ir\MapperSchemaIr
    {
        return $this->lastSchemaIr ?? new \Archetype\Schema\Ir\MapperSchemaIr();
    }

    private function getResultMapParser(): ResultMapParser
    {
        return $this->resultMapParser ??= new ResultMapParser($this->fetchProfile);
    }

    private function getSqlNodeBuilder(): SqlNodeBuilder
    {
        return $this->sqlNodeBuilder ??= new SqlNodeBuilder($this->sqlFragments);
    }

    private function queryClassId(DOMElement $node): string
    {
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id) || $this->isReservedPhpIdentifier($id)) {
            throw new MapperParseException("Invalid {$node->nodeName} id: {$id}");
        }
        return $id;
    }

    private function parseCriteria(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'resultMap']);
        $id = $this->queryClassId($node);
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
        $id = $this->queryClassId($node);
        $resultMapId = $this->readOptionalNonEmptyAttribute($node, 'resultMap');

        $fields = $aggregates = [];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = $child->nodeName;
            if (!in_array($tag, ['field', 'count', 'sum', 'min', 'max', 'avg'], true)) {
                throw new MapperParseException("Unsupported tag in projection: <{$tag}>");
            }
            $this->assertAllowedAttributes($child, ['name', 'column']);
            $kind = $tag === 'field' ? 'field' : 'aggregate';
            $name = $this->requireAttribute($child, 'name');
            if (!$this->isValidIdentifier($name)) {
                throw new MapperParseException("Invalid projection {$kind} name: {$name}");
            }
            if (isset($fields[$name]) || isset($aggregates[$name])) {
                throw new MapperParseException("Duplicate name '{$name}' in projection '{$id}'");
            }
            $column = trim($this->requireAttribute($child, 'column'));
            if ($column === '') {
                throw new MapperParseException("projection {$kind} '{$name}' requires column");
            }
            $context = "projection '{$id}' {$kind} '{$name}'";
            if ($column === '*') {
                if ($tag !== 'count') {
                    throw new MapperParseException("{$context} only supports '*' in COUNT(*)");
                }
            } else {
                $this->assertSqlIdentifier($column, $context);
            }
            if ($tag === 'field') {
                $fields[$name] = new ProjectionFieldIr($name, $column);
            } else {
                $aggregates[$name] = new ProjectionAggregateIr($name, $tag, $column);
            }
        }
        if ($fields === [] && $aggregates === []) {
            throw new MapperParseException("projection '{$id}' requires at least one field or aggregate");
        }
        $mapper->addProjection(new ProjectionIr($id, $resultMapId, $fields, $aggregates));
    }

    private function parsePagination(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'mode']);
        $id = $this->queryClassId($node);
        $mode = $this->readOptionalNonEmptyAttribute($node, 'mode') ?? PaginationIr::MODE_OFFSET;
        $mode = strtolower($mode);
        if (!in_array($mode, [PaginationIr::MODE_OFFSET, PaginationIr::MODE_KEYSET], true)) {
            throw new MapperParseException("Unsupported pagination mode '{$mode}'");
        }
        $fields = $columns = [];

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
            if (isset($fields[$name])) {
                throw new MapperParseException("pagination '{$id}' has duplicate field name '{$name}'");
            }
            $column = trim($this->requireAttribute($child, 'column'));
            if (isset($columns[$column])) {
                throw new MapperParseException("pagination '{$id}' has duplicate column '{$column}'");
            }
            $columns[$column] = true;
            $this->assertSqlIdentifier($column, "pagination '{$id}' field '{$name}'");
            $dir = $this->readOptionalNonEmptyAttribute($child, 'dir') ?? PaginationFieldIr::DIR_ASC;
            $dir = strtoupper($dir);
            if (!in_array($dir, [PaginationFieldIr::DIR_ASC, PaginationFieldIr::DIR_DESC], true)) {
                throw new MapperParseException("Unsupported pagination dir '{$dir}' for field '{$name}'");
            }
            $fields[$name] = new PaginationFieldIr($name, $column, $dir);
        }

        if ($mode === PaginationIr::MODE_OFFSET && $fields !== []) {
            throw new MapperParseException("pagination '{$id}' with mode=offset must not define fields");
        }
        if ($mode === PaginationIr::MODE_KEYSET && $fields === []) {
            throw new MapperParseException("pagination '{$id}' with mode=keyset requires at least one <field>");
        }

        $mapper->addPagination(new PaginationIr($id, $mode, array_values($fields)));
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

    /** @internal Shared normalization for XML and attribute statements. */
    public function parseStatement(DOMElement $node, MapperIr $mapper): StatementIr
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

        if ($tag === StatementIr::KIND_SELECT) {
            $allowed[] = 'resultMap';
            $allowed[] = 'resultType';
            $allowed[] = 'lock';
            $allowed[] = 'lockWait';
            $allowed[] = 'stream';
            $allowed[] = 'readOnly';
            $allowed[] = 'noIdentity';
            $allowed[] = 'lookup';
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
                $statementGlobalFilter = $this->parseGlobalFilterClause($statementGlobalFilter, "<select id=\"{$contextId}\">");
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
        } else {
            array_push($allowed, 'writeMap', 'writeParam', 'bulkParam', 'cacheEvict', 'cacheEvictRegions');
            if ($tag === StatementIr::KIND_INSERT) {
                array_push($allowed, 'keyProperty', 'keyFromParam', 'returning', 'resultMap', 'assignToParam',
                    'upsert', 'upsertConflict', 'upsertUpdate');
            } elseif ($tag === StatementIr::KIND_UPDATE) {
                array_push($allowed, 'optimisticLock', 'versionProperty');
            }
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

        if ($tag !== StatementIr::KIND_SELECT) {
            $writeAttrs = $this->parseWriteAttributes($node, $tag);
            $writeMapId = $writeAttrs['writeMapId'];
            $writeParam = $writeAttrs['writeParam'];
            $bulkParam = $writeAttrs['bulkParam'];
            $resultCacheEvict = $writeAttrs['resultCacheEvict'];
            $rawResultCacheEvictRegions = $writeAttrs['rawResultCacheEvictRegions'];
            $optimisticLock = $writeAttrs['optimisticLock'];
            $versionProperty = $writeAttrs['versionProperty'];
        }
        if ($tag === StatementIr::KIND_INSERT) {
            $insertAttrs = $this->parseInsertAttributes($node, $id);
            $resultMapId = $insertAttrs['resultMapId'];
            $assignToParam = $insertAttrs['assignToParam'];
            $upsertDialect = $insertAttrs['upsertDialect'];
            $upsertConflictColumns = $insertAttrs['upsertConflictColumns'];
            $upsertUpdateColumns = $insertAttrs['upsertUpdateColumns'];
            $insertKeyProperty = $insertAttrs['insertKeyProperty'];
            $insertKeyFromParam = $insertAttrs['insertKeyFromParam'];
            $insertReturning = $insertAttrs['insertReturning'];
        }

        $builder = $this->getSqlNodeBuilder();
        $nodes = $builder->buildSqlNodes($node, ignoreTags: $selectKeyNode ? ['selectKey'] : []);
        $staticSql = $builder->tryRenderStaticSql($nodes);
        $rawSql = $staticSql ?? $builder->sqlForValidation($nodes);

        if ($tag === StatementIr::KIND_INSERT) {
            $resultCacheEvictRegions = $this->validateInsertSemantics(
                $id, $resultMapId, $selectKeyNode, $rawSql,
                $insertKeyProperty, $insertKeyFromParam, $insertReturning,
                $writeMapId, $writeParam, $assignToParam, $bulkParam,
                $upsertDialect, $resultCacheEvict, $rawResultCacheEvictRegions,
            );
        } elseif ($tag === StatementIr::KIND_UPDATE || $tag === StatementIr::KIND_DELETE) {
            $resultCacheEvictRegions = $this->validateWriteSemantics(
                $tag, $id, $writeMapId, $writeParam,
                $resultCacheEvict, $rawResultCacheEvictRegions,
                $optimisticLock, $versionProperty,
            );
        }

        [$effectiveTenantColumn, $effectiveTenantParam] = $this->resolveTenantScope($mapper, $applyTenantScope);

        if ($tag === StatementIr::KIND_SELECT) {
            $selectNormalized = $this->validateSelectSemantics(
                $id, $mapper, $rawSql,
                $selectResultType, $resultMapId,
                $stream, $lockMode,
                $resultCacheTtl, $resultCacheRegion, $rawResultCacheMode,
                $criteriaId,
                $softDelete, $withDeletedParam,
                $applyGlobalFilter, $statementGlobalFilter,
                $policyScopeParam,
                $effectiveTenantColumn, $effectiveTenantParam,
            );
            $resultCacheRegion = $selectNormalized['resultCacheRegion'];
            $effectiveSoftDeleteColumn = $selectNormalized['effectiveSoftDeleteColumn'];
            $effectiveGlobalFilters = $selectNormalized['effectiveGlobalFilters'];
            $effectiveGlobalFilterParams = $selectNormalized['effectiveGlobalFilterParams'];
        }

        $selectKey = $this->buildSelectKey($selectKeyNode, $effectiveTextSubstitution, $insertKeyFromParam, $insertKeyProperty);

        $sqlResult = $this->finalizeSql(
            $tag, $id, $nodes, $staticSql,
            $insertReturning, $effectiveGlobalFilterParams,
            $bulkParam, $upsertDialect, $upsertConflictColumns, $upsertUpdateColumns,
            $projectionId, $effectiveTextSubstitution,
        );
        $statement = new StatementIr($tag, $id, $sqlResult['sql'], $client, $resultMapId);
        $statement->setProfile($profile);
        if ($staticSql === null) {
            $statement->setSqlNodes($nodes);
        }
        $statement->setTestParams($sqlResult['testParams']);
        $statement->setForeachCollections($sqlResult['foreachCollections']);
        $statement->setBindNames($sqlResult['bindNames']);
        $statement->setBindParams($sqlResult['bindParams']);
        $statement->setTextParams($sqlResult['textParams']);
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
            $statement->setLock($lockMode, $lockWait);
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
        if ($tag === StatementIr::KIND_INSERT || $tag === StatementIr::KIND_UPDATE) {
            $this->resolveWritePolicy($mapper, $statement);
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
        foreach ($sqlResult['params'] as $index => $name) {
            $statement->addParam(new ParamIr($name, $index + 1));
        }

        $mapper->addStatement($statement);
        return $statement;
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

    private function assertValidClassPrefix(string $value): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value)) {
            throw new MapperParseException("Invalid mapper name/classPrefix: {$value}");
        }
    }
    private function assertTextSubstitution(string $mode, string $context): void
    {
        $allowed = ['raw', 'identifier', 'none'];
        if (!in_array($mode, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} textSubstitution '{$mode}'");
        }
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
    private function isSupportedWriteMode(string $mode): bool
    {
        return in_array($mode, [
            WriteFieldIr::WRITE_INSERT,
            WriteFieldIr::WRITE_UPDATE,
            WriteFieldIr::WRITE_BOTH,
            WriteFieldIr::WRITE_NEVER,
        ], true);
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
            SqlHelper::identifier($trimmed);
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

    private function parseGlobalFilterClause(string $clause, string $context): string
    {
        $trimmed = trim(SqlHelper::stripLineComments($clause));
        if ($trimmed === '') {
            throw new MapperParseException("globalFilter must not be empty in {$context}");
        }
        SqlHelper::mapSqlCode($trimmed, static function (string $part) use ($context): string {
            if (str_contains($part, ';')) {
                throw new MapperParseException("globalFilter must not contain ';' in {$context}");
            }
            if (str_contains($part, '${')) {
                throw new MapperParseException('globalFilter does not support text substitution ${...} in ' . $context);
            }
            if (preg_match('/(?<!:):([a-zA-Z_][a-zA-Z0-9_]*)\\b/', $part) === 1) {
                throw new MapperParseException(
                    "globalFilter uses ':param' placeholder in {$context}; use '#{param}' so bindings are generated"
                );
            }
            return $part;
        });
        if (SqlHelper::hasTopLevelRowLock($trimmed)) {
            throw new MapperParseException("globalFilter must not contain a row lock in {$context}");
        }
        return $trimmed;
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
        if (!SqlHelper::hasTopLevelSetOperator($sql)) {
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

    /**
     * @param SqlNode[] $nodes
     * @param string[] $effectiveGlobalFilterParams
     * @param string[] $upsertConflictColumns
     * @param string[] $upsertUpdateColumns
     * @return array{
     *   sql: string,
     *   params: string[],
     *   textParams: string[],
     *   testParams: string[],
     *   foreachCollections: array<string, array<string, ?string>>,
     *   bindNames: string[],
     *   bindParams: string[],
     * }
     */
    private function finalizeSql(
        string $tag,
        string $id,
        array $nodes,
        ?string $staticSql,
        ?string $insertReturning,
        array $effectiveGlobalFilterParams,
        ?string $bulkParam,
        ?string $upsertDialect,
        array $upsertConflictColumns,
        array $upsertUpdateColumns,
        ?string $projectionId,
        ?string $effectiveTextSubstitution,
    ): array {
        if ($staticSql === '') {
            throw new MapperParseException("Empty SQL in <{$tag} id=\"{$id}\">");
        }
        $hasDynamic = $staticSql === null;
        $sql = $staticSql ?? '';

        $inputs = $this->getSqlNodeBuilder()->collectSqlNodeParams($nodes);
        if ($bulkParam !== null) {
            if ($hasDynamic) {
                throw new MapperParseException("bulkParam is not supported with dynamic SQL in <{$tag} id=\"{$id}\">");
            }
            if ($inputs['hasText']) {
                throw new MapperParseException("bulkParam is not supported with text substitution in <{$tag} id=\"{$id}\">");
            }
            if (in_array($bulkParam, $inputs['params'], true)
                || !array_any($inputs['params'], static fn(string $name): bool => str_starts_with($name, $bulkParam . '.'))) {
                throw new MapperParseException("Bulk statement '{$id}' must reference item fields as #{{$bulkParam}.field}");
            }
        }
        if ($effectiveGlobalFilterParams !== []) {
            $inputs['params'] = array_values(array_unique([...$inputs['params'], ...$effectiveGlobalFilterParams]));
        }

        if ($upsertDialect !== null) {
            if ($hasDynamic) {
                throw new MapperParseException("upsert is not supported with dynamic SQL in <insert id=\"{$id}\">");
            }
            if (SqlHelper::hasTopLevelConflict($sql)) {
                throw new MapperParseException("upsert is not allowed when SQL already contains conflict clause in <insert id=\"{$id}\">");
            }
            $sql = $this->appendUpsertClause($sql, $upsertDialect, $upsertConflictColumns, $upsertUpdateColumns);
        }

        if (!$hasDynamic && $projectionId !== null && !SqlHelper::hasProjection($sql)) {
            throw new MapperParseException("projection '{$projectionId}' requires /*projection*/ placeholder in SQL for '{$id}'");
        }

        if ($insertReturning !== null && !$hasDynamic) {
            $sql = SqlHelper::appendReturningClause($sql, $insertReturning);
        }

        // Text substitution guard
        if ($inputs['hasText'] && ($effectiveTextSubstitution === null || $effectiveTextSubstitution === 'none')) {
            throw new MapperParseException("Text substitution requires textSubstitution for <{$tag} id=\"{$id}\">");
        }

        unset($inputs['hasText']);
        return ['sql' => $sql, ...$inputs];
    }

    /**
     * @return array{
     *     resultCacheRegion: ?string, effectiveSoftDeleteColumn: ?string,
     *     effectiveGlobalFilters: list<string>, effectiveGlobalFilterParams: list<string>
     * }
     */
    private function validateSelectSemantics(
        string $id,
        MapperIr $mapper,
        string $rawSql,
        ?string $selectResultType,
        ?string $resultMapId,
        bool $stream,
        ?string $lockMode,
        ?int $resultCacheTtl,
        ?string $resultCacheRegion,
        ?string $rawResultCacheMode,
        ?string $criteriaId,
        ?bool $softDelete,
        ?string $withDeletedParam,
        bool $applyGlobalFilter,
        ?string $statementGlobalFilter,
        ?string $policyScopeParam,
        ?string $effectiveTenantColumn,
        ?string $effectiveTenantParam,
    ): array {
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
        if ($lockMode !== null && SqlHelper::hasTopLevelRowLock($rawSql)) {
            throw new MapperParseException("SQL already contains a row lock in <select id=\"{$id}\">. Specify the lock only once.");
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

        $effectiveSoftDeleteColumn = null;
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

        $effectiveGlobalFilters = [];
        $effectiveGlobalFilterParams = [];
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
            $filter = SqlTextProcessor::parse($rawGlobalFilter);
            $effectiveGlobalFilters[] = SqlHelper::normalizeSql($filter->getSql());
            array_push($effectiveGlobalFilterParams, ...$filter->getParams());
        }

        $this->assertNoTopLevelSetOperatorWithAppendedWherePolicies(
            sql: $rawSql,
            statementId: $id,
            hasTenantScope: $effectiveTenantColumn !== null && $effectiveTenantParam !== null,
            hasSoftDelete: $effectiveSoftDeleteColumn !== null,
            hasPolicyScope: $policyScopeParam !== null,
            hasGlobalFilter: $effectiveGlobalFilters !== []
        );

        return [
            'resultCacheRegion' => $resultCacheRegion,
            'effectiveSoftDeleteColumn' => $effectiveSoftDeleteColumn,
            'effectiveGlobalFilters' => $effectiveGlobalFilters,
            'effectiveGlobalFilterParams' => $effectiveGlobalFilterParams,
        ];
    }

    /**
     * @return array{
     *     writeMapId: ?string, writeParam: ?string, bulkParam: ?string,
     *     resultCacheEvict: bool, rawResultCacheEvictRegions: ?string,
     *     optimisticLock: ?bool, versionProperty: ?string
     * }
     */
    private function parseWriteAttributes(\DOMElement $node, string $tag): array
    {
        $writeMapId = $this->readOptionalNonEmptyAttribute($node, 'writeMap');
        $writeParam = $this->readOptionalNonEmptyAttribute($node, 'writeParam');
        $bulkParam = $this->readOptionalNonEmptyAttribute($node, 'bulkParam');
        if ($bulkParam !== null && !$this->isValidIdentifier($bulkParam)) {
            throw new MapperParseException("Invalid bulkParam name: {$bulkParam}");
        }
        $resultCacheEvict = $this->readOptionalBoolAttribute($node, 'cacheEvict') ?? true;
        $rawResultCacheEvictRegions = $this->readOptionalNonEmptyAttribute($node, 'cacheEvictRegions');

        $optimisticLock = null;
        $versionProperty = null;
        if ($tag === StatementIr::KIND_UPDATE) {
            $optimisticLock = $this->readOptionalBoolAttribute($node, 'optimisticLock');
            $versionProperty = $this->readOptionalNonEmptyAttribute($node, 'versionProperty');
            if ($versionProperty !== null && !$this->isValidIdentifier($versionProperty)) {
                throw new MapperParseException("Invalid versionProperty name: {$versionProperty}");
            }
        }

        return [
            'writeMapId' => $writeMapId,
            'writeParam' => $writeParam,
            'bulkParam' => $bulkParam,
            'resultCacheEvict' => $resultCacheEvict,
            'rawResultCacheEvictRegions' => $rawResultCacheEvictRegions,
            'optimisticLock' => $optimisticLock,
            'versionProperty' => $versionProperty,
        ];
    }

    /**
     * @return string[] resolved cache evict regions
     */
    private function validateWriteSemantics(
        string $tag,
        string $id,
        ?string $writeMapId,
        ?string $writeParam,
        bool $resultCacheEvict,
        ?string $rawResultCacheEvictRegions,
        ?bool $optimisticLock,
        ?string $versionProperty,
    ): array {
        if ($writeParam !== null && $writeMapId === null) {
            throw new MapperParseException('writeParam requires writeMap');
        }
        $regions = $this->validateCacheEvictRegions($tag, $id, $resultCacheEvict, $rawResultCacheEvictRegions);
        if ($tag === StatementIr::KIND_UPDATE && $versionProperty !== null && $optimisticLock !== true) {
            throw new MapperParseException('versionProperty requires optimisticLock="true"');
        }
        return $regions;
    }

    /**
     * Shared write-branch cache eviction validation (INSERT/UPDATE/DELETE only).
     *
     * @return string[] resolved cache evict regions
     */
    private function validateCacheEvictRegions(string $tag, string $id, bool $resultCacheEvict, ?string $rawResultCacheEvictRegions): array
    {
        if ($rawResultCacheEvictRegions !== null && !$resultCacheEvict) {
            throw new MapperParseException(
                "cacheEvictRegions requires cacheEvict=\"true\" in <{$tag} id=\"{$id}\">"
            );
        }
        return $this->parseRegionList(
            $rawResultCacheEvictRegions,
            'cacheEvictRegions',
            "<{$tag} id=\"{$id}\">"
        );
    }

    /**
     * @return array{
     *     resultMapId: ?string, assignToParam: ?string,
     *     upsertDialect: ?string, upsertConflictColumns: string[], upsertUpdateColumns: string[],
     *     insertKeyProperty: ?string, insertKeyFromParam: ?string, insertReturning: ?string
     * }
     */
    private function parseInsertAttributes(\DOMElement $node, string $id): array
    {
        $resultMapId = $node->hasAttribute('resultMap')
            ? $this->requireAttribute($node, 'resultMap')
            : null;
        $assignToParam = $this->readOptionalNonEmptyAttribute($node, 'assignToParam');

        $upsertDialect = null;
        $upsertConflictColumns = [];
        $upsertUpdateColumns = [];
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

        return [
            'resultMapId' => $resultMapId,
            'assignToParam' => $assignToParam,
            'upsertDialect' => $upsertDialect,
            'upsertConflictColumns' => $upsertConflictColumns,
            'upsertUpdateColumns' => $upsertUpdateColumns,
            'insertKeyProperty' => $insertKeyProperty,
            'insertKeyFromParam' => $insertKeyFromParam,
            'insertReturning' => $insertReturning,
        ];
    }

    /**
     * @return string[] resolved cache evict regions
     */
    private function validateInsertSemantics(
        string $id,
        ?string $resultMapId,
        ?\DOMElement $selectKeyNode,
        string $rawSql,
        ?string $insertKeyProperty,
        ?string $insertKeyFromParam,
        ?string $insertReturning,
        ?string $writeMapId,
        ?string $writeParam,
        ?string $assignToParam,
        ?string $bulkParam,
        ?string $upsertDialect,
        bool $resultCacheEvict,
        ?string $rawResultCacheEvictRegions,
    ): array {
        if ($selectKeyNode !== null && ($insertKeyFromParam !== null || $insertKeyProperty !== null || $insertReturning !== null)) {
            throw new MapperParseException('selectKey attributes on <insert> are not allowed when <selectKey> exists');
        }
        if ($insertReturning !== null && $insertKeyFromParam !== null) {
            throw new MapperParseException('returning cannot be combined with keyFromParam');
        }
        if ($insertReturning !== null) {
            $this->assertReturningValue($insertReturning);
            if (SqlHelper::hasTopLevelReturning($rawSql)) {
                throw new MapperParseException('returning attribute is not allowed when SQL already contains RETURNING');
            }
            if ($insertReturning === '*' && $insertKeyProperty !== null) {
                throw new MapperParseException('returning "*" cannot be combined with keyProperty');
            }
        }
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
        }
        if ($upsertDialect !== null) {
            if ($selectKeyNode !== null || $insertKeyProperty !== null || $insertKeyFromParam !== null) {
                throw new MapperParseException('upsert is not compatible with selectKey/keyProperty/keyFromParam');
            }
            if ($insertReturning !== null && $upsertDialect !== 'pg') {
                throw new MapperParseException('returning with upsert is supported only for upsert="pg"');
            }
        }
        return $this->validateCacheEvictRegions('insert', $id, $resultCacheEvict, $rawResultCacheEvictRegions);
    }

    /** @return array{?string, ?string} */
    private function resolveTenantScope(MapperIr $mapper, bool $applyTenantScope): array
    {
        $column = $mapper->getTenantColumn();
        $param = $mapper->getTenantParam();
        if ($applyTenantScope && $column !== null && $param !== null) {
            return [$column, $param];
        }
        return [null, null];
    }

    private function resolveWritePolicy(MapperIr $mapper, StatementIr $statement): void
    {
        $insert = $statement->getKind() === StatementIr::KIND_INSERT;
        $actor = $mapper->getAuditActorParam();
        $tenant = $statement->getTenantParam();
        $values = [];
        $seen = [];
        foreach ([
            [$insert ? $mapper->getAuditCreatedAtColumn() : null, 'CURRENT_TIMESTAMP'],
            [$mapper->getAuditUpdatedAtColumn(), 'CURRENT_TIMESTAMP'],
            [$insert ? $mapper->getAuditCreatedByColumn() : null, ':' . $actor],
            [$mapper->getAuditUpdatedByColumn(), ':' . $actor],
            [$insert ? $statement->getTenantColumn() : null, ':' . $tenant],
        ] as [$column, $expression]) {
            if ($column === null) {
                continue;
            }
            // Target columns are unqualified in INSERT lists and SET assignments.
            $column = str_contains($column, '.') ? explode('.', $column, 2)[1] : $column;
            $key = strtolower($column);
            if (isset($seen[$key])) {
                throw new MapperParseException("Duplicate policy column '{$column}' in '{$statement->getId()}'");
            }
            $seen[$key] = true;
            $values[$column] = $expression;
        }
        if ($actor !== null && ($mapper->getAuditUpdatedByColumn() !== null
            || ($insert && $mapper->getAuditCreatedByColumn() !== null))) {
            $statement->setAuditBindParams([$actor]);
        }
        if ($insert) {
            $statement->setInsertPolicyValues($values);
        } else {
            $assignments = [];
            foreach ($values as $column => $expression) {
                $assignments[] = $column . ' = ' . $expression;
            }
            $statement->setAuditUpdateAssignments($assignments);
        }
    }

    private function buildSelectKey(
        ?\DOMElement $selectKeyNode,
        ?string $effectiveTextSubstitution,
        ?string $insertKeyFromParam,
        ?string $insertKeyProperty,
    ): ?SelectKeyIr {
        if ($selectKeyNode !== null) {
            return $this->parseSelectKey($selectKeyNode, $effectiveTextSubstitution);
        }
        if ($insertKeyFromParam !== null) {
            return new SelectKeyIr('', SelectKeyIr::ORDER_AFTER, null, [], [], $insertKeyProperty, null, $insertKeyFromParam);
        }
        if ($insertKeyProperty !== null) {
            return new SelectKeyIr('', SelectKeyIr::ORDER_AFTER, null, [], [], $insertKeyProperty, null, null);
        }
        return null;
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

        $builder = $this->getSqlNodeBuilder();
        $skNodes = $builder->buildSqlNodes($node, allowDynamic: false);
        $sql = $builder->tryRenderStaticSql($skNodes)
            ?? throw new MapperParseException('selectKey requires static SQL');

        if ($keyFromParam !== null) {
            if ($sql !== '') {
                throw new MapperParseException('selectKey with keyFromParam must be empty');
            }
            return new SelectKeyIr('', $order, $resultType, [], [], $keyProperty, null, $keyFromParam);
        }

        if ($sql === '') {
            throw new MapperParseException('Empty SQL in <selectKey>');
        }

        $inputs = $builder->collectSqlNodeParams($skNodes);
        if ($inputs['hasText'] && ($textSubstitution === null || $textSubstitution === 'none')) {
            throw new MapperParseException('Text substitution ${...} is not allowed');
        }

        return new SelectKeyIr($sql, $order, $resultType, $inputs['params'], $inputs['textParams'], $keyProperty);
    }
}
