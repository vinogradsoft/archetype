<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\DuplicateDeclarationException;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingException;
use Archetype\Schema\Ir\MapperSchemaIr;
use Archetype\Sql\SqlDialect;
use Archetype\Util\Identifier;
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
        try {
            if (!$root->hasAttribute('namespace')) {
                throw new MappingException("Missing required attribute 'namespace'");
            }
            $mapper = (new MapperFactory())->create($root->getAttribute('namespace'));
        } catch (MappingException $error) {
            throw new MappingException(
                $error->description . ' in <mapper>', previous: $error,
                xmlLine: $root->getLineNo(), definitionKind: 'mapper',
            );
        }
        $interfaceFromXml = $root->getAttribute('interface');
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
        if ($tenantParam !== null && !Identifier::isValid($tenantParam)) {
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
        if ($auditActorParam !== null && !Identifier::isValid($auditActorParam)) {
            throw new MappingException("Invalid auditActorParam '{$auditActorParam}' in mapper");
        }

        if ($nameFromXml !== null && $classPrefixFromXml !== null && $nameFromXml !== $classPrefixFromXml) {
            throw new MappingException('Attributes name and classPrefix must match when both are set');
        }
        $classPrefix = $nameFromXml ?? $classPrefixFromXml;
        if ($classPrefix !== null) {
            $this->assertValidClassPrefix($classPrefix);
        }

        if ($interfaceFromXml !== '' && (!$interfaceOverride || $interfaceFqcn === null)) {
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
                $lines[$statement->id][$statement->profile ?? ''] = $node->getLineNo();
                continue;
            }
            $id = $node->getAttribute('id');
            try {
                match ($tag) {
                    'resultMap' => $propertyLines[$tag][$id] = $maps->parseResultMap($node, $mapper),
                    'embeddableMap' => $propertyLines[$tag][$id] = $maps->parseEmbeddableMap($node, $mapper),
                    'propertyMap' => $fields->parsePropertyMap($node, $mapper),
                    'writeMap' => $propertyLines[$tag][$id] = $writes->parse($node, $mapper),
                    'criteria' => $queries->parseCriteria($node, $mapper),
                    'projection' => $queries->parseProjection($node, $mapper),
                    'pagination' => $queries->parsePagination($node, $mapper),
                    default => throw new MappingException("Unsupported tag: <{$tag}>"),
                };
            } catch (MappingException|DuplicateDeclarationException $error) {
                if ($error instanceof DuplicateDeclarationException) {
                    $error = new MappingException($error->getMessage(), previous: $error);
                }
                // A second definition always fails, possibly in a child before the ID check.
                $occurrence = isset($definitions[$tag][$id]) ? 2 : 1;
                throw $error->inDefinition($tag, $id, $node->getLineNo(), occurrence: $occurrence);
            }
            $definitions[$tag][$id] = $node->getLineNo();
        }

        $sql->validateUnusedFragments();
        return new MapperDraft(
            $mapper,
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
            $id = $node->getAttribute('id');
            if ($id === '') {
                $id = '?';
            }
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
        try {
            $mapper->addStatement($statement);
        } catch (DuplicateDeclarationException $error) {
            throw new MappingException(
                $error->getMessage(), previous: $error, statementId: $error->value,
                statementProfile: $error->profile, xmlLine: $node->getLineNo(),
            );
        }
        return $statement;
    }

    private function assertValidClassPrefix(string $value): void
    {
        if (!Identifier::isValid($value)) {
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
