<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class XmlMergeResult
{
    /**
     * @param list<string> $inputPaths
     * @param list<string> $files
     * @param list<string> $mapperKeys
     * @param list<string> $writtenFiles
     * @param list<array<string,string>> $conflicts
     * @param list<array<string,string|null>> $origins
     */
    public function __construct(
        public readonly array $inputPaths,
        public readonly array $files,
        public readonly array $mapperKeys,
        public readonly array $writtenFiles,
        public readonly array $conflicts,
        public readonly array $origins,
        public readonly ?string $outDir = null,
        public readonly ?string $reportOut = null,
    ) {
    }

    public function hasConflicts(): bool
    {
        return $this->conflicts !== [];
    }

    /**
     * @return array<string,mixed>
     */
    public function toReportArray(): array
    {
        return [
            'input' => [
                'paths' => $this->inputPaths,
                'files' => $this->files,
                'count' => count($this->files),
            ],
            'merged' => [
                'mappers' => $this->mapperKeys,
                'count' => count($this->mapperKeys),
                'writtenFiles' => $this->writtenFiles,
                'outDir' => $this->outDir,
            ],
            'conflicts' => $this->conflicts,
            'origins' => $this->origins,
            'reportOut' => $this->reportOut,
            'status' => $this->hasConflicts() ? 'conflict' : 'ok',
        ];
    }
}

