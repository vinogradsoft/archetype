# SQL-логирование

PDO-клиенты поддерживают опциональный коллбек логгера. Его можно передать через
`ClientRegistry::registerPdoPg()` / `registerPdoMy()` параметром `logger`.
HTTP-клиенты используют ту же сигнатуру через `ClientRegistry::registerHttp()`.

## Сигнатура логгера
Предпочтительная (с длительностью):
```
function (string $kind, string $sql, ?array $bindValues, string $connectionName, ?float $durationMs): void
```

Обратная совместимость (без duration):
```
function (string $kind, string $sql, ?array $bindValues, string $connectionName): void
```

## Пример
```
$registry->registerPdoPg('default', [
    'host' => 'localhost',
    'dbname' => 'app',
    'username' => 'user',
    'password' => 'pass',
    // Опционально: emulate prepares (быстрее, но другая семантика)
    // 'emulate_prepares' => true,
    // Опционально: RETURNING capability policy (off|auto|on)
    // 'returning_mode' => 'auto',
    // Опционально: строгая проверка capability (ошибка вместо silent-fallback)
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

## Расширенное логирование (уровни, sampling, метрики)

Можно обернуть логгер в `QueryLogger`, чтобы добавить:
- уровни (debug/warn),
- sampling,
- метрики по времени/количеству.
- trace hooks (trace_id/request_id/span_id).
- slow query hook + optional EXPLAIN.
- optional `bindRedactor` для маскирования bind values (рекомендуется для production).
- built-in redactor доступен из коробки: `bindRedactor: [QueryLogger::class, 'redactBindValues']`.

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

Для быстрого production-профиля можно использовать встроенный redactor:

```php
$logger = QueryLogger::forProduction(
    sink: $yourSink,
    slowThresholdMs: 50.0
);
```

Если нужен fail-fast контракт в bootstrap/CI:

```php
use Archetype\Diagnostics\QueryLoggerPolicy;

QueryLoggerPolicy::assertProductionSafe($logger, 'db-main');
```

`QueryLoggerPolicy` принимает только `QueryLogger` instance или exact array-callable формы `[$queryLogger, '__invoke']`.
Любые другие callables (включая другие методы объекта) считаются policy violation.
`context` в `assertProductionSafe($logger, $context)` должен быть canonical one-line printable label
(non-empty, без leading/trailing whitespace, без control chars, длина <= 128), иначе guard завершится fail-fast.

Если sink принимает 7-й аргумент, `QueryLogger` передаст туда trace-контекст:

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

Для медленных запросов можно включить отдельный hook:

```php
$logger = new QueryLogger(
    sink: $yourSink,
    slowThresholdMs: 50.0,
    slowQueryHook: static function (array $event): void {
        // $event['slow'] = true
        // $event['explain'] или $event['explain_error']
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

Подробности: `docs/observability_RU.md`.
