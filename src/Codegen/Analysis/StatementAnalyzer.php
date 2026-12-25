<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlDml;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlScan;

/** @internal Inspect writes used for collection keys, graph policies and partial updates. */
final class StatementAnalyzer
{
    /** @var \WeakMap<StatementIr, StatementAnalysis> */
    private \WeakMap $results;
    /** @var \WeakMap<StatementIr, FieldTargets> */
    private \WeakMap $masks;

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $mode */
    public function __construct(private readonly string $mode = 'portable') {}

    public function analyze(StatementIr $statement): StatementAnalysis
    {
        $this->results ??= new \WeakMap();
        return $this->results[$statement] ??= $this->inspect($statement);
    }

    /**
     * Prove which columns an UPDATE can write, independently of old-key recovery.
     * @return array<string, string|false>|null Target column to guard, or false for an unconditional or unknown guard.
     */
    public function updateTargets(StatementIr $statement): ?array
    {
        $nodes = $statement->sqlNodes;
        if ($statement->inputs->hasText || $statement->inputs->textParams !== []) {
            if ($statement->textSubstitution !== 'identifier') {
                return null;
            }
            // A template without dynamic tags has already been folded into a single SQL string.
            $nodes ??= [new SqlTextNode($statement->sql, $statement->inputs->params, $statement->inputs->textParams)];
        }
        if ($nodes === null) {
            $facts = $this->analyze($statement);
            // INSERT also has assignments. Only an actual UPDATE has a SET offset.
            return $facts->setOffset === null || $facts->assignments === null
                ? null : array_fill_keys(array_keys($facts->assignments), false);
        }
        $mask = $this->fieldTargets($statement);
        if ($mask !== null) {
            return $mask->analysis?->assignmentGuards;
        }
        // A repeated predicate can obscure the old key without changing any SET target.
        $variants = SqlAlternatives::forUpdateTargets($nodes, $this->mode);
        if ($variants === null) {
            return null;
        }
        $targets = [];
        foreach ($variants as $write) {
            $columns = $write->normalizedColumns();
            if ($columns === null) {
                return null;
            }
            $targets += $columns;
        }
        return array_fill_keys(array_keys($targets), false);
    }

    /** Share the same proof between graph policies and per-statement write permissions. */
    public function fieldTargets(StatementIr $statement): ?FieldTargets
    {
        if (isset($this->masks[$statement])) {
            return $this->masks[$statement];
        }
        $hasText = $statement->inputs->hasText || $statement->inputs->textParams !== [];
        if (!$statement->hasFieldMask() || ($hasText && $statement->textSubstitution !== 'identifier')) {
            return null;
        }
        $update = FieldAssignments::update($statement->sqlNodes ?? []);
        if ($update === null) {
            return null;
        }
        $this->masks ??= new \WeakMap();
        // A recognized mask with unknown targets must not fall back to subset expansion.
        return $this->masks[$statement] = $this->maskedUpdate($update, targetsOnly: true) ?? new FieldTargets(null);
    }

    private function inspect(StatementIr $statement): StatementAnalysis
    {
        $parameters = $statement->inputs->params;
        if ($statement->inputs->textParams !== []) {
            return new StatementAnalysis(null, [], $parameters);
        }
        $nodes = $statement->sqlNodes;
        if ($nodes === null) {
            return $this->sql($statement->sql, $parameters);
        }
        $update = FieldAssignments::update($nodes);
        if ($update !== null) {
            $fields = $this->maskedUpdate($update, $parameters)?->analysis;
            if ($fields !== null) {
                return $fields;
            }
        }
        $variants = SqlAlternatives::expand($nodes, $this->mode);
        if ($variants === null) {
            // A foreach obscures the predicate but can leave a complete, literal write target.
            $head = $nodes[0] ?? null;
            $prefix = $head instanceof SqlTextNode ? $this->sql($head->getSql(), []) : null;
            $fixed = $prefix?->whereOffset !== null || $prefix?->setOffset !== null || ($nodes[1] ?? null) instanceof SqlSetNode;
            return new StatementAnalysis(null, [], $parameters, table: $fixed ? $prefix?->table : null);
        }
        $tables = [];
        $predicates = $required = null;
        $assignments = [];
        foreach ($variants as $sql) {
            $result = $this->sql($sql, $parameters);
            $tables[$result->table ?? ''] = true;
            if ($assignments !== null && $result->assignments !== null) {
                $required = $required === null ? $result->assignments : array_intersect_key($required, $result->assignments);
                foreach ($result->assignments as $column => $path) {
                    $assignments[$column] = ($assignments[$column] ?? $path) === $path ? $path : false;
                }
            } else {
                $assignments = null;
            }
            $predicates ??= $result->predicates;
            foreach ($predicates as $column => $names) {
                if (($result->predicates[$column] ?? null) !== $names || array_intersect($names, $statement->inputs->bindNames) !== []) {
                    unset($predicates[$column]);
                }
            }
        }
        $table = count($tables) === 1 && !isset($tables['']) ? array_key_first($tables) : null;
        return new StatementAnalysis(
            $assignments, $predicates ?? [], $parameters,
            assignmentGuards: array_fill_keys(array_keys(array_diff_key($assignments ?? [], $required ?? [])), false),
            table: $table,
        );
    }

    /**
     * A flat conditional SET can have thousands of subsets. Parse each field against
     * the real UPDATE target, then verify the combined assignments with every tail.
     * @param list<string> $parameters
     */
    private function maskedUpdate(
        FieldAssignments $update, array $parameters = [], bool $targetsOnly = false,
    ): ?FieldTargets {
        $tail = $update->literalTail();
        if (!$targetsOnly && $tail === null) {
            return null;
        }
        $head = $update->head->getSql();
        $parts = $update->parts;
        $columns = $fields = $guards = [];
        $body = '';
        $leading = $targetsOnly;
        $trailing = true;
        foreach ($parts as $i => $part) {
            $sql = $part['sql'];
            // Use the same edges as applySet(). A comment can sit outside the comma.
            [, $code] = SqlBoundaries::fragmentEdges($sql, $this->mode);
            $leading = $leading && ($i === 0 || str_starts_with($code, ','));
            $trailing = $trailing && ($i === array_key_last($parts) || str_ends_with($code, ','));
            if ((!$leading && !$trailing) || (str_contains($sql, '--') && (!$targetsOnly || $this->hasLineComment($sql)))) {
                return new FieldTargets(null, unknownField: $part['field']);
            }
            $write = SqlDml::parse($head . SqlFragments::applySet($sql, $this->mode), $this->mode);
            if ($write?->kind !== 'UPDATE' || $write->setOffset !== strlen($head) || $write->whereOffset !== null
                || ($assignments = $write->normalizedColumns()) === null) {
                return new FieldTargets(null, unknownField: $part['field']);
            }
            if ($targetsOnly) {
                foreach ($write->columns ?? [] as $token => $_) {
                    $guards[$token][$part['field']] = true;
                }
            }
            $body .= $sql;
            foreach ($assignments as $column => $source) {
                // As in SqlDml, a repeated target has no unique source. Keep the
                // target even when different keys can select it independently.
                $columns[$column] = isset($columns[$column]) ? false : $source;
                $guard = $fields[$column] ?? $part['field'];
                $fields[$column] = $guard === $part['field'] ? $guard : false;
            }
        }
        $prefix = $head . SqlFragments::applySet($body, $this->mode);
        $variants = $tail !== null
            ? [SqlDml::parse($prefix . $tail->getSql(), $this->mode)]
            : SqlAlternatives::forUpdateTargets($update->tail, $this->mode, $prefix);
        if ($variants === null) {
            return null;
        }
        $full = null;
        foreach ($variants as $write) {
            if ($targetsOnly && $write?->columns !== null) {
                $extra = array_key_first(array_diff_key($write->columns, $guards));
                if ($extra !== null || count($write->columns) !== count($guards)) {
                    return new FieldTargets(null, extraColumn: $extra);
                }
            }
            if ($write?->kind !== 'UPDATE' || $write->normalizedColumns() !== $columns
                || ($write->whereOffset === null ? !$targetsOnly : $write->whereOffset < strlen($prefix))) {
                return null;
            }
            $full = $write;
        }
        return $full === null ? null : new FieldTargets(new StatementAnalysis(
            $columns, $targetsOnly ? [] : self::predicates($full), $parameters,
            assignmentGuards: $fields, table: $full->simpleTable(foldUnquoted: $targetsOnly && $this->mode === 'standard'),
        ), $guards);
    }

    /** A real line comment could consume the next assignment. Dashes inside a literal cannot. */
    private function hasLineComment(string $sql): bool
    {
        foreach ($this->mode === 'portable' ? SqlLexicalRules::MODES : [$this->mode] as $mode) {
            if (SqlLexer::scan($sql, SqlScan::Comments, $mode)->valid()) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $parameters */
    private function sql(string $sql, array $parameters): StatementAnalysis
    {
        $write = SqlDml::parse($sql, $this->mode);
        if ($write === null) {
            return new StatementAnalysis(null, [], $parameters);
        }
        $table = $write->simpleTable();
        if ($write->kind === 'INSERT') {
            return new StatementAnalysis($write->normalizedColumns(), [], $parameters, table: $table);
        }
        return new StatementAnalysis(
            $write->kind === 'UPDATE' ? $write->normalizedColumns() : null,
            self::predicates($write),
            $parameters, $write->setOffset, $write->whereOffset, table: $table,
        );
    }

    /** @return array<string, list<string>> */
    private static function predicates(SqlDml $write): array
    {
        $alias = SqlLexer::identifier(strtoupper($write->alias ?? $write->table));
        return WhereBindings::resolve($write->where, $alias);
    }
}
