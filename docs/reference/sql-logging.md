# SQL logging

PDO clients support an optional logger callback. You can pass it via
`ClientRegistry::registerPdoPg()` / `registerPdoMy()` using the `logger` param.
HTTP clients use the same logger signature via `ClientRegistry::registerHttp()`.

## Logger signature
Preferred (duration provided):
```
function (string $kind, string $sql, ?array $bindValues, string $connectionName, ?float $durationMs): void
```

Backward-compatible (no duration):
```
function (string $kind, string $sql, ?array $bindValues, string $connectionName): void
```

## Example
```
$registry->registerPdoPg('default', [
    'host' => 'localhost',
    'dbname' => 'app',
    'username' => 'user',
    'password' => 'pass',
    // Optional: emulate prepares (faster, different semantics)
    // 'emulate_prepares' => true,
    // Optional: RETURNING capability policy (off|auto|on)
    // 'returning_mode' => 'auto',
    // Optional: strict capability detection (fail fast instead of fallback)
    // 'strict_capabilities' => true,
    'logger' => static function (
        string $kind,
        string $sql,
        ?array $bind,
        string $conn,
        ?float $durationMs
    ): void {
        $time = $durationMs !== null ? sprintf('%.3fms', $durationMs) : 'n/a';
        error_log("[{$conn}] {$kind} {$time} {$sql} " . json_encode($bind));
    },
]);
```

## Advanced logging (levels, sampling, metrics)

Wrap your logger with `QueryLogger` to add:
- levels (debug/warn),
- sampling,
- timing metrics.
- trace hooks (trace_id/request_id/span_id).
- slow query hook + optional EXPLAIN.
- optional `bindRedactor` to mask bind values (recommended for production).
- built-in redactor is available out of the box:
  `bindRedactor: [QueryLogger::class, 'redactBindValues']`.

```php
use Archetype\Diagnostics\QueryLogger;
use Archetype\Diagnostics\QueryMetrics;

$metrics = new QueryMetrics();
$logger = new QueryLogger(
    sink: static function (
        string $level,
        string $kind,
        string $sql,
        ?array $bind,
        string $conn,
        ?float $durationMs
    ): void {
        $time = $durationMs !== null ? sprintf('%.3fms', $durationMs) : 'n/a';
        error_log("[{$conn}] {$level} {$kind} {$time} {$sql}");
    },
    sampleRate: 0.1,
    slowThresholdMs: 50.0,
    minLevel: 'debug',
    metrics: $metrics,
    bindRedactor: static function (?array $bind): ?array {
        if ($bind === null) {
            return null;
        }
        $out = [];
        foreach ($bind as $k => $v) {
            $out[$k] = '<redacted>';
        }
        return $out;
    }
);

$registry->registerPdoPg('default', [
    // ...
    'logger' => $logger,
]);
```

For a quick production-safe profile, use the built-in redactor:

```php
$logger = QueryLogger::forProduction(
    sink: $yourSink,
    slowThresholdMs: 50.0
);
```

If you need a fail-fast bootstrap/CI contract:

```php
use Archetype\Diagnostics\QueryLoggerPolicy;

QueryLoggerPolicy::assertProductionSafe($logger, 'db-main');
```

`QueryLoggerPolicy` accepts only a `QueryLogger` instance or the exact array-callable form
`[$queryLogger, '__invoke']`. Any other callable shape is treated as a policy violation.
The `context` argument in `assertProductionSafe($logger, $context)` must be a canonical one-line
printable label (non-empty, no leading/trailing whitespace, no control chars, max length 128), otherwise the guard fails fast.

If your sink accepts a 7th argument, `QueryLogger` passes trace context there:

```php
static function (
    string $level,
    string $kind,
    string $sql,
    ?array $bind,
    string $conn,
    ?float $durationMs,
    array $trace
): void {
    $traceId = $trace['trace_id'] ?? 'n/a';
    error_log("[{$traceId}] {$conn} {$level} {$kind} {$sql}");
}
```

You can also enable a dedicated slow-query hook:

```php
$logger = new QueryLogger(
    sink: $yourSink,
    slowThresholdMs: 50.0,
    slowQueryHook: static function (array $event): void {
        // $event['slow'] = true
        // $event['explain'] or $event['explain_error']
    },
    explainProvider: static function (
        string $kind,
        string $sql,
        ?array $bind,
        string $conn
    ): array {
        return ['todo' => 'EXPLAIN output'];
    }
);
```
