<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Util\Identifier;
use DOMElement;

/** @internal */
final class SelectOptionsParser
{
    use MapperParserHelpers;

    public const array ATTRIBUTES = [
        'resultMap', 'resultType', 'lock', 'lockWait', 'stream', 'readOnly', 'noIdentity', 'lookup',
        'cacheTtl', 'cacheRegion', 'cacheMode', 'criteria', 'projection', 'pagination',
        'softDelete', 'withDeletedParam', 'policyScopeParam', 'globalFilter', 'applyGlobalFilter',
    ];

    public function __construct(private readonly ?SqlDialect $dialect = null) {}

    public function parse(
        DOMElement $node,
        MapperIr $mapper,
        ?string $resultMapId,
        string $rawSql,
        bool $tenantScoped,
    ): SelectOptionsIr {
        $id = $node->getAttribute('id');
        $selectResultType = $this->readOptionalAttribute($node, 'resultType');
        [$lockMode, $lockWait] = $this->lock($node, $id);
        $stream = $this->readOptionalBoolAttribute($node, 'stream') ?? false;
        $readOnly = $this->readOptionalBoolAttribute($node, 'readOnly') ?? false;
        $noIdentity = $this->readOptionalBoolAttribute($node, 'noIdentity') ?? false;
        $resultCacheTtl = $this->parsePositiveIntAttribute($node, 'cacheTtl');
        $resultCacheRegion = $this->readOptionalNonEmptyAttribute($node, 'cacheRegion');
        $rawResultCacheMode = $this->readOptionalNonEmptyAttribute($node, 'cacheMode');
        $resultCacheMode = $this->normalizeResultCacheMode($rawResultCacheMode, "<select id=\"{$id}\">");
        $softDelete = $this->readOptionalBoolAttribute($node, 'softDelete');
        $withDeletedParam = $this->optionalIdentifier($node, 'withDeletedParam');
        $policyScopeParam = $this->optionalIdentifier($node, 'policyScopeParam');
        $criteriaId = $this->optionalIdentifier($node, 'criteria');
        $projectionId = $this->optionalIdentifier($node, 'projection');
        $paginationId = $this->optionalIdentifier($node, 'pagination');

        if ($stream && $selectResultType === 'array') {
            throw new MappingException('stream select is not allowed with resultType="array"');
        }
        if ($resultCacheTtl !== null && $stream) {
            throw new MappingException("cacheTtl is not allowed with stream select in <select id=\"{$id}\">");
        }
        if ($resultCacheTtl !== null && $lockMode !== null) {
            throw new MappingException("cacheTtl is not allowed with lock select in <select id=\"{$id}\">");
        }
        if ($lockMode !== null && SqlClauses::hasTopLevelRowLock($rawSql, $this->dialect?->lexerMode() ?? 'portable')) {
            throw new MappingException("SQL already contains a row lock in <select id=\"{$id}\">. Specify the lock only once.");
        }
        if ($resultCacheRegion !== null && $resultCacheTtl === null) {
            throw new MappingException("cacheRegion requires cacheTtl in <select id=\"{$id}\">");
        }
        if ($rawResultCacheMode !== null && $resultCacheTtl === null) {
            throw new MappingException("cacheMode requires cacheTtl in <select id=\"{$id}\">");
        }
        if ($resultCacheTtl !== null && $resultCacheRegion === null) {
            $resultCacheRegion = $mapper->getNamespace();
        }
        if ($criteriaId !== null) {
            if ($selectResultType !== null) {
                throw new MappingException('criteria is only allowed with resultMap select');
            }
            if ($resultMapId === null) {
                throw new MappingException('criteria requires resultMap for select');
            }
        }

        $effectiveSoftDeleteColumn = null;
        $mapperSoftDeleteColumn = $mapper->getSoftDeleteColumn();
        if ($softDelete === true && $mapperSoftDeleteColumn === null) {
            throw new MappingException(
                "softDelete=\"true\" requires mapper softDeleteColumn in <select id=\"{$id}\">"
            );
        }
        if ($softDelete !== false) {
            $effectiveSoftDeleteColumn = $mapperSoftDeleteColumn;
        }
        if ($withDeletedParam !== null && $effectiveSoftDeleteColumn === null) {
            throw new MappingException(
                "withDeletedParam requires soft delete policy in <select id=\"{$id}\">"
            );
        }

        [$effectiveGlobalFilters, $effectiveGlobalFilterParams] = $this->filters($node, $mapper, $id);
        $this->assertNoTopLevelSetOperatorWithAppendedWherePolicies(
            sql: $rawSql,
            statementId: $id,
            hasTenantScope: $tenantScoped,
            hasSoftDelete: $effectiveSoftDeleteColumn !== null,
            hasPolicyScope: $policyScopeParam !== null,
            hasGlobalFilter: $effectiveGlobalFilters !== []
        );

        return new SelectOptionsIr(
            resultType: $selectResultType,
            criteriaId: $criteriaId,
            projectionId: $projectionId,
            paginationId: $paginationId,
            stream: $stream,
            readOnly: $readOnly,
            noIdentity: $noIdentity,
            lockMode: $lockMode,
            lockWait: $lockWait,
            resultCacheTtl: $resultCacheTtl,
            resultCacheRegion: $resultCacheRegion,
            resultCacheMode: $resultCacheMode,
            softDeleteColumn: $effectiveSoftDeleteColumn,
            withDeletedParam: $withDeletedParam,
            policyScopeParam: $policyScopeParam,
            globalFilters: $effectiveGlobalFilters,
            globalFilterParams: $effectiveGlobalFilterParams,
            lookup: $node->hasAttribute('lookup') ? $this->requireAttribute($node, 'lookup') : null,
        );
    }

    /** @return array{SelectOptionsIr::LOCK_UPDATE|SelectOptionsIr::LOCK_SHARE|null, SelectOptionsIr::LOCK_WAIT_*|null} */
    private function lock(DOMElement $node, string $id): array
    {
        $lockMode = $this->readOptionalNonEmptyAttribute($node, 'lock');
        $lockWait = $this->readOptionalNonEmptyAttribute($node, 'lockWait');
        if ($lockMode !== null) {
            $lockMode = strtolower($lockMode);
            if ($lockMode !== SelectOptionsIr::LOCK_UPDATE && $lockMode !== SelectOptionsIr::LOCK_SHARE) {
                throw new MappingException("Unsupported lock mode '{$lockMode}' for <select id=\"{$id}\">");
            }
        }
        if ($lockWait !== null) {
            if ($lockMode === null) {
                throw new MappingException("lockWait requires lock for <select id=\"{$id}\">");
            }
            $lockWait = strtolower(str_replace(['-', ' '], '_', $lockWait));
            if ($lockWait !== SelectOptionsIr::LOCK_WAIT_NOWAIT && $lockWait !== SelectOptionsIr::LOCK_WAIT_SKIP_LOCKED) {
                throw new MappingException("Unsupported lock wait '{$lockWait}' for <select id=\"{$id}\">");
            }
        }
        return [$lockMode, $lockWait];
    }

    /** @return array{list<string>, list<string>} */
    private function filters(DOMElement $node, MapperIr $mapper, string $id): array
    {
        $statementGlobalFilter = $this->readOptionalNonEmptyAttribute($node, 'globalFilter');
        if ($statementGlobalFilter !== null) {
            $statementGlobalFilter = self::globalFilter($statementGlobalFilter, "<select id=\"{$id}\">", $this->dialect);
        }
        $applyGlobalFilter = $this->readOptionalBoolAttribute($node, 'applyGlobalFilter') ?? true;
        $filters = $params = [];
        foreach ([$applyGlobalFilter ? $mapper->getGlobalFilter() : null, $statementGlobalFilter] as $filter) {
            if ($filter !== null) {
                $filters[] = $filter->getSql();
                array_push($params, ...$filter->getParams());
            }
        }
        return [$filters, array_values(array_unique($params))];
    }

    private function optionalIdentifier(DOMElement $node, string $name): ?string
    {
        $value = $this->readOptionalNonEmptyAttribute($node, $name);
        if ($value !== null && !Identifier::isValid($value)) {
            throw new MappingException("Invalid {$name} name: {$value}");
        }
        return $value;
    }

    /** @return SelectOptionsIr::RESULT_CACHE_MODE_* */
    private function normalizeResultCacheMode(?string $raw, string $context): string
    {
        if ($raw === null) {
            return SelectOptionsIr::RESULT_CACHE_MODE_NORMAL;
        }

        $normalized = strtolower(str_replace('-', '_', trim($raw)));
        if (str_starts_with($normalized, 'mode_')) {
            $normalized = substr($normalized, 5);
        }

        return match ($normalized) {
            SelectOptionsIr::RESULT_CACHE_MODE_NORMAL,
            SelectOptionsIr::RESULT_CACHE_MODE_GET,
            SelectOptionsIr::RESULT_CACHE_MODE_PUT,
            SelectOptionsIr::RESULT_CACHE_MODE_REFRESH => $normalized,
            default => throw new MappingException(
                "Unsupported cacheMode '{$raw}' in {$context}. Allowed: normal, get, put, refresh."
            ),
        };
    }

    public static function globalFilter(string $clause, string $context, ?SqlDialect $syntax = null): SqlTextNode
    {
        if ($syntax === null && SqlLexer::nestedCommentOffset($clause) !== null) {
            throw SqlTextProcessor::nestedCommentError();
        }
        if (($syntax === null || $syntax->lexerMode() === 'mysql') && SqlLexer::hasExecutableComment($clause)) {
            throw new MappingException(
                "Cannot apply globalFilter with ambiguous mysql SQL in {$context}. Move executable comments into ordinary SQL."
            );
        }
        SqlTextProcessor::assertNoDriverParameters($clause, $syntax, context: "globalFilter in {$context}");
        if (SqlLexicalRules::hasVariableSpans($clause) || SqlLexicalRules::mayNest($clause)) {
            $modes = $syntax === null ? SqlLexicalRules::MODES : [$syntax->lexerMode()];
            foreach ($modes as $dialect) {
                self::validateFilter(trim(SqlFragments::stripLineComments($clause, $dialect)), $context, $dialect);
            }
            $trimmed = trim($clause);
        } else {
            $trimmed = trim(SqlFragments::stripLineComments($clause));
            self::validateFilter($trimmed, $context);
        }
        $filter = SqlTextProcessor::parse($trimmed, dialect: $syntax);
        return new SqlTextNode(SqlFragments::normalizeTemplate($filter->getSql(), $syntax?->lexerMode()), $filter->getParams());
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    private static function validateFilter(string $trimmed, string $context, string $dialect = 'portable'): void
    {
        if ($trimmed === '') {
            throw new MappingException("globalFilter must not be empty in {$context}");
        }
        SqlFragments::mapSqlCode($trimmed, static function (string $part) use ($context): string {
            if (str_contains($part, ';')) {
                throw new MappingException("globalFilter must not contain ';' in {$context}");
            }
            if (str_contains($part, '${')) {
                throw new MappingException('globalFilter does not support text substitution ${...} in ' . $context);
            }
            return $part;
        }, $dialect);
        if (SqlClauses::hasTopLevelRowLock($trimmed, $dialect)) {
            throw new MappingException("globalFilter must not contain a row lock in {$context}");
        }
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
        if (!SqlClauses::hasTopLevelSetOperator($sql, $this->dialect?->lexerMode() ?? 'portable')) {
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

        throw new MappingException(
            'Top-level UNION/INTERSECT/EXCEPT is not supported with '
            . implode(', ', $features)
            . " in <select id=\"{$statementId}\">; apply filters in each branch"
        );
    }
}
