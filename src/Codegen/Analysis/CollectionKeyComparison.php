<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\SqlBoundSelect;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlScan;

/** @internal Structural evidence for exactInteger. The application supplies the storage guarantee. */
final class CollectionKeyComparison
{
    public static function supports(RelationQuery $query): bool
    {
        if (array_diff($query->argumentTypes, ['int']) !== []) {
            return false;
        }
        $single = null;
        $singleOrder = $batchOrder = [];
        if ($query->select !== $query->batchSelect) {
            $single = self::direct($query->select, $singleOrder);
            if ($single === null || count($single->predicates) !== count($query->columns)
                || array_diff(array_keys($query->columns), $single->predicates) !== []) {
                return false;
            }
        }
        if ($query->batchSelect === null) {
            return true;
        }
        $batch = self::batch($query, $batchOrder);
        if ($batch === null || ($single !== null && ($batch->table !== $single->table
            || $batch->columns !== $single->columns
            || self::relativeOrder($single, $singleOrder) !== self::relativeOrder($batch, $batchOrder)
            || count($batch->predicates) !== count($single->predicates)
            || array_diff_assoc($single->predicates, $batch->predicates) !== []))) {
            return false;
        }
        foreach ($query->columns as $name => $alias) {
            $column = $batch->columns === null ? $alias : ($batch->columns[$alias] ?? null);
            if ($column === null || ($batch->predicates[$column] ?? null) !== $name) {
                return false;
            }
        }
        return true;
    }

    /**
     * The order of the keys themselves is immaterial within one list.
     * @param list<array{string,string}> $order
     * @return list<array{string,string}>
     */
    private static function relativeOrder(SqlBoundSelect $select, array $order): array
    {
        $result = [];
        $columns = array_change_key_case($select->columns ?? [], CASE_UPPER);
        $constants = array_change_key_case($select->predicates, CASE_UPPER);
        foreach ($order as [$name, $direction]) {
            $physical = strtoupper($columns[$name] ?? $name);
            if (!isset($constants[$physical])) {
                $result[] = [$physical, $direction];
            }
        }
        return $result;
    }

    /** @param list<array{string,string}> $order */
    public static function direct(StatementIr $statement, array &$order = []): ?SqlBoundSelect
    {
        if ($statement->isDynamic() || $statement->hasSqlPolicy() || $statement->select->hasRuntimeOptions()
            || $statement->textSubstitution !== null) {
            return null;
        }
        $sql = $statement->sql;
        foreach (SqlLexer::scan($sql, SqlScan::Dml) as $at => $token) {
            if ($token === 'ORDER') {
                if (!self::order(substr($sql, $at), $order)) {
                    return null;
                }
                $sql = substr($sql, 0, $at);
                break;
            }
        }
        return SqlBoundSelect::parse($sql);
    }

    /**
     * Replace the one checked IN tuple with equalities for analysis only. Never rewrite application SQL.
     * @param list<array{string,string}> $order
     */
    private static function batch(RelationQuery $query, array &$order): ?SqlBoundSelect
    {
        $batch = $query->source;
        $nodes = $batch->sqlNodes ?? [];
        $head = $nodes[0] ?? null;
        $loop = $nodes[1] ?? null;
        $tail = $nodes[2] ?? null;
        if (!$head instanceof SqlTextNode || !$loop instanceof SqlForeachNode || count($nodes) > 3
            || ($tail !== null && (!$tail instanceof SqlTextNode || !self::order($tail->getSql(), $order)))
            || $batch->hasSqlPolicy() || $batch->select->hasRuntimeOptions() || $batch->textSubstitution !== null
            || $loop->getCollection() !== $batch->getParamOrder()[0]
            || trim($loop->getOpen() ?? '') !== '(' || trim($loop->getClose() ?? '') !== ')'
            || trim($loop->getSeparator() ?? '') !== ',' || count($loop->getChildren()) !== 1) {
            return null;
        }
        $body = $loop->getChildren()[0];
        if (!$body instanceof SqlTextNode) {
            return null;
        }
        $sql = $head->getSql();
        $where = null;
        $left = [];
        foreach (SqlLexer::scan($sql, SqlScan::Dml) as $offset => $token) {
            if ($token === SqlLexer::AMBIGUOUS) {
                return null;
            }
            if ($token === 'WHERE' && $where === null) {
                $where = $offset;
            } elseif ($where !== null) {
                $left[] = substr($sql, $offset, strlen($token));
            }
        }
        if ($where === null || strtoupper(array_pop($left) ?? '') !== 'IN') {
            return null;
        }
        $right = array_values(iterator_to_array(SqlLexer::scan($body->getSql(), SqlScan::Dml)));
        $tuple = count($query->columns) > 1;
        if ($tuple && (array_shift($left) !== '(' || array_pop($left) !== ')'
            || array_shift($right) !== '(' || array_pop($right) !== ')')) {
            return null;
        }
        $terms = [];
        $item = ':' . $loop->getItem();
        foreach (array_keys($query->columns) as $name) {
            if ($terms !== [] && (array_shift($left) !== ',' || array_shift($right) !== ',')) {
                return null;
            }
            $column = array_shift($left);
            if (($left[0] ?? null) === '.') {
                array_shift($left);
                $column .= '.' . array_shift($left);
            }
            $marker = array_shift($right) ?? '';
            if ($tuple) {
                if (!str_starts_with($marker, $item . '.')) {
                    return null;
                }
                $name = substr($marker, strlen($item) + 1);
            } elseif ($marker !== $item) {
                return null;
            }
            $terms[] = $column . ' = :' . $name;
        }
        if ($left !== [] || $right !== []) {
            return null;
        }
        return SqlBoundSelect::parse(substr($sql, 0, $where) . 'WHERE ' . implode(' AND ', $terms));
    }

    /** @param list<array{string,string}> $order */
    private static function order(string $sql, array &$order): bool
    {
        $tokens = array_values(iterator_to_array(SqlLexer::scan($sql, SqlScan::Dml)));
        if (end($tokens) === ';') {
            array_pop($tokens);
        }
        if ($tokens === []) {
            return true;
        }
        if (array_shift($tokens) !== 'ORDER' || array_shift($tokens) !== 'BY') {
            return false;
        }
        do {
            $column = array_shift($tokens) ?? '';
            if ($column === '' || SqlLexer::identifier($column) !== $column) {
                return false;
            }
            if (($tokens[0] ?? null) === '.') {
                array_shift($tokens);
                $column = array_shift($tokens) ?? '';
                if ($column === '' || SqlLexer::identifier($column) !== $column) {
                    return false;
                }
            }
            $direction = in_array($tokens[0] ?? null, ['ASC', 'DESC'], true) ? array_shift($tokens) : 'ASC';
            $order[] = [$column, $direction];
            if ($tokens === []) {
                return true;
            }
        } while (array_shift($tokens) === ',');
        return false;
    }
}
