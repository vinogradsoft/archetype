<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\CriteriaIr;
use Archetype\Codegen\Ir\CriteriaFieldIr;
use Archetype\Codegen\Ir\CriteriaSortIr;
use Archetype\Codegen\Ir\ProjectionIr;
use Archetype\Codegen\Ir\ProjectionFieldIr;
use Archetype\Codegen\Ir\ProjectionAggregateIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\PaginationFieldIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteEmbeddableIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Schema\Ir\MapperSchemaIr;
use DOMElement;

final class MapperXmlParser
{
    use MapperParserHelpers;

    /** @var array<string, DOMElement> */
    private array $sqlFragments = [];
    private ?string $fetchProfile = null;
    private ?ResultMapParser $resultMapParser = null;
    private ?MapperSchemaIr $lastSchemaIr = null;
    private ?StatementBuilder $statements = null;

    public function parseFile(
        string $path,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null
    ): MapperIr
    {
        $xml = MapperXmlDocument::readFile($path);
        try {
            return $this->parseString($xml, $interfaceFqcn, $interfaceOverride, $profile, $fetchProfile);
        } catch (MapperParseException $error) {
            if ($error->statementId === null) {
                throw $error;
            }
            throw new MapperParseException(
                $path . ': ' . $error->getMessage(), 0, $error, $error->statementId, $error->statementProfile,
                fragmentId: $error->fragmentId,
            );
        }
    }

    public function parseString(
        string $xml,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null
    ): MapperIr
    {
        $draft = $this->parseDraft($xml, $interfaceFqcn, $interfaceOverride, $profile, $fetchProfile);
        $mapper = $draft->validate();
        $this->lastSchemaIr = $draft->schema;
        return $mapper;
    }

    public function parseDraft(
        string $xml,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null,
    ): MapperDraft {
        $this->lastSchemaIr = null;
        $root = MapperXmlDocument::root($xml);
        $this->fetchProfile = $fetchProfile;
        $this->resultMapParser = null;
        $this->statements = null;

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
        $rawNamespace = $this->requireAttribute($root, 'namespace');
        $namespace = MapperXmlDocument::normalizeNamespace($rawNamespace);
        if (!$this->isValidClassName($namespace)) {
            throw new MapperParseException("Invalid namespace '{$rawNamespace}' in mapper");
        }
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
            StatementBuilder::assertTextSubstitution($textSubstitution, 'mapper');
        }
        if ($constructorMode !== null) {
            $this->assertConstructorMode($constructorMode, 'mapper');
        }
        if ($softDeleteColumn !== null) {
            $this->assertPolicyColumn($softDeleteColumn, 'mapper');
        }
        if ($globalFilter !== null) {
            $globalFilter = SelectOptionsParser::globalFilter($globalFilter, 'mapper');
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
        $mapper = new MapperIr($namespace);
        if ($interfaceFqcn !== null) {
            $this->assertValidPhpClassName($interfaceFqcn, 'mapper', 'interface');
            $mapper->setInterface((new InterfaceSignatureReader())->read($interfaceFqcn));
        }
        $mapper->setProfile($profile);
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

        return new MapperDraft(
            $mapper,
            $lookups,
            $this->resultMapParser?->getCollectedSchema() ?? new MapperSchemaIr(),
        );
    }

    public function getLastSchemaIr(): MapperSchemaIr
    {
        return $this->lastSchemaIr ?? new MapperSchemaIr();
    }

    private function getResultMapParser(): ResultMapParser
    {
        return $this->resultMapParser ??= new ResultMapParser($this->fetchProfile);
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
        try {
            $this->statements ??= new StatementBuilder(new SqlNodeBuilder($this->sqlFragments));
            $statement = $this->statements->build($node, $mapper);
        } catch (MapperParseException $error) {
            $id = $node->getAttribute('id') ?: '?';
            $message = $error->getMessage();
            $label = "<{$node->nodeName} id=\"{$id}\">";
            if (!str_contains($message, $label)) {
                $message .= " in {$label}";
            }
            throw new MapperParseException(
                $message, 0, $error, $id, $this->readOptionalAttribute($node, 'profile'),
                $error->fragmentId === null ? $node->getLineNo() : null, $error->fragmentId,
            );
        }
        $mapper->addStatement($statement);
        return $statement;
    }

    private function assertValidClassPrefix(string $value): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value)) {
            throw new MapperParseException("Invalid mapper name/classPrefix: {$value}");
        }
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
}
