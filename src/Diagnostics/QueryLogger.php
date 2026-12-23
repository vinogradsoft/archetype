<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

final class QueryLogger
{
    private readonly \Closure $sink;
    private readonly int $sinkParamCount;
    private readonly bool $sinkVariadic;
    private float $sampleRate;
    private ?float $slowThresholdMs;
    private int $minLevel;
    private ?QueryMetrics $metrics;
    private ?QueryNPlusOneDetector $nPlusOne;
    /** @var callable|null */
    private $traceContextProvider;
    /** @var callable|null */
    private $traceHook;
    /** @var callable|null */
    private $slowQueryHook;
    /** @var callable|null */
    private $explainProvider;
    /** @var callable|null */
    private $bindRedactor;

    public function __construct(
        callable $sink,
        float $sampleRate = 1.0,
        ?float $slowThresholdMs = null,
        int|string $minLevel = LogLevel::DEBUG,
        ?QueryMetrics $metrics = null,
        ?QueryNPlusOneDetector $nPlusOne = null,
        ?callable $traceContextProvider = null,
        ?callable $traceHook = null,
        ?callable $slowQueryHook = null,
        ?callable $explainProvider = null,
        ?callable $bindRedactor = null
    ) {
        $this->sink = $sink(...);
        $this->sampleRate = max(0.0, min(1.0, $sampleRate));
        $this->slowThresholdMs = $slowThresholdMs;
        $this->minLevel = LogLevel::normalize($minLevel);
        $this->metrics = $metrics;
        $this->nPlusOne = $nPlusOne;
        $this->traceContextProvider = $traceContextProvider;
        $this->traceHook = $traceHook;
        $this->slowQueryHook = $slowQueryHook;
        $this->explainProvider = $explainProvider;
        $this->bindRedactor = $bindRedactor;

        $ref = new \ReflectionFunction($this->sink);
        $this->sinkParamCount = $ref->getNumberOfParameters();
        $this->sinkVariadic = $ref->isVariadic();
    }

    /**
     * Omit bindings from the sink and both hooks unless the application supplies
     * its own projection. SQL, trace context and EXPLAIN output pass through.
     */
    public static function forProduction(
        callable $sink,
        ?float $slowThresholdMs = null,
        int|string $minLevel = LogLevel::INFO,
        ?QueryMetrics $metrics = null,
        ?QueryNPlusOneDetector $nPlusOne = null,
        ?callable $traceContextProvider = null,
        ?callable $traceHook = null,
        ?callable $slowQueryHook = null,
        ?callable $explainProvider = null,
        ?callable $bindRedactor = null,
        float $sampleRate = 1.0
    ): self {
        return new self(
            sink: $sink,
            sampleRate: $sampleRate,
            slowThresholdMs: $slowThresholdMs,
            minLevel: $minLevel,
            metrics: $metrics,
            nPlusOne: $nPlusOne,
            traceContextProvider: $traceContextProvider,
            traceHook: $traceHook,
            slowQueryHook: $slowQueryHook,
            explainProvider: $explainProvider,
            // Final names cannot identify the sources of positional, loop or renamed values.
            bindRedactor: $bindRedactor ?? static fn(?array $values): null => null,
        );
    }

    /** @param array<array-key, mixed>|null $bindValues */
    public function __invoke(
        string $kind,
        string $sql,
        ?array $bindValues,
        string $connection,
        ?float $durationMs = null
    ): void {
        $this->nPlusOne?->record($kind, $sql, $bindValues, $connection);

        $level = $this->computeLevel($durationMs);
        $this->metrics?->record($kind, $durationMs, $level);

        $bindForLog = $bindValues;
        if ($this->bindRedactor !== null) {
            $bindForLog = ($this->bindRedactor)($bindValues);
            if ($bindForLog !== null && !is_array($bindForLog)) {
                throw new \RuntimeException('Bind redactor must return array or null.');
            }
        }

        $traceContext = $this->resolveTraceContext();
        $event = [
            'level' => LogLevel::name($level),
            'kind' => $kind,
            'sql' => $sql,
            'bind' => $bindForLog,
            'connection' => $connection,
            'duration_ms' => $durationMs,
        ];
        if ($traceContext !== []) {
            $event['trace'] = $traceContext;
        }
        $this->handleSlowQuery($event, $kind, $sql, $bindValues, $connection, $durationMs);

        if (!LogLevel::allows($level, $this->minLevel)) {
            return;
        }
        if (!$this->passesSampling()) {
            return;
        }
        if ($this->traceHook !== null) {
            ($this->traceHook)($event);
        }

        if ($traceContext !== [] && ($this->sinkVariadic || $this->sinkParamCount >= 7)) {
            ($this->sink)(LogLevel::name($level), $kind, $sql, $bindForLog, $connection, $durationMs, $traceContext);
            return;
        }
        if ($this->sinkVariadic || $this->sinkParamCount >= 6) {
            ($this->sink)(LogLevel::name($level), $kind, $sql, $bindForLog, $connection, $durationMs);
            return;
        }
        ($this->sink)($kind, $sql, $bindForLog, $connection, $durationMs);
    }

    public function isBindRedactionEnabled(): bool
    {
        return $this->bindRedactor !== null;
    }

    private function computeLevel(?float $durationMs): int
    {
        if ($this->slowThresholdMs !== null && $durationMs !== null && $durationMs >= $this->slowThresholdMs) {
            return LogLevel::WARN;
        }
        return LogLevel::DEBUG;
    }

    private function isSlowQuery(?float $durationMs): bool
    {
        return $this->slowThresholdMs !== null
            && $durationMs !== null
            && $durationMs >= $this->slowThresholdMs;
    }

    private function passesSampling(): bool
    {
        if ($this->sampleRate >= 1.0) {
            return true;
        }
        return $this->sampleRate > 0.0 && random_int(1, PHP_INT_MAX) <= $this->sampleRate * PHP_INT_MAX;
    }

    /** @return array<string, mixed> */
    private function resolveTraceContext(): array
    {
        if ($this->traceContextProvider === null) {
            return [];
        }
        $ctx = ($this->traceContextProvider)();
        if ($ctx === null) {
            return [];
        }
        if (!is_array($ctx)) {
            throw new \RuntimeException('Trace context provider must return array or null.');
        }
        return $ctx;
    }

    /**
     * @param array<string, mixed> $event
     * @param array<array-key, mixed>|null $bindValues
     */
    private function handleSlowQuery(
        array &$event,
        string $kind,
        string $sql,
        ?array $bindValues,
        string $connection,
        ?float $durationMs
    ): void {
        if (!$this->isSlowQuery($durationMs)) {
            return;
        }

        $event['slow'] = true;
        $event['slow_threshold_ms'] = $this->slowThresholdMs;

        if ($this->explainProvider !== null) {
            try {
                $event['explain'] = ($this->explainProvider)($kind, $sql, $bindValues, $connection);
            } catch (\Throwable $e) {
                // A provider may quote the original parameters in its exception.
                $event['explain_error'] = $this->bindRedactor === null ? $e->getMessage() : 'EXPLAIN failed';
            }
        }

        if ($this->slowQueryHook !== null) {
            ($this->slowQueryHook)($event);
        }
    }
}
