<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\SqlInputCollector;
use Archetype\Codegen\Analysis\SqlTemplate;
use Archetype\Codegen\Dialect\UpsertDialectResolver;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\SqlInputsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\UpdateOptionsIr;
use Archetype\Codegen\Ir\WriteOptionsIr;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlIdentifiers;
use Archetype\Util\Identifier;
use DOMElement;

/** @internal Assemble a complete statement before adding it to the draft. */
final class StatementBuilder
{
    use MapperParserHelpers;

    private const array COMMON = ['id', 'client', 'textSubstitution', 'profile', 'applyTenantScope'];
    private const array WRITE = [...self::COMMON, 'writeMap', 'writeParam', 'bulkParam', 'cacheEvict', 'cacheEvictRegions'];
    private const array ATTRIBUTES = [
        StatementIr::KIND_SELECT => [...self::COMMON, ...SelectOptionsParser::ATTRIBUTES],
        StatementIr::KIND_INSERT => [...self::WRITE, ...InsertOptionsParser::ATTRIBUTES],
        StatementIr::KIND_UPDATE => [...self::WRITE, 'optimisticLock', 'versionProperty'],
        StatementIr::KIND_DELETE => self::WRITE,
    ];

    private readonly SelectOptionsParser $select;
    private readonly InsertOptionsParser $insert;

    public function __construct(private readonly SqlNodeBuilder $sql)
    {
        $this->select = new SelectOptionsParser($sql->dialect);
        $this->insert = new InsertOptionsParser($sql);
    }

    public function build(DOMElement $node, MapperIr $mapper): StatementIr
    {
        try {
            return $this->parse($node, $mapper);
        } catch (\InvalidArgumentException $error) {
            throw new MappingException($error->getMessage(), previous: $error);
        }
    }

    private function parse(DOMElement $node, MapperIr $mapper): StatementIr
    {
        $tag = $node->nodeName;
        $allowed = self::ATTRIBUTES[$tag] ?? throw new MappingException("Unsupported statement: <{$tag}>");
        $this->assertAllowedAttributes($node, $allowed);
        $id = $this->requireAttribute($node, 'id');
        if (!Identifier::isValid($id)) {
            throw new MappingException("Invalid {$tag} id: {$id}");
        }
        $applyTenantScope = $this->readOptionalBoolAttribute($node, 'applyTenantScope') ?? true;
        $client = $node->getAttribute('client');
        if ($client === '') {
            $client = 'default';
        }
        $profile = $this->readOptionalNonEmptyAttribute($node, 'profile');
        if ($profile !== null && !Identifier::isValid($profile)) {
            throw new MappingException("Invalid profile name: {$profile}");
        }
        $textSubstitution = $this->readOptionalNonEmptyAttribute($node, 'textSubstitution');
        if ($textSubstitution !== null) {
            self::assertTextSubstitution($textSubstitution, "{$tag} '{$id}'");
        }
        $effectiveTextSubstitution = $textSubstitution ?? $mapper->getTextSubstitution();
        [$tenantColumn, $tenantParam] = $this->resolveTenantScope($mapper, $applyTenantScope);
        $resultMapId = $node->hasAttribute('resultMap') ? $this->requireAttribute($node, 'resultMap') : null;
        $selectKey = $this->selectKeyNode($node);
        $upsert = $tag === StatementIr::KIND_INSERT ? $this->insert->dialect($node) : null;
        $modes = $upsert === null ? null : UpsertDialectResolver::lexerModes($upsert->name, $this->sql->dialect);
        $nodes = $this->sql->buildSqlNodes($node, ignoreTags: $selectKey !== null ? ['selectKey'] : [], modes: $modes);
        $mode = match (true) {
            $modes === null => $this->sql->dialect?->lexerMode(),
            count($modes) === 1 => $modes[0],
            default => null,
        };
        $staticSql = SqlTemplate::staticSql($nodes, $mode);
        $rawSql = $staticSql ?? SqlTemplate::forValidation($nodes);
        SqlParameterBoundaries::validate($nodes, $rawSql, $this->sql->dialect);

        $select = $tag === StatementIr::KIND_SELECT
            ? $this->select->parse($node, $mapper, $resultMapId, $rawSql, $tenantParam !== null)
            : null;
        $bulkParam = $this->readOptionalNonEmptyAttribute($node, 'bulkParam');
        if ($bulkParam !== null && !Identifier::isValid($bulkParam)) {
            throw new MappingException("Invalid bulkParam name: {$bulkParam}");
        }
        [$policy, $actor] = $this->writePolicy($mapper, $tag, $id, $tenantColumn, $tenantParam);
        $insert = $tag === StatementIr::KIND_INSERT
            ? $this->insert->parse($node, $rawSql, $selectKey, $effectiveTextSubstitution, $upsert, $policy)
            : null;
        $update = $tag === StatementIr::KIND_UPDATE ? $this->updateOptions($node, $policy) : null;
        $write = $select === null ? $this->writeOptions($node, $bulkParam, $actor) : null;
        $inputs = $this->collectInputs(
            $tag, $id, $nodes, $staticSql, $select, $bulkParam, $effectiveTextSubstitution,
        );
        return new StatementIr(
            $tag, $id, $staticSql ?? '', $client, $resultMapId,
            select: $select, insert: $insert, update: $update, write: $write, profile: $profile,
            inputs: $inputs, sqlNodes: $staticSql === null ? $nodes : null,
            textSubstitution: $effectiveTextSubstitution === 'none' ? null : $effectiveTextSubstitution,
            tenantColumn: $tenantColumn, tenantParam: $tenantParam,
        );
    }

    private function selectKeyNode(DOMElement $node): ?DOMElement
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
                    throw new MappingException('Only one <selectKey> is allowed per <insert>');
                }
                $selectKeyNode = $child;
            }
        }
        if ($selectKeyNode !== null && $tag !== StatementIr::KIND_INSERT) {
            throw new MappingException('<selectKey> is only allowed inside <insert>');
        }

        return $selectKeyNode;
    }

    private function writeOptions(DOMElement $node, ?string $bulkParam, ?string $actor): WriteOptionsIr
    {
        return new WriteOptionsIr(
            writeMapId: $this->readOptionalNonEmptyAttribute($node, 'writeMap'),
            writeParam: $this->readOptionalNonEmptyAttribute($node, 'writeParam'),
            bulkParam: $bulkParam,
            cacheEvict: $this->readOptionalBoolAttribute($node, 'cacheEvict') ?? true,
            cacheEvictRegions: $this->parseRegionList(
                $this->readOptionalNonEmptyAttribute($node, 'cacheEvictRegions'), 'cacheEvictRegions',
                "<{$node->nodeName} id=\"{$node->getAttribute('id')}\">",
            ),
            auditActorParam: $actor,
        );
    }

    /** @param array<string, string> $policy */
    private function updateOptions(DOMElement $node, array $policy): UpdateOptionsIr
    {
        $property = $this->readOptionalNonEmptyAttribute($node, 'versionProperty');
        if ($property !== null && !Identifier::isValid($property)) {
            throw new MappingException("Invalid versionProperty name: {$property}");
        }
        $assignments = [];
        foreach ($policy as $column => $expression) {
            $assignments[] = $column . ' = ' . $expression;
        }
        return new UpdateOptionsIr(
            $this->readOptionalBoolAttribute($node, 'optimisticLock') ?? false, $property, $assignments,
        );
    }

    public static function assertTextSubstitution(string $mode, string $context): void
    {
        $allowed = ['raw', 'identifier', 'none'];
        if (!in_array($mode, $allowed, true)) {
            throw new MappingException("Unsupported {$context} textSubstitution '{$mode}'");
        }
    }

    /** @return list<string> */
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
                throw new MappingException("Empty region name in {$attribute} for {$context}");
            }
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $result[] = $name;
        }

        return $result;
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

    /** @return array{array<string, string>, ?string} Column expressions and the actor they reference. */
    private function writePolicy(
        MapperIr $mapper,
        string $tag,
        string $id,
        ?string $tenantColumn,
        ?string $tenant,
    ): array {
        if ($tag !== StatementIr::KIND_INSERT && $tag !== StatementIr::KIND_UPDATE) {
            return [[], null];
        }
        $insert = $tag === StatementIr::KIND_INSERT;
        $actor = $mapper->getAuditActorParam();
        $values = [];
        $seen = [];
        foreach ([
            [$insert ? $mapper->getAuditCreatedAtColumn() : null, 'CURRENT_TIMESTAMP'],
            [$mapper->getAuditUpdatedAtColumn(), 'CURRENT_TIMESTAMP'],
            // UPDATE must preserve the creator, even if the mapper has no INSERT.
            [$mapper->getAuditCreatedByColumn(), $insert ? ':' . $actor : null],
            [$mapper->getAuditUpdatedByColumn(), ':' . $actor],
            // UPDATE uses the tenant as a predicate only. An audit assignment must never target it.
            [$tenantColumn, $insert ? ':' . $tenant : null],
        ] as [$column, $expression]) {
            if ($column === null) {
                continue;
            }
            // Target columns are unqualified in INSERT lists and SET assignments.
            $column = SqlIdentifiers::unqualifiedColumn($column);
            $key = strtolower($column);
            if (isset($seen[$key])) {
                throw new MappingException("Duplicate policy column '{$column}' in '{$id}'");
            }
            $seen[$key] = true;
            if ($expression !== null) {
                $values[$column] = $expression;
            }
        }
        $usesActor = $mapper->getAuditUpdatedByColumn() !== null || ($insert && $mapper->getAuditCreatedByColumn() !== null);
        return [$values, $usesActor ? $actor : null];
    }

    /** @param SqlNode[] $nodes */
    private function collectInputs(
        string $tag,
        string $id,
        array $nodes,
        ?string $staticSql,
        ?SelectOptionsIr $select,
        ?string $bulkParam,
        ?string $effectiveTextSubstitution,
    ): SqlInputsIr {
        if ($staticSql === '') {
            throw new MappingException("Empty SQL in <{$tag} id=\"{$id}\">");
        }
        $hasDynamic = $staticSql === null;

        $inputs = SqlInputCollector::collect($nodes, $select->globalFilterParams ?? []);
        if ($bulkParam !== null) {
            if ($hasDynamic) {
                throw new MappingException("bulkParam is not supported with dynamic SQL in <{$tag} id=\"{$id}\">");
            }
            if ($inputs->hasText) {
                throw new MappingException("bulkParam is not supported with text substitution in <{$tag} id=\"{$id}\">");
            }
            if (in_array($bulkParam, $inputs->params, true)
                || !array_any($inputs->params, static fn(string $name): bool => str_starts_with($name, $bulkParam . '.'))) {
                throw new MappingException("Bulk statement '{$id}' must reference item fields as #{{$bulkParam}.field}");
            }
        }

        $projectionId = $select?->projectionId;
        if (!$hasDynamic && $projectionId !== null && !SqlClauses::hasProjection($staticSql, $this->sql->dialect?->lexerMode() ?? 'portable')) {
            throw new MappingException("projection '{$projectionId}' requires /*projection*/ placeholder in SQL for '{$id}'");
        }

        // Text substitution guard
        if ($inputs->hasText && ($effectiveTextSubstitution === null || $effectiveTextSubstitution === 'none')) {
            throw new MappingException("Text substitution requires textSubstitution for <{$tag} id=\"{$id}\">");
        }

        return $inputs;
    }
}
