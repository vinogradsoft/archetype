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
    use MapperParserHelpers;

    private const int DEFAULT_MAX_MAPPER_XML_BYTES = 10485760; // 10 MiB

    /** @var array<string, DOMElement> */
    private array $sqlFragments = [];
    /** @var array<string, string> */
    private array $sqlFragmentCache = [];
    private ?string $fetchProfile = null;
    private ?ResultMapParser $resultMapParser = null;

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
        $this->resultMapParser = null;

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
                $this->parseStatement($node, $mapper);
                continue;
            }
            throw new MapperParseException("Unsupported tag: <{$tag}>");
        }

        (new MapperValidator())->validate($mapper, $interfaceFqcn);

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

    private function getResultMapParser(): ResultMapParser
    {
        return $this->resultMapParser ??= new ResultMapParser($this->fetchProfile);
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
            $sql = SqlTextProcessor::normalizeWhitespace($this->concatSqlNodes($nodes));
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
        return SqlTextProcessor::normalizeWhitespace($sql);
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
        $params = SqlTextProcessor::extractParams($clause);
        $sql = SqlTextProcessor::convertPlaceholders($clause);
        $sql = SqlTextProcessor::normalizeWhitespace($sql);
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

    private function assertSelectResultType(string $type): void
    {
        if (!in_array($type, ['int', 'float', 'string', 'bool', 'array'], true)) {
            throw new MapperParseException("Unsupported select resultType: {$type}");
        }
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
    private function rootParamName(string $name): string
    {
        $pos = strpos($name, '.');
        if ($pos === false) {
            return $name;
        }
        return substr($name, 0, $pos);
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
        $params = SqlTextProcessor::extractParams($text);
        $textParams = SqlTextProcessor::extractTextParams($text);
        $sql = SqlTextProcessor::convertPlaceholders($text);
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
        return SqlTextProcessor::normalizeWhitespace(implode('', $parts));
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

        $params = SqlTextProcessor::extractParams($sql);
        $textParams = SqlTextProcessor::extractTextParams($sql);
        if ($textParams !== [] && ($textSubstitution === null || $textSubstitution === 'none')) {
            throw new MapperParseException('Text substitution ${...} is not allowed');
        }
        $sql = SqlTextProcessor::convertPlaceholders($sql);

        return new SelectKeyIr($sql, $order, $resultType, $params, $textParams, $keyProperty);
    }
}
