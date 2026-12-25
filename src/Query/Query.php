<?php
declare(strict_types=1);

namespace Archetype\Query;

use Archetype\Database\Client;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;

final class Query implements BindableQuery
{
    private string $select = '*';
    private string $from = '';
    /** @var string[] */
    private array $joins = [];
    /** @var string[] */
    private array $wheres = [];
    /** @var array<string, mixed> */
    private array $bind = [];
    /** @var string[] */
    private array $groupBy = [];
    /** @var string[] */
    private array $havings = [];
    /** @var string[] */
    private array $orderBy = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private int $paramIndex = 0;
    private int $subqueryIndex = 0;
    private ?string $unionSql = null;

    /** @var 'portable'|'standard'|'mysql'|'sqlite' */
    private readonly string $mode;

    private function __construct(public readonly ?SqlDialect $dialect = null)
    {
        $this->mode = $dialect?->lexerMode() ?? 'portable';
    }

    public static function select(string $columns = '*', ?SqlDialect $dialect = null): self
    {
        $q = new self($dialect);
        $q->select = $q->clause($columns);
        return $q;
    }

    /**
     * @param list<mixed> $params
     */
    public static function raw(string $sql, array $params = [], ?SqlDialect $dialect = null): BindableQuery
    {
        [$sql, $bindings] = self::compilePositional($sql, $params, '__qbr', $dialect?->lexerMode() ?? 'portable');
        return new RawExpression($sql, $bindings, $dialect);
    }

    public static function union(BindableQuery ...$parts): self
    {
        return self::combine('UNION', $parts);
    }

    public static function unionAll(BindableQuery ...$parts): self
    {
        return self::combine('UNION ALL', $parts);
    }

    /** @param BindableQuery[] $parts */
    private static function combine(string $operator, array $parts): self
    {
        if (count($parts) < 2) {
            throw new \RuntimeException("{$operator} requires at least 2 queries");
        }
        // A portable part can precede the one that fixes the syntax for the whole union.
        $dialect = null;
        foreach ($parts as $part) {
            $dialect = $part->dialect;
            if ($dialect !== null) {
                break;
            }
        }
        $query = new self($dialect);
        $selects = [];
        foreach (array_values($parts) as $i => $part) {
            $sql = QueryInterpolation::embedQuery($part, "__qbu{$i}_", $query->bind, $query->mode);
            // Derived tables keep ORDER BY and LIMIT local on all supported drivers.
            $selects[] = "SELECT * FROM ({$sql}) AS __u{$i}";
        }
        $query->unionSql = implode(" {$operator} ", $selects);
        return $query;
    }

    public function from(string $table): self
    {
        $this->assertNotUnion('from');
        $this->from = $this->clause($table);
        return $this;
    }

    public function join(string $joinClause): self
    {
        $this->assertNotUnion('join');
        $this->joins[] = $this->clause($joinClause);
        return $this;
    }

    /**
     * @param list<mixed> $params
     */
    public function where(string $condition, array $params = []): self
    {
        $this->assertNotUnion('where');
        $this->wheres[] = $this->compileCondition($condition, $params);
        return $this;
    }

    /**
     * @param list<mixed> $params
     */
    public function having(string $condition, array $params = []): self
    {
        $this->assertNotUnion('having');
        $this->havings[] = $this->compileCondition($condition, $params);
        return $this;
    }

    public function groupBy(string $columns): self
    {
        $this->assertNotUnion('groupBy');
        $this->groupBy[] = $this->clause($columns);
        return $this;
    }

    public function orderBy(string $columns): self
    {
        $this->orderBy[] = $this->clause($columns);
        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limit = max(0, $limit);
        return $this;
    }

    public function offset(int $offset): self
    {
        // MySQL and SQLite require LIMIT even when only an offset was requested.
        $this->limit ??= PHP_INT_MAX;
        $this->offset = max(0, $offset);
        return $this;
    }

    public function __toString(): string
    {
        $sql = $this->unionSql ?? $this->selectSql();

        if ($this->orderBy !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orderBy);
        }

        if ($this->limit !== null) {
            $sql .= ' LIMIT :__qbL';
        }

        if ($this->offset !== null) {
            $sql .= ' OFFSET :__qbO';
        }

        return $sql;
    }

    private function selectSql(): string
    {
        if ($this->from === '') {
            throw new \RuntimeException('Query requires FROM clause');
        }

        $sql = 'SELECT ' . $this->select . ' FROM ' . $this->from;

        foreach ($this->joins as $join) {
            $sql .= ' ' . $join;
        }

        if ($this->wheres !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $this->wheres);
        }

        if ($this->groupBy !== []) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groupBy);
        }

        if ($this->havings !== []) {
            $sql .= ' HAVING ' . implode(' AND ', $this->havings);
        }

        return $sql;
    }

    /** @return array<string, mixed> */
    public function getBindParams(): array
    {
        $bind = $this->bind;

        if ($this->limit !== null) {
            $bind['__qbL'] = $this->limit;
        }

        if ($this->offset !== null) {
            $bind['__qbO'] = $this->offset;
        }

        return $bind;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchAll(Client $client): array
    {
        if ($this->dialect !== null && $client instanceof ProviderCapabilitiesProvider) {
            QueryInterpolation::assertDialect($this, $client->providerCapabilities()->lexerMode);
        }
        $bind = $this->getBindParams();
        return $client->select((string)$this, $bind !== [] ? $bind : null);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function fetchOne(Client $client): ?array
    {
        if ($this->limit === 0) {
            return null;
        }
        $rows = (clone $this)->limit(1)->fetchAll($client);
        return $rows[0] ?? null;
    }

    public function fetchInt(Client $client): int
    {
        $row = $this->fetchOne($client);
        if ($row === null) {
            return 0;
        }
        return (int)reset($row);
    }

    /** Projections, sources and sort keys have no binding argument. */
    private function clause(string $sql): string
    {
        if (strpbrk($sql, SqlScan::DRIVER_START . ';') === false) {
            return $sql;
        }
        foreach (SqlParameters::queryParameters($sql, $this->mode) as $_) {
            throw new \RuntimeException('Query parameters belong in where(), having() or raw()');
        }
        return SqlBoundaries::beforeClause($sql, '', $this->mode);
    }

    /** @param list<mixed> $params */
    private function compileCondition(string $condition, array $params): string
    {
        // Publish counters and values only after the whole condition has compiled.
        [$sql, $bindings, $nextParam, $nextQuery] = self::compilePositional(
            $condition, $params, '__qb', $this->mode, $this->paramIndex, $this->subqueryIndex
        );
        $sql = SqlClauses::conjunct($sql, $this->mode);
        $this->paramIndex = $nextParam;
        $this->subqueryIndex = $nextQuery;
        $this->bind += $bindings;
        return $sql;
    }

    /**
     * @param list<mixed> $params
     * @param 'portable'|'standard'|'mysql'|'sqlite' $mode
     * @return array{string, array<string, mixed>, int, int}
     */
    private static function compilePositional(
        string $sql,
        array $params,
        string $prefix,
        string $mode,
        int $paramIndex = 0,
        int $subqueryIndex = 0
    ): array {
        $bindings = [];
        $out = '';
        $start = 0;
        $i = 0;
        foreach (SqlParameters::queryParameters($sql, $mode) as $offset => $name) {
            if ($sql[$offset] !== '?' || $name !== '') {
                throw new \RuntimeException('Use ? for each positional parameter in Query');
            }
            if (!array_key_exists($i, $params)) {
                throw new \RuntimeException('Not enough bind parameters for SQL fragment');
            }
            $value = $params[$i++];
            $out .= substr($sql, $start, $offset - $start);
            $start = $offset + 1;
            if (!SqlLexer::hasParameterBoundaries($sql, $offset, $start)) {
                throw new \RuntimeException('Separate the positional parameter from adjacent text');
            }
            if ($value instanceof BindableQuery) {
                $nested = QueryInterpolation::embedQuery($value, '__qbs' . $subqueryIndex++ . '_', $bindings, $mode);
                if (str_ends_with($out, '$') && SqlLexer::parameterAtJoin($out, $nested, $mode) !== null) {
                    throw new \RuntimeException('Separate the subquery parameter from adjacent text');
                }
                $out .= $nested;
            } else {
                $key = $prefix . $paramIndex++;
                $bindings[$key] = $value;
                $out .= ':' . $key;
            }
        }
        if ($i !== count($params)) {
            throw new \RuntimeException('Too many bind parameters for SQL fragment');
        }
        return [$start === 0 ? $sql : $out . substr($sql, $start), $bindings, $paramIndex, $subqueryIndex];
    }

    private function assertNotUnion(string $method): void
    {
        if ($this->unionSql !== null) {
            throw new \RuntimeException("Cannot use {$method}() in union mode");
        }
    }
}
