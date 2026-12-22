<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\SqlDml;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlIdentifiers;
use Archetype\Sql\SqlLexer;

/** @internal One analyzer per mapper generation. Statements not used by a cached write cost nothing. */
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
        $fields = $this->maskedUpdate($nodes, $parameters);
        if ($fields !== null) {
            return $fields;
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
     * A flat conditional SET can have thousands of subsets. Each field contributes
     * independent assignments. The head and the WHERE must not change with the mask.
     * @param SqlNode[] $nodes
     * @param list<string> $parameters
     */
    private function maskedUpdate(array $nodes, array $parameters): ?StatementAnalysis
    {
        $update = FieldAssignments::update($nodes);
        if ($update === null) {
            return null;
        }
        [$head, $parts, $tail] = $update;

        $columns = $fields = [];
        $body = '';
        foreach ($parts as $i => $part) {
            $sql = trim($part['sql']);
            if (($i !== array_key_last($parts) && !str_ends_with($sql, ',')) || str_contains($sql, '--')) {
                return null;
            }
            $result = $this->sql('UPDATE t ' . SqlFragments::applySet($sql, $this->mode), []);
            if ($result->assignments === null || $result->whereOffset !== null) {
                return null;
            }
            $body .= $part['sql'];
            $columns += $result->assignments;
            foreach ($result->assignments as $column => $_) {
                $fields[$column] = $part['field'];
            }
        }
        $prefix = $head->getSql() . SqlFragments::applySet($body, $this->mode);
        $full = $this->sql($prefix . $tail->getSql(), $parameters);
        if ($full->assignments !== $columns || $full->whereOffset === null
            || $full->whereOffset < strlen($prefix)) {
            return null;
        }
        return new StatementAnalysis($columns, $full->predicates, $parameters, assignmentGuards: $fields, table: $full->table);
    }

    /** @param list<string> $parameters */
    private function sql(string $sql, array $parameters): StatementAnalysis
    {
        $write = SqlDml::parse($sql, $this->mode);
        if ($write === null || $write->kind === 'INSERT') {
            return new StatementAnalysis(null, [], $parameters);
        }
        $table = self::table($write);
        $alias = SqlLexer::identifier(strtoupper($write->alias ?? $write->table));
        return new StatementAnalysis(
            $write->kind === 'UPDATE' ? self::assignments($write) : null,
            WhereBindings::resolve($write->where, $alias),
            $parameters, $write->setOffset, $write->whereOffset, table: $table,
        );
    }

    // A physical lookup can only address the simple names accepted by the read planner.
    private static function table(SqlDml $write): ?string
    {
        $parts = [];
        foreach ([$write->schema, $write->table] as $name) {
            if ($name === null) {
                continue;
            }
            if (SqlLexer::identifier(strtoupper($name)) === null) {
                return null;
            }
            $parts[] = SqlIdentifiers::unquoteName($name);
        }
        return implode('.', $parts);
    }

    /** @return array<string, string|false>|null */
    private static function assignments(SqlDml $write): ?array
    {
        if ($write->columns === null) {
            return null;
        }
        $columns = [];
        foreach ($write->columns as $raw => $path) {
            $name = SqlLexer::identifier(strtoupper($raw));
            if ($name === null) {
                return null;
            }
            $columns[$name] = isset($columns[$name]) ? false : $path;
        }
        return $columns;
    }
}
