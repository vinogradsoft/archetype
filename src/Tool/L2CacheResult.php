<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class L2CacheResult
{
    /**
     * @param list<string> $availableCaches
     * @param list<string> $selectedCaches
     * @param list<array{kind:string,target:string}> $actions
     * @param array<string, mixed> $summary
     */
    public function __construct(
        public readonly string $bootstrapPath,
        public readonly array $availableCaches,
        public readonly array $selectedCaches,
        public readonly array $actions,
        public readonly array $summary,
    ) {}

    public function hasActions(): bool
    {
        return $this->actions !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toReportArray(): array
    {
        return [
            'bootstrap' => $this->bootstrapPath,
            'caches' => [
                'available' => $this->availableCaches,
                'selected' => $this->selectedCaches,
            ],
            'actions' => $this->actions,
            'summary' => $this->summary,
            'status' => 'ok',
        ];
    }
}
