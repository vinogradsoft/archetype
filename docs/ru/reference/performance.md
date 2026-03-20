# 🚀 Оптимизация производительности

Практический план тюнинга Archetype: что измерять, какие настройки дают наибольший эффект и где реальные ограничения runtime.

---

## 📋 Содержание

1. [Порядок оптимизации](#-порядок-оптимизации)
2. [Базовые runtime-настройки](#-базовые-runtime-настройки)
3. [Кэши и их стоимость](#-кэши-и-их-стоимость)
4. [Оптимизация чтения](#-оптимизация-чтения)
5. [Оптимизация записи](#-оптимизация-записи)
6. [Connection lifecycle и pooling](#-connection-lifecycle-и-pooling)
7. [Профилирование и контроль регрессий](#-профилирование-и-контроль-регрессий)
8. [Частые антипаттерны](#-частые-антипаттерны)

---

## 🎯 Порядок оптимизации

Рекомендуемая последовательность:

1. Зафиксировать baseline (latency, throughput, p95/p99, SQL count).
2. Включить наблюдаемость (`QueryLogger`, `QueryMetrics`, N+1 detector).
3. Исправить SQL-shape проблемы (N+1, лишние поля, тяжелые relation-path).
4. Настроить кэши (`statement_cache_size`, `cacheTtl` там, где это безопасно).
5. Оптимизировать write path (`markDirty`, batch API, flush-стратегия).
6. Повторно замерить и сравнить с baseline.

---

## ⚙️ Базовые runtime-настройки

### OPcache

Сгенерированный код Archetype — обычные PHP-файлы, поэтому OPcache критичен.

Production-профиль:

```ini
opcache.enable=1
opcache.validate_timestamps=0
opcache.max_accelerated_files=10000
opcache.memory_consumption=128
opcache.interned_strings_buffer=16
```

Для development обычно оставляют `opcache.validate_timestamps=1`.
Если в production `validate_timestamps=0`, после `codegen` нужен restart PHP-FPM.

### PDO baseline

`ClientRegistry` уже выставляет безопасные defaults:
- `PDO::ATTR_ERRMODE = PDO::ERRMODE_EXCEPTION`
- `PDO::ATTR_DEFAULT_FETCH_MODE = PDO::FETCH_ASSOC`
- `PDO::ATTR_EMULATE_PREPARES = false`

---

## 💾 Кэши и их стоимость

### 1) Statement cache (PDO client)

Настраивается через `statement_cache_size` / `statement_cache`.

```php
$clients->registerPdoPg('default', [
    // ...
    'statement_cache_size' => 256,
]);
```

Факт по коду:
- cache ключ — SQL-строка;
- вытеснение — least-used (по usage counter);
- stats доступны (`hits`, `misses`, `evictions`, `hitRatio`).

### 2) Result cache (`cacheTtl`)

Работает на уровне сгенерированного DataAccess (in-process, не distributed cache).

Важно:
- key = `md5(sql + serialize(bind))`;
- любой DML statement этого mapper (`insert/update/delete`, включая bulk) очищает result cache mapper-а;
- `cacheTtl` нельзя сочетать с `stream` и `lock`.

### 3) Identity Map

Это request/unit-of-work scope reuse объектов, а не кэш с TTL.
Для long-running процессов контролируйте lifecycle `MapperRegistry`/IdentityMap.

---

## 📖 Оптимизация чтения

### Уберите N+1 в relations

Для relation-select сценариев используйте `batch="true"` и при необходимости `batchChunk`.

```xml
<association property="author"
             select="findUsersByIds"
             column="user_id"
             batch="true"
             batchChunk="200"/>
```

Для composite column mapping обязателен `selectBatchId`.

### Выбирайте правильный режим загрузки

| Подход | Когда полезен | Риск |
|--------|----------------|------|
| JOIN (`resultMap`) | связь почти всегда нужна | больше данных в одной выборке |
| Relation `select` + `batch` | списки с relation-данными | сложнее SQL/model |
| `lazy="true"` | связь нужна редко | возможен N+1 при массовом доступе |
| `stream="true"` | большие выборки/экспорт | ограничения parser (см. ниже) |

### Ограничения для stream/read-only режимов

- `stream` требует return type `iterable` (или `mixed`).
- `stream` не работает с `resultType="array"`.
- `stream` и `readOnly/noIdentity` не поддерживают relations в `resultMap`.

---

## ✏️ Оптимизация записи

### Partial update через `markDirty`

```php
$uow->snapshot($user);
$user->name = 'Alice Updated';
$uow->markDirty($user, ['name']);
$uow->flush();
```

Если mapper поддерживает field-update (`writeMap`/allowlist), в SQL пойдут только нужные поля.

### Batch API для массовых операций

`persistAll/removeAll` позволяют:
- делать chunked flush (`flushEvery`);
- переключаться на bulk callback при `bulkThreshold`.

Это уменьшает размер UoW-очереди и накладные расходы на flush.

### `FlushOptions::fastSingleStatement()`

Оптимизация для пути “ровно один pending DML”.
Сработает только если:
- включён `fastSingleStatement`,
- нет уже открытой транзакции,
- нет orphan-removal операций,
- mapper поддерживает `FastPathWriteGraphMapper`.

---

## 🔌 Connection lifecycle и pooling

### Встроенный pooling

В `ClientRegistry` нет встроенного connection pool менеджера.
Клиенты создаются лениво (`register(...)` + первый `get(...)`) и держат свои PDO/HTTP соединения в lifecycle процесса.

### Что использовать в production

- PostgreSQL: внешний пулер (например, PgBouncer).
- MySQL/MariaDB: внешний pool/proxy слой (например, ProxySQL) при необходимости.

### Read scaling

Для read-heavy нагрузки используйте `registerReadWrite(...)`:
- `select/selectStream` идут в replica,
- write остаются в primary,
- `stickySeconds` помогает избежать stale read сразу после write.

---

## 📈 Профилирование и контроль регрессий

### QueryLogger + metrics

```php
$metrics = new \Archetype\Diagnostics\QueryMetrics();
$n1 = new \Archetype\Diagnostics\QueryNPlusOneDetector();

$logger = new \Archetype\Diagnostics\QueryLogger(
    sink: $sink,
    sampleRate: 0.2,
    slowThresholdMs: 50.0,
    minLevel: 'debug',
    metrics: $metrics,
    nPlusOne: $n1
);
```

Что полезно мерить:
- `QueryMetrics::snapshot()['byKind']` (count/totalMs/maxMs),
- suspects из `QueryNPlusOneDetector::snapshot()`,
- slow-query поток через `slowQueryHook` и опциональный `explainProvider`.

### Diagnostics как runtime-check

Перед релизом полезно запускать:

```bash
php bin/archetype diagnostics --in mappers --strict --json
```

Команда дополнительно показывает runtime-блок (statement cache stats, returning/capabilities, tx executor).

---

## ⚠️ Частые антипаттерны

1. `flush()` на каждой сущности в цикле вместо `flushEvery()/persistAll()`.
2. Relation `select` без `batch` в списковых сценариях.
3. `cacheTtl` на высоко-волатильных запросах (частые DML всё равно очищают кэш).
4. Агрессивный SQL logging без sampling в hot path.
5. Использование `lazy` в местах, где relation почти всегда читается (получается лишняя латентность).

---

## 🔗 См. также

- [Кэширование](caching.md)
- [Batch-select и N+1](batch-select.md)
- [Unit of Work](unit-of-work.md)
- [SQL-логирование и метрики](logging.md)
- [Ограничения](limitations.md)
