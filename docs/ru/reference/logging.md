# SQL-логирование и метрики

Логирование запросов, метрики, tracing-хуки и policy-проверка безопасного production-конфига.

## Базовый logger в PDO-клиенте

`registerPdoPg/registerPdoMy` принимают `logger` callable.

```php
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
    'logger' => function (
        string $kind,
        string $sql,
        ?array $bind,
        string $connection,
        ?float $durationMs
    ): void {
        // ...
    },
]);
```

`PdoClient` и `HttpClient` определяют сигнатуру при установке логгера.
Обработчик с четырьмя параметрами получает `kind, sql, bind, connection`.
Обработчик с пятым параметром или переменным числом аргументов дополнительно
получает длительность в миллисекундах. Поддерживаются замыкания, вызываемые
объекты, методы и строки вида `Класс::метод`.

Клиент передаёт исходные SQL и параметры текущего вызова, в том числе при
попадании в кеш выражений. У `PdoClient::selectStream()` запись появляется при
закрытии курсора, а длительность включает время обхода потока. Событие получает
обработчик, установленный на момент закрытия. Если при открытии курсора
логгер был включён, замена обработчика сохраняет время начала запроса.
Если логгер впервые подключили во время обхода, длительность равна `null`.
Вызов `setLogger(null)` отключает логирование, в том числе для открытых курсоров.

Ошибки обработчика логов в `PdoClient` и `HttpClient` не меняют результат SQL или HTTP и не скрывают исходное исключение. Запрос, выполненный самим обработчиком через тот же клиент, не запускает его повторно. Отслеживайте доступность приёмника логов отдельно. Для контроля выполнения операции используйте транзакцию и её обработчики завершения.

Обработчик SQL должен оставить исходную транзакцию и её точку сохранения открытыми.
Если он закрыл уровень или заменил его другим на той же глубине, `PdoClient`
выбросит `LogicException` перед возвратом успешного результата. Для потока эта
проверка выполняется при завершении полного обхода. Обработчик может открыть
и закрыть собственную точку сохранения. При ошибке самого SQL сохраняется
исходное исключение базы данных.

Исключения `L2CacheLogger` не меняют результат операции с кешем. При записи и удалении ключа в режиме `read_write` кеш уведомляет логгер после снятия блокировки.

## QueryLogger

`QueryLogger` — обёртка поверх sink с уровнями, sampling, метриками и хуками.

```php
use Archetype\Diagnostics\QueryLogger;
use Archetype\Diagnostics\QueryMetrics;

$metrics = new QueryMetrics();

$logger = new QueryLogger(
    sink: function (
        string $level,
        string $kind,
        string $sql,
        ?array $bind,
        string $conn,
        ?float $ms
    ): void {
        // ...
    },
    sampleRate: 0.1,
    slowThresholdMs: 50.0,
    minLevel: 'debug',
    metrics: $metrics,
);
```

### Сигнатуры sink

`QueryLogger` может вызывать sink в нескольких вариантах (или вы можете сделать sink variadic):
- 5 аргументов: `kind, sql, bind, connection, durationMs` (без `level`);
- 6 аргументов: `level, kind, sql, bind, connection, durationMs`;
- 7 аргументов: `level, kind, sql, bind, connection, durationMs, trace` (если trace context включен).

Важно: если вы используете `QueryLogger`, его sink должен принимать хотя бы 5 аргументов (или быть variadic).

### Конструктор (ключевые параметры)

| Параметр | Тип | Описание |
|----------|-----|----------|
| `sink` | `callable` | Целевой логгер |
| `sampleRate` | `float` | Диапазон `0.0..1.0` |
| `slowThresholdMs` | `?float` | Порог slow-query |
| `minLevel` | `int|string` | `debug/info/warn/error` |
| `metrics` | `?QueryMetrics` | Сбор метрик |
| `nPlusOne` | `?QueryNPlusOneDetector` | N+1 детектор |
| `traceContextProvider` | `?callable` | Возвращает trace context (`array|null`) |
| `traceHook` | `?callable` | Хук по лог-событию |
| `slowQueryHook` | `?callable` | Хук только для slow-query |
| `explainProvider` | `?callable` | Источник EXPLAIN payload для slow-query |
| `bindRedactor` | `?callable` | Маскирование bind before logging |

### Уровни

Сейчас QueryLogger вычисляет уровень так:
- `warn` — если `durationMs >= slowThresholdMs`;
- `debug` — иначе.

`minLevel` фильтрует события после вычисления уровня.

## Tracing и slow-query hooks

### Trace context + traceHook

```php
$logger = new QueryLogger(
    sink: $sink,
    traceContextProvider: static fn (): array => [
        'trace_id' => '...',
        'span_id' => '...',
        'request_id' => '...',
    ],
    traceHook: static function (array $event): void {
        // event: level, kind, sql, bind, connection, duration_ms, trace?
    }
);
```

Особенности:
- `traceHook` вызывается только если событие прошло `minLevel` и `sampleRate`.
- Если sink умеет принимать 7 аргументов (или variadic), в него передаётся `trace` седьмым аргументом.

### Slow-query hook + explainProvider

```php
$logger = new QueryLogger(
    sink: $sink,
    slowThresholdMs: 50.0,
    explainProvider: static function (string $kind, string $sql, ?array $bind, string $conn): array {
        return ['plan' => '...'];
    },
    slowQueryHook: static function (array $event): void {
        // event['slow'] = true
        // event['slow_threshold_ms'] = ...
        // event['explain'] | event['explain_error']
    }
);
```

Особенности:
- `slowQueryHook` вызывается до sampling-фильтра (даже при `sampleRate=0`).
- Исключение в `explainProvider` не ломает поток: в событие пишется `explain_error`.

## Bind redaction

`bindRedactor` применяется к bind и для sink, и для hook payload.

Встроенный redactor:

```php
use Archetype\Diagnostics\QueryLogger;

$logger = new QueryLogger(
    sink: $sink,
    bindRedactor: [QueryLogger::class, 'redactBindValues']
);
```

`QueryLogger::forProduction(...)` включает встроенный redaction по умолчанию:

```php
$logger = QueryLogger::forProduction($sink);
```

> **Важно.** `explainProvider` получает исходные bind-значения. Если explain payload логируется, маскируйте его отдельно.

## QueryMetrics

```php
$metrics = new QueryMetrics();
$snapshot = $metrics->snapshot();
$metrics->reset();
```

Формат snapshot:

```php
$snapshot = [
  'byKind' => [
    'select' => ['count' => 42, 'totalMs' => 156.7, 'maxMs' => 30.1],
  ],
  'byLevel' => [
    'debug' => 40,
    'warn' => 2,
  ],
];
```

Метрики собираются независимо от sampling логгера.

## N+1 detector

```php
use Archetype\Diagnostics\QueryNPlusOneDetector;

$n1 = new QueryNPlusOneDetector(
    minCount: 5,
    minUniqueBinds: 2,
    onlySelect: true,
    maxUniqueBinds: 500,
);

$logger = new QueryLogger(sink: $sink, nPlusOne: $n1);
$report = $n1->snapshot();
```

Событие попадает в suspects, если:
- `count >= minCount`
- `uniqueBinds >= minUniqueBinds`

## Production policy

`QueryLoggerPolicy` позволяет проверить, что логгер безопасен для production (включена маскировка bind):

```php
use Archetype\Diagnostics\QueryLoggerPolicy;

QueryLoggerPolicy::assertProductionSafe($logger, 'db-main');
```

Что считается safe:
- `null` logger;
- `QueryLogger` (или `[$queryLogger, '__invoke']`) с включённым bind redaction.

## Как подключить QueryLogger к клиенту

`QueryLogger` реализует `__invoke(...)`, поэтому его можно передать напрямую в `logger`:

```php
use Archetype\Database\ClientRegistry;
use Archetype\Diagnostics\QueryLogger;

$clients = new ClientRegistry();

$sink = static function (
    string $level,
    string $kind,
    string $sql,
    ?array $bind,
    string $connection,
    ?float $durationMs
): void {
    // ...
};

$qlog = QueryLogger::forProduction($sink, slowThresholdMs: 50.0);

$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
    'logger' => $qlog,
]);
```

## См. также

- [Расширенная конфигурация](configuration.md)
- [Безопасность](security.md)
- [Диагностика](diagnostics.md)
- [Главная](../index.md)
