<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;
use DOMElement;

/** @internal Assemble a complete statement before adding it to the draft. */
final class StatementBuilder
{
    use MapperParserHelpers;

    private const array COMMON = ['id', 'client', 'textSubstitution', 'profile', 'applyTenantScope'];
    private const array WRITE = ['writeMap', 'writeParam', 'bulkParam', 'cacheEvict', 'cacheEvictRegions'];

    private readonly SelectOptionsParser $select;
    private readonly InsertOptionsParser $insert;

    public function __construct(private readonly SqlNodeBuilder $sql)
    {
        $this->select = new SelectOptionsParser();
        $this->insert = new InsertOptionsParser($sql);
    }

    public function build(DOMElement $node, MapperIr $mapper): StatementIr
    {
        $tag = $node->nodeName;
        $allowed = match ($tag) {
            StatementIr::KIND_SELECT => SelectOptionsParser::ATTRIBUTES,
            StatementIr::KIND_INSERT => [...self::WRITE, ...InsertOptionsParser::ATTRIBUTES],
            StatementIr::KIND_UPDATE => [...self::WRITE, 'optimisticLock', 'versionProperty'],
            StatementIr::KIND_DELETE => self::WRITE,
            default => throw new MapperParseException("Unsupported statement: <{$tag}>"),
        };
        $this->assertAllowedAttributes($node, [...self::COMMON, ...$allowed]);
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
            self::assertTextSubstitution($textSubstitution, "{$tag} '{$id}'");
        }
        $effectiveTextSubstitution = $textSubstitution ?? $mapper->getTextSubstitution();
        [$tenantColumn, $tenantParam] = $this->resolveTenantScope($mapper, $applyTenantScope);
        $resultMapId = $node->hasAttribute('resultMap') ? $this->requireAttribute($node, 'resultMap') : null;
        $selectKey = $this->selectKeyNode($node);
        $nodes = $this->sql->buildSqlNodes($node, ignoreTags: $selectKey !== null ? ['selectKey'] : []);
        $staticSql = $this->sql->tryRenderStaticSql($nodes);
        $rawSql = $staticSql ?? $this->sql->sqlForValidation($nodes);

        $select = $tag === StatementIr::KIND_SELECT
            ? $this->select->parse($node, $mapper, $resultMapId, $rawSql, $tenantParam !== null)
            : null;
        $bulkParam = $this->readOptionalNonEmptyAttribute($node, 'bulkParam');
        if ($bulkParam !== null && !$this->isValidIdentifier($bulkParam)) {
            throw new MapperParseException("Invalid bulkParam name: {$bulkParam}");
        }
        $insert = $tag === StatementIr::KIND_INSERT
            ? $this->insert->parse(
                $node, $resultMapId, $rawSql, $selectKey, $bulkParam, $effectiveTextSubstitution,
            )
            : null;
        $sqlResult = $this->finalizeSql(
            $tag, $id, $nodes, $staticSql, $select, $insert, $bulkParam, $effectiveTextSubstitution,
        );
        $statement = new StatementIr($tag, $id, $sqlResult['sql'], $client, $resultMapId, $select, $insert);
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
        $statement->setTenantScope($tenantColumn, $tenantParam);
        if ($tag !== StatementIr::KIND_SELECT) {
            $statement->setBulkParam($bulkParam);
            $this->configureWrite($node, $statement);
            if ($tag !== StatementIr::KIND_DELETE) {
                $this->resolveWritePolicy($mapper, $statement);
            }
        }
        foreach ($sqlResult['params'] as $index => $name) {
            $statement->addParam(new ParamIr($name, $index + 1));
        }
        return $statement;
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
                    throw new MapperParseException('Only one <selectKey> is allowed per <insert>');
                }
                $selectKeyNode = $child;
            }
        }
        if ($selectKeyNode !== null && $tag !== StatementIr::KIND_INSERT) {
            throw new MapperParseException('<selectKey> is only allowed inside <insert>');
        }

        return $selectKeyNode;
    }

    private function configureWrite(DOMElement $node, StatementIr $statement): void
    {
        $tag = $statement->getKind();
        $writeMapId = $this->readOptionalNonEmptyAttribute($node, 'writeMap');
        $writeParam = $this->readOptionalNonEmptyAttribute($node, 'writeParam');
        $resultCacheEvict = $this->readOptionalBoolAttribute($node, 'cacheEvict') ?? true;
        $rawResultCacheEvictRegions = $this->readOptionalNonEmptyAttribute($node, 'cacheEvictRegions');

        if ($writeParam !== null && $writeMapId === null) {
            throw new MapperParseException('writeParam requires writeMap');
        }
        $statement->setWriteMapId($writeMapId);
        $statement->setWriteParam($writeParam);
        $statement->setResultCacheEvict($resultCacheEvict);
        $statement->setResultCacheEvictRegions(
            $this->validateCacheEvictRegions($tag, $statement->getId(), $resultCacheEvict, $rawResultCacheEvictRegions),
        );
        if ($tag === StatementIr::KIND_UPDATE) {
            $optimisticLock = $this->readOptionalBoolAttribute($node, 'optimisticLock');
            $versionProperty = $this->readOptionalNonEmptyAttribute($node, 'versionProperty');
            if ($versionProperty !== null && !$this->isValidIdentifier($versionProperty)) {
                throw new MapperParseException("Invalid versionProperty name: {$versionProperty}");
            }
            if ($versionProperty !== null && $optimisticLock !== true) {
                throw new MapperParseException('versionProperty requires optimisticLock="true"');
            }
            $statement->setOptimisticLock($optimisticLock ?? false);
            $statement->setVersionProperty($versionProperty);
        }
    }

    public static function assertTextSubstitution(string $mode, string $context): void
    {
        $allowed = ['raw', 'identifier', 'none'];
        if (!in_array($mode, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} textSubstitution '{$mode}'");
        }
    }

    /** @return string[] */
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

    /** @return string[] */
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

    /**
     * @param SqlNode[] $nodes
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
        ?SelectOptionsIr $select,
        ?InsertOptionsIr $insert,
        ?string $bulkParam,
        ?string $effectiveTextSubstitution,
    ): array {
        if ($staticSql === '') {
            throw new MapperParseException("Empty SQL in <{$tag} id=\"{$id}\">");
        }
        $hasDynamic = $staticSql === null;
        $sql = $staticSql ?? '';

        $inputs = $this->sql->collectSqlNodeParams($nodes);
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
        $effectiveGlobalFilterParams = $select->globalFilterParams ?? [];
        if ($effectiveGlobalFilterParams !== []) {
            $inputs['params'] = array_values(array_unique([...$inputs['params'], ...$effectiveGlobalFilterParams]));
        }

        if ($insert?->upsertDialect !== null) {
            if ($hasDynamic) {
                throw new MapperParseException("upsert is not supported with dynamic SQL in <insert id=\"{$id}\">");
            }
            if (SqlHelper::hasTopLevelConflict($sql)) {
                throw new MapperParseException("upsert is not allowed when SQL already contains conflict clause in <insert id=\"{$id}\">");
            }
            $sql = $this->appendUpsertClause(
                $sql, $insert->upsertDialect, $insert->upsertConflictColumns, $insert->upsertUpdateColumns,
            );
        }

        $projectionId = $select?->projectionId;
        if (!$hasDynamic && $projectionId !== null && !SqlHelper::hasProjection($sql)) {
            throw new MapperParseException("projection '{$projectionId}' requires /*projection*/ placeholder in SQL for '{$id}'");
        }

        if ($insert?->returning !== null && !$hasDynamic) {
            $sql = SqlHelper::appendReturningClause($sql, $insert->returning);
        }

        // Text substitution guard
        if ($inputs['hasText'] && ($effectiveTextSubstitution === null || $effectiveTextSubstitution === 'none')) {
            throw new MapperParseException("Text substitution requires textSubstitution for <{$tag} id=\"{$id}\">");
        }

        unset($inputs['hasText']);
        return ['sql' => $sql, ...$inputs];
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
}
