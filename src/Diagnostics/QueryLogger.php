<?php
declare(strict_types=1);

namespace Archetype\Diagnostics;

final class QueryLogger
{
    private const string REDACTED_PLACEHOLDER = '<redacted>';
    private const int DEFAULT_BIND_REDACTION_MAX_DEPTH = 6;
    /** @var list<string> */
    private const array DEFAULT_SENSITIVE_BIND_KEY_TOKENS = [
        'password',
        'passwd',
        'pwd',
        'secret',
        'token',
        'clientsecret',
        'accesstoken',
        'refreshtoken',
        'idtoken',
        'apikey',
        'authorization',
        'bearer',
    ];

    /** @var callable */
    private $sink;
    private ?int $sinkParamCount = null;
    private bool $sinkVariadic = false;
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
        $this->sink = $sink;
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

        $ref = $this->resolveLoggerReflection($sink);
        $this->sinkParamCount = $ref->getNumberOfParameters();
        $this->sinkVariadic = $ref->isVariadic();
    }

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
            bindRedactor: $bindRedactor ?? [self::class, 'redactBindValues']
        );
    }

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

        if ($traceContext !== [] && ($this->sinkVariadic || ($this->sinkParamCount !== null && $this->sinkParamCount >= 7))) {
            ($this->sink)(LogLevel::name($level), $kind, $sql, $bindForLog, $connection, $durationMs, $traceContext);
            return;
        }
        if ($this->sinkVariadic || ($this->sinkParamCount !== null && $this->sinkParamCount >= 6)) {
            ($this->sink)(LogLevel::name($level), $kind, $sql, $bindForLog, $connection, $durationMs);
            return;
        }
        ($this->sink)($kind, $sql, $bindForLog, $connection, $durationMs);
    }

    /**
     * Best-effort bind value redaction for production logging pipelines.
     * Can be passed directly into QueryLogger constructor:
     * bindRedactor: [QueryLogger::class, 'redactBindValues'].
     *
     * @param array<int|string,mixed>|null $bindValues
     * @return array<int|string,mixed>|null
     */
    public static function redactBindValues(?array $bindValues): ?array
    {
        if ($bindValues === null) {
            return null;
        }

        return self::redactBindArray($bindValues, 0, self::DEFAULT_BIND_REDACTION_MAX_DEPTH);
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
        return mt_rand() / mt_getrandmax() <= $this->sampleRate;
    }

    /**
     * @param array<int|string,mixed> $values
     * @return array<int|string,mixed>
     */
    private static function redactBindArray(array $values, int $depth, int $maxDepth): array
    {
        if ($depth >= $maxDepth) {
            return $values;
        }

        $out = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && self::isSensitiveBindKey($key)) {
                $out[$key] = self::REDACTED_PLACEHOLDER;
                continue;
            }

            if (is_array($value)) {
                $out[$key] = self::redactBindArray($value, $depth + 1, $maxDepth);
                continue;
            }

            $out[$key] = $value;
        }

        return $out;
    }

    private static function isSensitiveBindKey(string $key): bool
    {
        $normalized = preg_replace('/[^a-z0-9]/i', '', strtolower($key));
        if (!is_string($normalized) || $normalized === '') {
            return false;
        }

        foreach (self::DEFAULT_SENSITIVE_BIND_KEY_TOKENS as $token) {
            if ($normalized === $token || str_ends_with($normalized, $token)) {
                return true;
            }
        }

        return false;
    }

    private function resolveLoggerReflection(callable $logger): \ReflectionFunctionAbstract
    {
        if ($logger instanceof \Closure) {
            return new \ReflectionFunction($logger);
        }
        if (is_string($logger)) {
            if (str_contains($logger, '::')) {
                return new \ReflectionMethod($logger);
            }
            return new \ReflectionFunction($logger);
        }
        if (is_array($logger)) {
            return new \ReflectionMethod($logger[0], $logger[1]);
        }
        return new \ReflectionMethod($logger, '__invoke');
    }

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
                $event['explain_error'] = $e->getMessage();
            }
        }

        if ($this->slowQueryHook !== null) {
            ($this->slowQueryHook)($event);
        }
    }
}
