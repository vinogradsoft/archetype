<?php
declare(strict_types=1);

namespace Archetype\Query;

use Archetype\Codegen\Runtime\SqlClauses;
use Archetype\Codegen\Runtime\SqlFragments;
use Archetype\Codegen\Runtime\SqlParameters;
use Archetype\Database\Client;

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

    private function __construct() {}

    public static function select(string $columns = '*'): self
    {
        $q = new self();
        $q->select = $columns;
        return $q;
    }

    /**
     * @param list<mixed> $params
     */
    public static function raw(string $sql, array $params = []): BindableQuery
    {
        [$sql, $bindings] = self::compilePositional($sql, $params, '__qbr');
        return new RawExpression($sql, $bindings);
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
        $query = new self();
        $selects = [];
        foreach (array_values($parts) as $i => $part) {
            $sql = SqlParameters::embedQuery($part, "__qbu{$i}_", $query->bind);
            // Derived tables keep ORDER BY and LIMIT local on all supported drivers.
            $selects[] = "SELECT * FROM ({$sql}) AS __u{$i}";
        }
        $query->unionSql = implode(" {$operator} ", $selects);
        return $query;
    }

    public function from(string $table): self
    {
        $this->assertNotUnion('from');
        $this->from = $table;
        return $this;
    }

    public function join(string $joinClause): self
    {
        $this->assertNotUnion('join');
        $this->joins[] = $joinClause;
        return $this;
    }

    /**
     * @param list<mixed> $params
     */
    public function where(string $condition, array $params = []): self
    {
        $this->assertNotUnion('where');
        $replaced = $this->replacePositional($condition, $params);
        $this->wheres[] = $replaced;
        return $this;
    }

    /**
     * @param list<mixed> $params
     */
    public function having(string $condition, array $params = []): self
    {
        $this->assertNotUnion('having');
        $replaced = $this->replacePositional($condition, $params);
        $this->havings[] = $replaced;
        return $this;
    }

    public function groupBy(string $columns): self
    {
        $this->assertNotUnion('groupBy');
        $this->groupBy[] = $columns;
        return $this;
    }

    public function orderBy(string $columns): self
    {
        $this->orderBy[] = $columns;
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
            $sql .= ' WHERE ' . SqlClauses::joinConditions($this->wheres);
        }

        if ($this->groupBy !== []) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groupBy);
        }

        if ($this->havings !== []) {
            $sql .= ' HAVING ' . SqlClauses::joinConditions($this->havings);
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

    /**
     * @param list<mixed> $params
     */
    private function replacePositional(string $condition, array $params): string
    {
        // Publish counters and values only after the whole condition has compiled.
        [$sql, $bindings, $this->paramIndex, $this->subqueryIndex] = self::compilePositional(
            $condition, $params, '__qb', $this->paramIndex, $this->subqueryIndex
        );
        $this->bind += $bindings;
        return $sql;
    }

    /**
     * @param list<mixed> $params
     * @return array{string, array<string, mixed>, int, int}
     */
    private static function compilePositional(
        string $sql,
        array $params,
        string $prefix,
        int $paramIndex = 0,
        int $subqueryIndex = 0
    ): array {
        $bindings = [];
        $i = 0;
        $replace = static function () use ($params, $prefix, &$i, &$bindings, &$paramIndex, &$subqueryIndex): string {
            if (!array_key_exists($i, $params)) {
                throw new \RuntimeException('Not enough bind parameters for SQL fragment');
            }
            $value = $params[$i++];
            if ($value instanceof BindableQuery) {
                return SqlParameters::embedQuery($value, '__qbs' . $subqueryIndex++ . '_', $bindings);
            }
            $key = $prefix . $paramIndex++;
            $bindings[$key] = $value;
            return ':' . $key;
        };
        if (str_contains($sql, '?')) {
            // PDO uses ?? for a literal question mark, e.g. a PostgreSQL JSON operator.
            $sql = SqlFragments::mapSqlCode($sql, static fn(string $part): string =>
                preg_replace_callback('/\?\?(*SKIP)(*F)|\?/', $replace, $part)
                    ?? throw new \RuntimeException('Cannot parse query parameters: ' . preg_last_error_msg())
            );
        }
        if ($i !== count($params)) {
            throw new \RuntimeException('Too many bind parameters for SQL fragment');
        }
        return [$sql, $bindings, $paramIndex, $subqueryIndex];
    }

    private function assertNotUnion(string $method): void
    {
        if ($this->unionSql !== null) {
            throw new \RuntimeException("Cannot use {$method}() in union mode");
        }
    }
}
