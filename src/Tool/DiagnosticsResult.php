<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class DiagnosticsResult
{
    /**
     * @param list<string> $inputPaths
     * @param list<string> $files
     * @param list<string> $parseErrors
     * @param list<string> $sqlWarnings
     * @param list<string> $sqlErrors
     * @param list<string> $schemaWarnings
     * @param list<string> $schemaErrors
     * @param array<string,mixed> $runtimeMetrics
     */
    public function __construct(
        public readonly array $inputPaths,
        public readonly array $files,
        public readonly ?string $profile,
        public readonly ?string $fetchProfile,
        public readonly int $parsedCount,
        public readonly array $parseErrors,
        public readonly bool $sqlSkipped,
        public readonly ?string $sqlSkipReason,
        public readonly array $sqlWarnings,
        public readonly array $sqlErrors,
        public readonly bool $schemaSkipped,
        public readonly ?string $schemaSkipReason,
        public readonly array $schemaWarnings,
        public readonly array $schemaErrors,
        public readonly bool $noSqlRequested,
        public readonly bool $schemaRequested,
        public readonly bool $strict,
        public readonly bool $strictStopped,
        public readonly array $runtimeMetrics = [],
        public readonly ?string $dialect = null,
    ) {
    }

    public function hasErrors(): bool
    {
        return $this->parseErrors !== [] || $this->sqlErrors !== [] || $this->schemaErrors !== [];
    }

    public function exitCode(): int
    {
        return $this->hasErrors() ? 2 : 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toReportArray(): array
    {
        return [
            'input' => [
                'paths' => $this->inputPaths,
                'files' => $this->files,
                'count' => count($this->files),
            ],
            'profile' => $this->profile,
            'fetchProfile' => $this->fetchProfile,
            ...($this->dialect === null ? [] : ['dialect' => $this->dialect]),
            'parse' => [
                'parsed' => $this->parsedCount,
                'errors' => $this->parseErrors,
            ],
            'sql' => [
                'skipped' => $this->sqlSkipped,
                'warnings' => $this->sqlWarnings,
                'errors' => $this->sqlErrors,
            ],
            'schema' => [
                'skipped' => $this->schemaSkipped,
                'warnings' => $this->schemaWarnings,
                'errors' => $this->schemaErrors,
            ],
            'strict' => $this->strict,
            'strictStopped' => $this->strictStopped,
            'runtime' => $this->runtimeMetrics,
            'status' => $this->hasErrors() ? 'error' : 'ok',
        ];
    }
}
