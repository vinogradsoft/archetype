<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

final class QueryNPlusOneDetector
{
    private int $minCount;
    private int $minUniqueBinds;
    private bool $onlySelect;
    private int $maxUniqueBinds;

    /**
     * @var array<string, array{
     *   count:int,
     *   uniqueBinds:int,
     *   binds:array<string,true>,
     *   sql:string,
     *   normalized:string,
     *   kind:string,
     *   connection:string
     * }>
     */
    private array $stats = [];

    public function __construct(
        int $minCount = 5,
        int $minUniqueBinds = 2,
        bool $onlySelect = true,
        int $maxUniqueBinds = 500
    ) {
        $this->minCount = max(1, $minCount);
        $this->minUniqueBinds = max(1, $minUniqueBinds);
        $this->onlySelect = $onlySelect;
        $this->maxUniqueBinds = max(1, $maxUniqueBinds);
    }

    /** @param array<array-key, mixed>|null $bindValues */
    public function record(string $kind, string $sql, ?array $bindValues, string $connection): void
    {
        if ($this->onlySelect && $kind !== 'select') {
            return;
        }

        $normalized = $this->normalizeSql($sql);
        $signature = $connection . '|' . $kind . '|' . $normalized;

        if (!isset($this->stats[$signature])) {
            $this->stats[$signature] = [
                'count' => 0,
                'uniqueBinds' => 0,
                'binds' => [],
                'sql' => $sql,
                'normalized' => $normalized,
                'kind' => $kind,
                'connection' => $connection,
            ];
        }

        $stat =& $this->stats[$signature];
        $stat['count']++;

        $bindKey = $this->bindKey($bindValues);
        if ($bindKey === null) {
            return;
        }

        if ($stat['uniqueBinds'] >= $this->maxUniqueBinds) {
            return;
        }

        if (!isset($stat['binds'][$bindKey])) {
            $stat['binds'][$bindKey] = true;
            $stat['uniqueBinds']++;
        }
    }

    /**
     * @return array{
     *   minCount:int,
     *   minUniqueBinds:int,
     *   suspects: array<int, array{
     *     kind:string,
     *     connection:string,
     *     count:int,
     *     uniqueBinds:int,
     *     sql:string,
     *     normalized:string
     *   }>
     * }
     */
    public function snapshot(): array
    {
        $suspects = [];
        foreach ($this->stats as $stat) {
            if ($stat['count'] < $this->minCount) {
                continue;
            }
            if ($stat['uniqueBinds'] < $this->minUniqueBinds) {
                continue;
            }
            $suspects[] = [
                'kind' => $stat['kind'],
                'connection' => $stat['connection'],
                'count' => $stat['count'],
                'uniqueBinds' => $stat['uniqueBinds'],
                'sql' => $stat['sql'],
                'normalized' => $stat['normalized'],
            ];
        }

        return [
            'minCount' => $this->minCount,
            'minUniqueBinds' => $this->minUniqueBinds,
            'suspects' => $suspects,
        ];
    }

    public function reset(): void
    {
        $this->stats = [];
    }

    private function normalizeSql(string $sql): string
    {
        $normalized = preg_replace("/'[^']*'/", '?', $sql);
        $normalized = preg_replace('/\b\d+\b/', '?', $normalized ?? $sql);
        $normalized = preg_replace('/\s+/', ' ', $normalized ?? $sql);
        return trim($normalized ?? $sql);
    }

    /** @param array<array-key, mixed>|null $bindValues */
    private function bindKey(?array $bindValues): ?string
    {
        if ($bindValues === null) {
            return null;
        }
        if ($bindValues === []) {
            return 'empty';
        }

        $normalized = $this->normalizeBindValues($bindValues);
        $json = json_encode(
            $normalized,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            return null;
        }
        return sha1($json);
    }

    /**
     * @param array<string|int, mixed> $bindValues
     * @return array<string|int, mixed>
     */
    private function normalizeBindValues(array $bindValues): array
    {
        $normalized = [];
        foreach ($bindValues as $key => $value) {
            $normalized[$key] = $this->normalizeBindValue($value);
        }
        if ($this->isAssoc($normalized)) {
            ksort($normalized);
        }
        return $normalized;
    }

    private function normalizeBindValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return ['_arrayCount' => count($value)];
        }
        if (is_object($value)) {
            return ['_object' => $value::class];
        }
        if (is_resource($value)) {
            return ['_resource' => get_resource_type($value)];
        }
        return $value;
    }

    /** @param array<array-key, mixed> $values */
    private function isAssoc(array $values): bool
    {
        $keys = array_keys($values);
        return $keys !== range(0, count($keys) - 1);
    }
}
