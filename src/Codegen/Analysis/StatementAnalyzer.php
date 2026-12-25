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

/** @internal Only inspect writes used for collection keys or graph policy checks. */
final class StatementAnalyzer
{
    /** @var \WeakMap<StatementIr, StatementAnalysis> */
    private \WeakMap $results;

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $mode */
    public function __construct(private readonly string $mode = 'portable') {}

    public function analyze(StatementIr $statement): StatementAnalysis
    {
        $this->results ??= new \WeakMap();
        return $this->results[$statement] ??= $this->inspect($statement);
    }

    /**
     * Prove which columns a non-empty mask can write, independently of old-key recovery.
     * @return array<string, string|false>|null Target column to guard, or false for an unconditional or unknown guard.
     */
    public function updateTargets(StatementIr $statement): ?array
    {
        $nodes = $statement->sqlNodes;
        if ($statement->hasFieldMask() && $nodes !== null && !$statement->inputs->hasText) {
            $update = FieldAssignments::update($nodes);
            if ($update !== null) {
                $tails = SqlAlternatives::afterSet($update->tail, $this->mode);
                return $tails === null ? null : $this->maskedUpdate($update, $tails, targetsOnly: true)?->assignmentGuards;
            }
        }
        $facts = $this->analyze($statement);
        return $facts->assignments === null ? null
            : $facts->assignmentGuards + array_fill_keys(array_keys($facts->assignments), false);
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
        if ($update !== null && ($tail = $update->literalTail()) !== null) {
            $fields = $this->maskedUpdate($update, [$tail->getSql()], $parameters);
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
     * @param list<string> $tails
     * @param list<string> $parameters
     */
    private function maskedUpdate(
        FieldAssignments $update, array $tails, array $parameters = [], bool $targetsOnly = false,
    ): ?StatementAnalysis {
        $head = $update->head->getSql();
        $parts = $update->parts;
        $columns = $fields = [];
        $body = '';
        $leading = $targetsOnly;
        $trailing = true;
        foreach ($parts as $i => $part) {
            $sql = $part['sql'];
            // Use the same edges as applySet(). A comment can sit outside the comma.
            [, $code] = SqlBoundaries::fragmentEdges($sql, $this->mode);
            $leading = $leading && ($i === 0 || str_starts_with($code, ','));
            $trailing = $trailing && ($i === array_key_last($parts) || str_ends_with($code, ','));
            if (!$leading && !$trailing) {
                return null;
            }
            if (str_contains($sql, '--') && (!$targetsOnly || $this->hasLineComment($sql))) {
                return null;
            }
            $result = $this->sql($head . SqlFragments::applySet($sql, $this->mode), []);
            if ($result->setOffset !== strlen($head) || $result->assignments === null || $result->whereOffset !== null) {
                return null;
            }
            $body .= $sql;
            foreach ($result->assignments as $column => $source) {
                // As in SqlDml, a repeated target has no unique source. Keep the
                // target even when different keys can select it independently.
                $columns[$column] = isset($columns[$column]) ? false : $source;
                $guard = $fields[$column] ?? $part['field'];
                $fields[$column] = $guard === $part['field'] ? $guard : false;
            }
        }
        $prefix = $head . SqlFragments::applySet($body, $this->mode);
        $full = null;
        foreach ($tails as $tail) {
            $full = $this->sql($prefix . $tail, $parameters);
            if ($full->assignments !== $columns
                || ($full->whereOffset === null ? !$targetsOnly : $full->whereOffset < strlen($prefix))) {
                return null;
            }
        }
        return $full === null ? null : new StatementAnalysis(
            $columns, $targetsOnly ? [] : $full->predicates, $parameters, assignmentGuards: $fields, table: $full->table,
        );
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
        $alias = SqlLexer::identifier(strtoupper($write->alias ?? $write->table));
        return new StatementAnalysis(
            $write->kind === 'UPDATE' ? $write->normalizedColumns() : null,
            WhereBindings::resolve($write->where, $alias),
            $parameters, $write->setOffset, $write->whereOffset, table: $table,
        );
    }
}
