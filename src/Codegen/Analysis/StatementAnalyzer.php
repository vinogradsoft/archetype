<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlFragments;
use Archetype\Codegen\Runtime\SqlLexer;
use Archetype\Codegen\Runtime\SqlScan;

/** @internal One analyzer per mapper generation. Statements not used by a cached write cost nothing. */
final class StatementAnalyzer
{
    /** @var \WeakMap<StatementIr, StatementAnalysis> */
    private \WeakMap $results;

    public function analyze(StatementIr $statement): StatementAnalysis
    {
        $this->results ??= new \WeakMap();
        return $this->results[$statement] ??= $this->inspect($statement);
    }

    private function inspect(StatementIr $statement): StatementAnalysis
    {
        $parameters = $statement->getParamNames();
        if ($statement->getTextParams() !== []) {
            return new StatementAnalysis(null, [], $parameters);
        }
        $nodes = $statement->getSqlNodes();
        if ($nodes === null) {
            return $this->sql($statement->getSql(), $parameters);
        }
        $fields = $this->maskedUpdate($nodes, $parameters);
        if ($fields !== null) {
            return $fields;
        }
        $variants = SqlAlternatives::expand($nodes);
        if ($variants === null) {
            return new StatementAnalysis(null, [], $parameters);
        }
        $predicates = null;
        $assignments = [];
        foreach ($variants as $sql) {
            $result = $this->sql($sql, $parameters);
            $assignments = $assignments === null || $result->assignments === null
                ? null : $assignments + $result->assignments;
            $predicates ??= $result->predicates;
            foreach ($predicates as $column => $names) {
                if (($result->predicates[$column] ?? null) !== $names || array_intersect($names, $statement->getBindNames())) {
                    unset($predicates[$column]);
                }
            }
        }
        return new StatementAnalysis($assignments, $predicates ?? [], $parameters);
    }

    /**
     * A flat conditional SET can have thousands of subsets. Each field contributes
     * independent assignments. The head and the WHERE must not change with the mask.
     * @param SqlNode[] $nodes
     * @param list<string> $parameters
     */
    private function maskedUpdate(array $nodes, array $parameters): ?StatementAnalysis
    {
        if (count($nodes) !== 3) {
            return null;
        }
        [$head, $set, $tail] = array_values($nodes);
        if (!$head instanceof SqlTextNode || !$set instanceof SqlSetNode || !$tail instanceof SqlTextNode
            || $head->getTextParams() !== [] || $tail->getTextParams() !== []) {
            return null;
        }
        $parts = FieldAssignments::parts($set);
        if ($parts === null) {
            return null;
        }

        $columns = $fields = [];
        $body = '';
        foreach ($parts as $i => $part) {
            $sql = trim($part['sql']);
            if (($i !== array_key_last($parts) && !str_ends_with($sql, ',')) || str_contains($sql, '--')) {
                return null;
            }
            $result = $this->sql('UPDATE t ' . SqlFragments::applySet($sql), []);
            if ($result->assignments === null || $result->whereOffset !== null) {
                return null;
            }
            $body .= $part['sql'];
            $columns += $result->assignments;
            $fields[$part['field']] = ($fields[$part['field']] ?? []) + $result->assignments;
        }
        $prefix = $head->getSql() . SqlFragments::applySet($body);
        $full = $this->sql($prefix . $tail->getSql(), $parameters);
        if ($full->assignments !== $columns || $full->whereOffset === null
            || $full->whereOffset < strlen($prefix)) {
            return null;
        }
        return new StatementAnalysis($columns, $full->predicates, $parameters, fieldColumns: $fields);
    }

    /** @param list<string> $parameters */
    private function sql(string $sql, array $parameters): StatementAnalysis
    {
        $set = $where = null;
        $header = $targets = $predicate = [];
        $depth = 0;
        $inSet = $inWhere = $done = false;
        foreach (SqlLexer::scan($sql, SqlScan::Dml) as $offset => $token) {
            if ($done || $token === SqlLexer::AMBIGUOUS) {
                return new StatementAnalysis(null, [], $parameters);
            }
            if ($depth === 0) {
                if ($token === ';') {
                    $done = true;
                    continue;
                }
                if ($token === 'SET' && $set === null && $where === null) {
                    $set = $offset;
                    $inSet = true;
                    continue;
                }
                if ($token === 'WHERE') {
                    $where = $offset;
                    $inWhere = true;
                    $inSet = false;
                    continue;
                }
                if ($inSet && $token === 'FROM' && end($targets) !== 'DISTINCT') {
                    $inSet = false;
                }
                if ($inWhere && in_array($token, ['ORDER', 'LIMIT', 'RETURNING'], true)) {
                    $inWhere = false;
                }
            }
            if ($token === '(') {
                $depth++;
            } elseif ($token === ')' && --$depth < 0) {
                return new StatementAnalysis(null, [], $parameters);
            }

            if ($inWhere) {
                $predicate[] = $token;
            } elseif ($inSet) {
                if ($depth === 0 || ($depth === 1 && $token === '(')) {
                    $targets[] = $token;
                }
            } elseif ($set === null && $where === null && $depth === 0) {
                $header[] = $token;
            }
        }
        if ($depth !== 0) {
            return new StatementAnalysis(null, [], $parameters);
        }
        return new StatementAnalysis(
            $this->assignments($targets),
            WhereBindings::resolve($predicate, $this->targetAlias($header)),
            $parameters, $set, $where,
        );
    }

    /** @param list<string> $header Tokens before SET or the DELETE predicate. */
    private function targetAlias(array $header): ?string
    {
        // A joined table or a USING source cannot establish the previous owner.
        $start = 0;
        if (($header[0] ?? '') === 'WITH') {
            // Subquery tokens are omitted from the header.
            $start = array_find_key($header, static fn(string $token): bool => $token === 'UPDATE' || $token === 'DELETE') ?? 0;
        }
        $index = match ($header[$start] ?? '') {
            'UPDATE' => $start + 1,
            'DELETE' => ($header[$start + 1] ?? '') === 'FROM' ? $start + 2 : null,
            default => null,
        };
        if ($index === null) {
            return null;
        }
        if (($header[$index] ?? '') === 'ONLY') {
            $index++;
        }
        while (($header[$index + 1] ?? '') === '.') {
            $index += 2;
        }
        $name = SqlLexer::identifier($header[$index] ?? '');
        $next = $header[++$index] ?? null;
        if ($next === null || $next === 'USING') {
            return $name;
        }
        if ($next === 'AS') {
            $index++;
        }
        if (isset($header[$index + 1]) && $header[$index + 1] !== 'USING') {
            return null;
        }
        return SqlLexer::identifier($header[$index] ?? '');
    }

    /**
     * Inspect the left side of each top-level assignment. Nested commas are already discarded.
     * @param list<string> $tokens
     * @return array<string, true>|null
     */
    private function assignments(array $tokens): ?array
    {
        $columns = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $name = SqlLexer::identifier($tokens[$i]);
            while ($name !== null && ($tokens[$i + 1] ?? '') === '.') {
                $i += 2;
                $name = SqlLexer::identifier($tokens[$i] ?? '');
            }
            if ($name === null || ($tokens[$i + 1] ?? '') !== '=' || ($tokens[$i + 2] ?? ',') === ',') {
                return null;
            }
            $columns[$name] = true;
            while ($i < $count && $tokens[$i] !== ',') {
                $i++;
            }
        }
        return $columns === [] ? null : $columns;
    }
}
