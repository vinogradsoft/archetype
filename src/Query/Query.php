<?php
declare(strict_types=1);

namespace Archetype\Query;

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
    /** @var list<array{type: string, query: BindableQuery}> */
    private array $unionParts = [];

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
        if ($params === []) {
            return new RawExpression($sql);
        }

        $bind = [];
        $i = 0;
        $replaced = (string)preg_replace_callback('/\?/', function () use ($params, &$i, &$bind): string {
            if (!array_key_exists($i, $params)) {
                throw new \RuntimeException('Not enough bind parameters for raw expression');
            }
            $key = '__qbr' . $i;
            $bind[$key] = $params[$i];
            $i++;
            return ':' . $key;
        }, $sql);

        return new RawExpression($replaced, $bind);
    }

    /**
     * @throws \RuntimeException if fewer than 2 parts provided
     */
    public static function union(BindableQuery ...$parts): self
    {
        if (\count($parts) < 2) {
            throw new \RuntimeException('UNION requires at least 2 queries');
        }

        $q = new self();
        foreach ($parts as $part) {
            $q->unionParts[] = ['type' => 'UNION', 'query' => $part];
        }
        return $q;
    }

    /**
     * @throws \RuntimeException if fewer than 2 parts provided
     */
    public static function unionAll(BindableQuery ...$parts): self
    {
        if (\count($parts) < 2) {
            throw new \RuntimeException('UNION ALL requires at least 2 queries');
        }

        $q = new self();
        foreach ($parts as $part) {
            $q->unionParts[] = ['type' => 'UNION ALL', 'query' => $part];
        }
        return $q;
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
        $this->limit = $limit;
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offset = $offset;
        return $this;
    }

    public function __toString(): string
    {
        if ($this->unionParts !== []) {
            return $this->buildUnionSql();
        }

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

    /** @return array<string, mixed> */
    public function getBindParams(): array
    {
        if ($this->unionParts !== []) {
            return $this->buildUnionBind();
        }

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
        $original = $this->limit;
        $this->limit = 1;
        $rows = $this->fetchAll($client);
        $this->limit = $original;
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
        if ($params === []) {
            return $condition;
        }

        $i = 0;
        return (string)preg_replace_callback('/\?/', function () use ($params, &$i): string {
            if (!array_key_exists($i, $params)) {
                throw new \RuntimeException('Not enough bind parameters for query condition');
            }

            $value = $params[$i];

            if ($value instanceof BindableQuery) {
                $subSql = (string)$value;
                $subBind = $value->getBindParams();
                $prefix = '__qbs' . $this->subqueryIndex++ . '_';
                foreach ($subBind as $k => $v) {
                    $newKey = $prefix . $k;
                    $subSql = self::remapBindKey($subSql, $k, $newKey);
                    $this->bind[$newKey] = $v;
                }
                $i++;
                return $subSql;
            }

            $key = '__qb' . $this->paramIndex;
            $this->bind[$key] = $value;
            $this->paramIndex++;
            $i++;
            return ':' . $key;
        }, $condition);
    }

    private static function remapBindKey(string $sql, string $old, string $new): string
    {
        return (string)preg_replace('/:' . preg_quote($old, '/') . '(?![a-zA-Z0-9_])/', ':' . $new, $sql);
    }

    private function assertNotUnion(string $method): void
    {
        if ($this->unionParts !== []) {
            throw new \RuntimeException("Cannot use {$method}() in union mode");
        }
    }

    private function buildUnionSql(): string
    {
        $parts = [];
        $type = 'UNION';
        foreach ($this->unionParts as $i => $entry) {
            $type = $entry['type'];
            $subSql = (string)$entry['query'];
            $subBind = $entry['query']->getBindParams();
            $prefix = '__qbu' . $i . '_';
            foreach ($subBind as $k => $v) {
                $subSql = self::remapBindKey($subSql, $k, $prefix . $k);
            }
            $parts[] = '(' . $subSql . ')';
        }

        $sql = implode(' ' . $type . ' ', $parts);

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

    /** @return array<string, mixed> */
    private function buildUnionBind(): array
    {
        $bind = [];
        foreach ($this->unionParts as $i => $entry) {
            $subBind = $entry['query']->getBindParams();
            $prefix = '__qbu' . $i . '_';
            foreach ($subBind as $k => $v) {
                $bind[$prefix . $k] = $v;
            }
        }

        if ($this->limit !== null) {
            $bind['__qbL'] = $this->limit;
        }

        if ($this->offset !== null) {
            $bind['__qbO'] = $this->offset;
        }

        return $bind;
    }
}
