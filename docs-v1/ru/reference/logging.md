# 📊 SQL-логирование и метрики

Логирование запросов, сбор метрик, настройка sampling и детектор N+1.

---

## 📋 Содержание

1. [Базовый логгер](#-базовый-логгер)
2. [QueryLogger](#-querylogger)
3. [QueryMetrics](#-querymetrics)
4. [N+1 Detector](#-n1-detector)
5. [Настройка для production](#-настройка-для-production)

---

## 🔧 Базовый логгер

PDO-клиенты принимают опциональный callable-логгер через параметр `logger`:

```php
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
    'logger'   => function (
        string $kind,           // 'select', 'insert', 'update', 'delete'
        string $query,          // SQL-запрос
        ?array $bindValues,     // Привязанные значения
        string $connectionName, // Имя подключения
        ?float $durationMs      // Время выполнения (мс)
    ): void {
        $time = $durationMs !== null ? sprintf('%.3fms', $durationMs) : 'n/a';
        error_log("[{$connectionName}] {$kind} {$time} {$query}");
    },
]);
```

### Сигнатура

Предпочтительная (5 аргументов, с длительностью):

```php
function (string $kind, string $query, ?array $bind, string $conn, ?float $durationMs): void
```

Упрощённая (4 аргумента, обратная совместимость):

```php
function (string $kind, string $query, ?array $bind, string $conn): void
```

---

## 📈 QueryLogger

Обёртка с уровнями, sampling и интеграцией с метриками:

```php
use Archetype\Diagnostics\QueryLogger;
use Archetype\Diagnostics\QueryMetrics;

$metrics = new QueryMetrics();

$logger = new QueryLogger(
    sink: function (
        string $level,      // 'debug' или 'warn'
        string $kind,
        string $sql,
        ?array $bind,
        string $conn,
        ?float $ms
    ): void {
        $time = $ms !== null ? sprintf('%.3fms', $ms) : 'n/a';
        error_log("[{$conn}] {$level} {$kind} {$time} {$sql}");
    },
    sampleRate: 0.1,         // 10% запросов
    slowThresholdMs: 50.0,   // warn при медленных
    minLevel: 'debug',
    metrics: $metrics,
);

$clients->registerPdoPg('default', [
    // ...
    'logger' => $logger,
]);
```

### Параметры QueryLogger

| Параметр | Тип | Описание |
|----------|-----|----------|
| `sink` | callable | Функция-приёмник (6 аргументов: level, kind, sql, bind, conn, ms) |
| `sampleRate` | float | Доля запросов для логирования: `0.0`–`1.0` (по умолчанию `1.0`) |
| `slowThresholdMs` | float | Порог для `warn` уровня (мс) |
| `minLevel` | string | Минимальный уровень: `debug` или `warn` |
| `metrics` | QueryMetrics | Объект метрик (опционально) |
| `nPlusOne` | QueryNPlusOneDetector | Детектор N+1 (опционально) |

### Уровни

| Уровень | Когда |
|---------|-------|
| `debug` | Обычные запросы |
| `warn` | Запросы медленнее `slowThresholdMs` |

### Sampling

`sampleRate` в диапазоне `0.0..1.0`:
- `1.0` — логируются все запросы
- `0.1` — примерно 10% запросов
- `0.0` — ничего не логируется

> 💡 Метрики собираются **всегда**, независимо от sampleRate.

---

## 📉 QueryMetrics

Сбор статистики по запросам:

```php
$metrics = new QueryMetrics();

// ... выполняем запросы ...

$snapshot = $metrics->snapshot();
```

### Формат snapshot

```php
[
    'byKind' => [
        'select' => ['count' => 42, 'totalMs' => 156.7, 'maxMs' => 30.1],
        'insert' => ['count' => 5,  'totalMs' => 12.3,  'maxMs' => 5.2],
        'update' => ['count' => 3,  'totalMs' => 8.1,   'maxMs' => 4.0],
        'delete' => ['count' => 1,  'totalMs' => 2.5,   'maxMs' => 2.5],
    ],
    'byLevel' => [
        'debug' => 49,
        'warn'  => 2,
    ],
]
```

### Сброс метрик

```php
$metrics->reset();
```

> 💡 Удобно сбрасывать между запросами в HTTP-приложении.

---

## 🔎 N+1 Detector

Детектор повторяющихся запросов с разными параметрами:

```php
use Archetype\Diagnostics\QueryNPlusOneDetector;

$nPlusOne = new QueryNPlusOneDetector(
    minCount: 5,        // Минимум повторов для подозрения
    minUniqueBinds: 2,  // Минимум разных наборов параметров
    onlySelect: true,   // Только SELECT запросы
);

$logger = new QueryLogger(
    sink: $yourSink,
    metrics: $metrics,
    nPlusOne: $nPlusOne,
);
```

### Получение отчёта

```php
$report = $nPlusOne->snapshot();

foreach ($report['suspects'] as $suspect) {
    echo "N+1: {$suspect['sql']}\n";
    echo "  Повторов: {$suspect['count']}\n";
    echo "  Уникальных параметров: {$suspect['uniqueBinds']}\n";
}
```

### Как работает

1. Группирует запросы по нормализованному SQL (значения параметров заменены на `?`)
2. Считает количество повторов и уникальных наборов параметров
3. Если `count >= minCount` и `uniqueBinds >= minUniqueBinds` → подозрение на N+1

### Сброс

```php
$nPlusOne->reset();
```

---

## 🏭 Настройка для production

### Минимальное логирование

```php
$logger = new QueryLogger(
    sink: $psrLoggerAdapter,
    sampleRate: 0.01,        // 1% запросов
    slowThresholdMs: 100.0,  // Только медленные
    minLevel: 'warn',        // Только warn
    metrics: $metrics,
);
```

### Development — всё включено

```php
$logger = new QueryLogger(
    sink: $consoleSink,
    sampleRate: 1.0,
    slowThresholdMs: 10.0,
    minLevel: 'debug',
    metrics: $metrics,
    nPlusOne: $nPlusOne,
);
```

### Интеграция с PSR-3 Logger

```php
$sink = function (string $level, string $kind, string $sql, ?array $bind, string $conn, ?float $ms) use ($psrLogger): void {
    $psrLogger->log(
        $level === 'warn' ? 'warning' : 'debug',
        "[SQL] {$kind} {$sql}",
        ['connection' => $conn, 'duration_ms' => $ms, 'bind' => $bind]
    );
};
```

---

## 🔗 См. также

- [Установка](installation.md) — параметр `logger` в ClientRegistry
- [Диагностика](diagnostics.md) — валидация XML и SQL
- [Главная](../index.md) — навигация
