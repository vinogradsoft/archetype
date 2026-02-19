<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

final class QueryMetrics
{
    /** @var array<string,int> */
    private array $countByKind = [];
    /** @var array<string,int> */
    private array $countByLevel = [];
    /** @var array<string,float> */
    private array $totalMsByKind = [];
    /** @var array<string,float> */
    private array $maxMsByKind = [];

    public function record(string $kind, ?float $durationMs, int $level): void
    {
        $this->countByKind[$kind] = ($this->countByKind[$kind] ?? 0) + 1;
        $levelName = LogLevel::name($level);
        $this->countByLevel[$levelName] = ($this->countByLevel[$levelName] ?? 0) + 1;
        if ($durationMs === null) {
            return;
        }
        $this->totalMsByKind[$kind] = ($this->totalMsByKind[$kind] ?? 0.0) + $durationMs;
        $currentMax = $this->maxMsByKind[$kind] ?? 0.0;
        if ($durationMs > $currentMax) {
            $this->maxMsByKind[$kind] = $durationMs;
        }
    }

    /**
     * @return array{
     *   byKind: array<string, array{count:int,totalMs:float,maxMs:float}>,
     *   byLevel: array<string,int>
     * }
     */
    public function snapshot(): array
    {
        $byKind = [];
        foreach ($this->countByKind as $kind => $count) {
            $byKind[$kind] = [
                'count' => $count,
                'totalMs' => $this->totalMsByKind[$kind] ?? 0.0,
                'maxMs' => $this->maxMsByKind[$kind] ?? 0.0,
            ];
        }
        return [
            'byKind' => $byKind,
            'byLevel' => $this->countByLevel,
        ];
    }

    public function reset(): void
    {
        $this->countByKind = [];
        $this->countByLevel = [];
        $this->totalMsByKind = [];
        $this->maxMsByKind = [];
    }
}
