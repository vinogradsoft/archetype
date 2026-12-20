<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;
use Archetype\Database\SqlDialect;
use Archetype\Schema\Ir\MapperSchemaIr;
use DOMElement;

final readonly class MapperXmlParser
{
    use MapperParserHelpers;

    public function parseDraft(
        string $xml,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null,
        ?SqlDialect $dialect = null,
    ): MapperDraft {
        $root = MapperXmlDocument::root($xml);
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
            throw new MappingException("Invalid namespace '{$rawNamespace}' in mapper");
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
            $globalFilter = SelectOptionsParser::globalFilter($globalFilter, 'mapper', $dialect);
        }
        if ($tenantColumn !== null) {
            $this->assertPolicyColumn($tenantColumn, 'mapper', 'tenantColumn');
        }
        if ($tenantParam !== null && !$this->isValidIdentifier($tenantParam)) {
            throw new MappingException("Invalid tenantParam '{$tenantParam}' in mapper");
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
            throw new MappingException("Invalid auditActorParam '{$auditActorParam}' in mapper");
        }

        if ($nameFromXml !== null && $classPrefixFromXml !== null && $nameFromXml !== $classPrefixFromXml) {
            throw new MappingException('Attributes name and classPrefix must match when both are set');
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

        $children = MapperXmlDocument::elements($root);
        $schema = new MapperSchemaIr();
        $fields = new FieldMappingParser();
        $maps = new ResultMapParser($schema, new RelationMapParser($fetchProfile), $fields);
        $writes = new WriteMapParser();
        $queries = new QueryModelParser();
        $fragments = new SqlFragmentCatalog($children);
        $sql = new SqlNodeBuilder($fragments, $dialect);
        $statements = new StatementBuilder($sql);
        $lookups = [];
        $lines = [];
        $definitions = [];
        $propertyLines = [];

        foreach ($children as $node) {
            $tag = $node->nodeName;
            if ($tag === 'sql') {
                continue;
            }
            if (in_array($tag, [StatementIr::KIND_SELECT, StatementIr::KIND_INSERT, StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
                $statement = $this->parseStatement($node, $mapper, $statements, $fragments);
                $lines[$statement->getId()][$statement->getProfile() ?? ''] = $node->getLineNo();
                if ($node->hasAttribute('lookup')) {
                    $lookups[] = [$statement, $this->requireAttribute($node, 'lookup')];
                }
                continue;
            }
            $id = $node->getAttribute('id');
            $definitions[$tag][$id] = $node->getLineNo();
            try {
                match ($tag) {
                    'resultMap' => $propertyLines[$tag][$id] = $maps->parseResultMap($node, $mapper),
                    'embeddableMap' => $propertyLines[$tag][$id] = $maps->parseEmbeddableMap($node, $mapper),
                    'propertyMap' => $fields->parsePropertyMap($node, $mapper),
                    'writeMap' => $writes->parse($node, $mapper),
                    'criteria' => $queries->parseCriteria($node, $mapper),
                    'projection' => $queries->parseProjection($node, $mapper),
                    'pagination' => $queries->parsePagination($node, $mapper),
                    default => throw new MappingException("Unsupported tag: <{$tag}>"),
                };
            } catch (MappingException $error) {
                throw $error->inDefinition($tag, $id, $node->getLineNo());
            }
        }

        $sql->validateUnusedFragments();
        return new MapperDraft(
            $mapper,
            $lookups,
            $schema,
            $lines,
            $dialect,
            $definitions,
            $propertyLines,
        );
    }

    private function parseStatement(
        DOMElement $node,
        MapperIr $mapper,
        StatementBuilder $statements,
        SqlFragmentCatalog $fragments,
    ): StatementIr {
        try {
            $statement = $statements->build($node, $mapper);
        } catch (MappingException $error) {
            $id = $node->getAttribute('id') ?: '?';
            $message = $error->description;
            $label = "<{$node->nodeName} id=\"{$id}\">";
            if (!str_contains($message, $label)) {
                $message .= " in {$label}";
            }
            $line = $error->fragmentId === null ? $node->getLineNo() : $fragments->lineOf($error->fragmentId);
            throw new MappingException(
                $message, 0, $error, $id, $this->readOptionalAttribute($node, 'profile'),
                $error->xmlLine ?? $line, $error->fragmentId,
                lineOffset: max(0, ($error->xmlLine ?? $line) - $line),
            );
        }
        $mapper->addStatement($statement);
        return $statement;
    }

    private function assertValidClassPrefix(string $value): void
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value)) {
            throw new MappingException("Invalid mapper name/classPrefix: {$value}");
        }
    }

    private function assertPolicyColumn(string $column, string $context, string $name = 'softDeleteColumn'): void
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(?:\\.[a-zA-Z_][a-zA-Z0-9_]*)?$/', $column) !== 1) {
            throw new MappingException("Invalid {$name} '{$column}' in {$context}");
        }
    }
}
