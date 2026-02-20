# 🚀 Оптимизация производительности

Принципы производительности Archetype и рекомендации по настройке.

---

## 📋 Содержание

1. [Почему Archetype быстрый](#-почему-archetype-быстрый)
2. [OPcache](#-opcache)
3. [Statement cache](#-statement-cache)
4. [Batch-операции](#-batch-операции)
5. [Partial-updates](#-partial-updates)
6. [Lazy vs Eager](#-lazy-vs-eager)
7. [Профилирование](#-профилирование)

---

## 🎯 Почему Archetype быстрый

Архитектурные решения, влияющие на производительность:

| Принцип | Как влияет |
|---------|-----------|
| Генерация кода при сборке | Нет reflection в runtime |
| Bound closures | Прямой доступ к свойствам без magic-методов |
| Нет proxy-объектов (кроме lazy) | Нет оверхеда на перехват |
| Нет event-системы | Нет оверхеда на диспетчеризацию |
| Statement cache | Повторный `prepare()` не нужен |
| Минимальные аллокации | Гидрация напрямую в свойства |

---

## ⚡ OPcache

Сгенерированный код — обычный PHP. OPcache критически важен:

### Production

```ini
opcache.enable=1
opcache.validate_timestamps=0
opcache.max_accelerated_files=10000
opcache.memory_consumption=128
opcache.interned_strings_buffer=16
```

### Development

```ini
opcache.enable=1
opcache.validate_timestamps=1
opcache.revalidate_freq=0
```

> 💡 При `validate_timestamps=0` после `codegen` нужен рестарт PHP-FPM.

---

## 🗃️ Statement cache

PDO-statement кэшируется для повторных запросов:

```php
$clients->registerPdoPg('default', [
    // ...
    'statement_cache_size' => 256,
]);
```

**Рекомендации по размеру:**

| Сценарий | Размер |
|----------|--------|
| Простое приложение (10–20 запросов) | 64 (достаточно) |
| Среднее приложение | 128 (по умолчанию) |
| Большое приложение (100+ запросов) | 256–512 |
| Worker с разными задачами | 512+ |

---

## 📦 Batch-операции

### Batch-select (решение N+1)

```xml
<association property="author"
             select="findUsersByIds" column="user_id"
             batch="true" batchChunk="200"/>
```

**Выбор batchChunk:**
- PostgreSQL: до 1000 параметров в IN — без проблем
- MySQL: до 65535 параметров
- Практический оптимум: 200–500

### Batch DML

Для owned-коллекций:

```xml
<collection property="items" resultMap="ItemMap"
            ownership="owned"
            insertBatchId="insertItems"
            batchChunk="1000"/>
```

---

## ✏️ Partial-updates

Обновляйте только изменённые поля:

```php
// Плохо: UPDATE SET all_fields WHERE id = ?
$uow->persist($user);

// Хорошо: UPDATE SET name = ? WHERE id = ?
$uow->snapshot($user);
$user->name = 'New';
$uow->markDirty($user);
```

При snapshot + markDirty Archetype сравнивает поля и обновляет только изменённые.

---

## ⏳ Lazy vs Eager

| Стратегия | Плюсы | Минусы |
|-----------|-------|--------|
| JOIN (eager) | 1 запрос | Дублирование данных |
| Nested SELECT | Простота | N+1 |
| Batch-select | Нет N+1 | 2+ запроса |
| Lazy + batch | Минимум запросов, загрузка по требованию | Сложность |

**Правило:** начинайте с JOIN. Если данные нужны не всегда — `lazy="true"`. Если N+1 — `batch="true"`.

---

## 📈 Профилирование

### QueryMetrics

Встроенная статистика:

```php
$metrics = new QueryMetrics();
$logger = new QueryLogger(sink: $sink, metrics: $metrics);

// ... работа ...

$snapshot = $metrics->snapshot();
echo "SELECT: {$snapshot['byKind']['select']['count']} запросов\n";
echo "Общее время: {$snapshot['byKind']['select']['totalMs']}ms\n";
echo "Макс: {$snapshot['byKind']['select']['maxMs']}ms\n";
```

### N+1 Detector

Автоматическое обнаружение проблемы:

```php
$nPlusOne = new QueryNPlusOneDetector(minCount: 5, minUniqueBinds: 2);
$logger = new QueryLogger(sink: $sink, nPlusOne: $nPlusOne);

// ... работа ...

$report = $nPlusOne->snapshot();
foreach ($report['suspects'] as $suspect) {
    echo "N+1: {$suspect['sql']} ({$suspect['count']} повторов)\n";
}
```

### Медленные запросы

```php
$logger = new QueryLogger(
    sink: $sink,
    slowThresholdMs: 50.0,  // warn при запросах > 50ms
    minLevel: 'warn',       // логировать только медленные
);
```

---

## 🔗 См. также

- [Кэширование](caching.md) — statement cache, OPcache
- [Batch-select](batch-select.md) — решение N+1
- [Частичные обновления](../cookbook/partial-updates.md) — writeMap, markDirty
- [SQL-логирование](logging.md) — QueryLogger, QueryMetrics
- [Главная](../index.md) — навигация
