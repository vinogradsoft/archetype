# Наблюдаемость (observability)

Минимальный набор инструментов для диагностики: уровни, sampling и метрики.
Все функции опциональны и включаются только если вы их явно задаёте.

## Быстрый старт: QueryLogger

`QueryLogger` — это обёртка над логгером PDO/HTTP с:
- уровнями (`debug`/`warn`)
- sampling
- slow‑threshold
- метриками
- trace hooks (trace_id/span_id/request_id)
- slow-query hook + optional EXPLAIN
- optional `bindRedactor` (в production рекомендуется маскировать bind values)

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
        ?float $ms
    ): void {
        $time = $ms !== null ? sprintf('%.3fms', $ms) : 'n/a';
        error_log("[{$conn}] {$level} {$kind} {$time} {$sql}");
    },
    sampleRate: 0.1,       // 10% запросов
    slowThresholdMs: 50.0, // warn при медленных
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
    'host' => 'localhost',
    'dbname' => 'app',
    'username' => 'user',
    'password' => 'pass',
    'logger' => $logger,
]);
```

## Метрики

```php
$snapshot = $metrics->snapshot();
// ['byKind' => ['select' => ['count' => 10, 'totalMs' => 123.4, 'maxMs' => 30.1]], 'byLevel' => ['debug' => 10]]
```

Можно сбрасывать:
```php
$metrics->reset();
```

## Runtime-метрики: statement cache и retries

`PdoClient` отдает статистику prepared statement cache:

```php
$stats = $pdoClient->statementCacheStats();
// [
//   'enabled' => true,
//   'capacity' => 128,
//   'size' => 42,
//   'hits' => 1000,
//   'misses' => 120,
//   'evictions' => 5,
//   'hitRatio' => 0.892857...
// ]
```

Политика по умолчанию для production: cache включен (`statement_cache_size=128`).
Если его отключить (`statement_cache_size=0`), `diagnostics` покажет рекомендацию включить cache.

`UnitOfWork` отдает статистику retry:

```php
$uow->flush();
$retry = $uow->retryStats();
// ['lastFlushRetries' => 0, 'totalRetries' => 3]
```

Это удобно публиковать в CI/метрики и ставить пороги регрессий.

## Tracing hooks (OpenTelemetry/correlation id)

`QueryLogger` может прокидывать trace-контекст в sink и отдельно вызывать tracing hook.

```php
use Archetype\Diagnostics\QueryLogger;

$logger = new QueryLogger(
    sink: static function (
        string $level,
        string $kind,
        string $sql,
        ?array $bind,
        string $conn,
        ?float $ms,
        array $trace
    ): void {
        $traceId = $trace['trace_id'] ?? 'n/a';
        error_log("[{$traceId}] {$conn} {$level} {$kind} {$sql}");
    },
    traceContextProvider: static fn (): array => [
        'trace_id' => $request->headers->get('x-trace-id'),
        'span_id' => $currentSpanId,
        'request_id' => $request->headers->get('x-request-id'),
    ],
    traceHook: static function (array $event): void {
        // bridge в OpenTelemetry/ваш tracer
        // $event: level/kind/sql/bind/connection/duration_ms/trace
    }
);
```

## Slow query + optional EXPLAIN

`slowThresholdMs` помечает запрос как медленный.  
Дополнительно можно передать:
- `slowQueryHook(array $event)` — обработчик медленного запроса;
- `explainProvider(kind, sql, bind, connection)` — ленивое получение EXPLAIN.

```php
$logger = new QueryLogger(
    sink: $yourSink,
    slowThresholdMs: 50.0,
    slowQueryHook: static function (array $event): void {
        // $event['slow'] = true
        // $event['explain'] или $event['explain_error']
        error_log('SLOW: ' . $event['sql']);
    },
    explainProvider: static function (
        string $kind,
        string $sql,
        ?array $bind,
        string $conn
    ) use ($pdo): array {
        if ($kind !== 'select') {
            return ['skipped' => true];
        }
        $stmt = $pdo->prepare('EXPLAIN ' . $sql);
        foreach (($bind ?? []) as $name => $value) {
            $stmt->bindValue(is_int($name) ? $name + 1 : (':' . ltrim((string)$name, ':')), $value);
        }
        $stmt->execute();
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
);
```

## N+1 detector (debug‑режим)

```php
use Archetype\Diagnostics\QueryNPlusOneDetector;

$nPlusOne = new QueryNPlusOneDetector(
    minCount: 5,       // минимум повторов
    minUniqueBinds: 2, // минимум разных параметров
    onlySelect: true
);

$logger = new QueryLogger(
    sink: $yourLogger,
    metrics: $metrics,
    nPlusOne: $nPlusOne
);

// ... выполняем запросы ...
$report = $nPlusOne->snapshot();
// $report['suspects'] — список потенциальных N+1
```

Детектор группирует запросы по нормализованному SQL (без значений) и считает
количество повторов с разными параметрами. По умолчанию он работает только для `select`.

## Уровни

Сейчас используются:
- `debug` — базовые запросы
- `warn` — запросы медленнее `slowThresholdMs`

Минимальный уровень фильтрации задаётся через `minLevel`.

## Sampling

`sampleRate` в диапазоне `0.0..1.0`.  
При `1.0` логируются все запросы.

## Диагностика

Если нужно находить N+1, включайте batch‑select и логгер с sampling=1.0,
или пишите свой sink, который группирует запросы по `kind/sql`.

Для CI/проверок используйте `bin/archetype diagnostics`:
- `--strict` — остановка на первой ошибке,
- `--json` — машинный отчёт.
Подробнее — `docs/reference/diagnostics_RU.md`.
