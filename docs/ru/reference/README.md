# 📖 Reference

Технический справочник по устройству Archetype, XML-спецификации, runtime API и CLI-инструментам.

---

## 🧭 Быстрые маршруты

### 👶 Я новичок

Reference лучше читать параллельно с Tutorials: [🎓 Tutorials](../tutorials/README.md).

Минимум, который обычно нужен в начале:
1. [🏗️ Архитектура](architecture.md) — где codegen заканчивается и начинается runtime.
2. [📦 Установка и первый запуск](installation.md)
3. [📝 XML-маппинг (основы)](xml-mapping.md)
4. [🖥️ CLI-команды](cli-reference.md)
5. [🩺 Диагностика и валидация](diagnostics.md)
6. [🔧 Troubleshooting](troubleshooting.md)

### 🧰 Я внедряю в существующий проект

Короткий путь (без “всего сразу”):
1. [📦 Установка и первый запуск](installation.md)
2. [⚙️ Расширенная конфигурация](configuration.md)
3. [🖥️ CLI-команды](cli-reference.md)
4. [🩺 Диагностика и валидация](diagnostics.md)
5. [💾 Unit of Work](unit-of-work.md) + [🔄 Транзакции](transactions.md)
6. [✅ Путь в прод (checklist)](../tutorials/path-to-production.md)
7. [🔧 Troubleshooting](troubleshooting.md)

## 📋 Содержание

1. [Быстрые маршруты](#-быстрые-маршруты)
2. [Как читать раздел](#-как-читать-раздел)
3. [Карта Reference](#-карта-reference)
4. [Как выбрать подход (decision tree)](#-как-выбрать-подход-decision-tree)
5. [Быстрые ссылки](#-быстрые-ссылки)
6. [Соглашения](#-соглашения)

---

## 🧭 Как читать раздел

Рекомендуемый порядок:

1. [🏗️ Архитектура](architecture.md)
2. [📦 Установка и первый запуск](installation.md)
3. [📝 XML-маппинг (основы)](xml-mapping.md)
4. [📖 XML-маппинг — полная спецификация](xml-mapping-reference.md)
5. [🏷️ PHP-атрибуты — маппинг без XML](attribute-mapping.md)
6. [⚙️ Расширенная конфигурация](configuration.md)
7. [💾 Unit of Work](unit-of-work.md)
8. [🔄 Транзакции](transactions.md)

После этого переходите к профильным страницам: relations, inheritance, caching, logging, security, schema tools.

Если цель — быстро довести интеграцию до production-ready состояния, начните с: [✅ Путь в прод (checklist)](../tutorials/path-to-production.md).

---

## 🗺️ Карта Reference

### Архитектура и запуск
- [🏗️ Архитектура](architecture.md)
- [📦 Установка и первый запуск](installation.md)
- [⚙️ Расширенная конфигурация](configuration.md)

### XML и маппинг
- [📝 XML-маппинг (основы)](xml-mapping.md)
- [📖 XML-маппинг — полная спецификация](xml-mapping-reference.md)
- [🏷️ PHP-атрибуты — маппинг без XML](attribute-mapping.md)
- [🗺️ ResultMap и гидрация](result-mapping.md)
- [🔗 Маппинг отношений](association-mapping.md)
- [🧬 Наследование](inheritance-mapping.md)
- [🧩 Embeddables и Value Objects](embeddables.md)
- [🔄 Типы, касты и конвертеры](type-conversion.md)

### Персистентность и транзакции
- [💾 Unit of Work](unit-of-work.md)
- [🗺️ Identity Map](identity-map.md)
- [🔄 Транзакции](transactions.md)
- [🔐 Оптимистичные блокировки](optimistic-locking.md)
- [🔒 Пессимистичные блокировки](pessimistic-locking.md)

### Query API и загрузка
- [🔎 Criteria, Projection, Pagination](query-api.md)
- [🧱 BindableQuery и Query Builder](bindable-query.md)
- [⚡ Динамический SQL — полный справочник](dynamic-sql-reference.md)
- [💤 Ленивая загрузка](lazy-loading.md)
- [📦 Batch-select и N+1](batch-select.md)

### Производительность и observability
- [💾 Кэширование](caching.md)
- [🧊 L2 cache](l2-cache.md)
- [🧊 L2 cache: ops и rollout](l2-cache-ops.md)
- [🚀 Оптимизация производительности](performance.md)
- [📊 SQL-логирование и метрики](logging.md)
- [🩺 Диагностика и валидация](diagnostics.md)

### Инструменты и ограничения
- [🗄️ Инструменты работы со схемой](schema-tools.md)
- [🖥️ CLI-команды](cli-reference.md)
- [🔀 XML merge/override](xml-merge.md)
- [🗂️ Структура проекта](project-structure.md)
- [🚀 Release / DX](release-dx.md)
- [⚖️ Archetype vs Doctrine ORM](comparison-doctrine.md)
- [🔧 Troubleshooting](troubleshooting.md)
- [❓ FAQ](faq.md)
- [🧩 Events / Dispatcher](events-dispatcher.md)
- [🛡️ Безопасность](security.md)
- [📌 Ограничения](limitations.md)

---

## 🧭 Как выбрать подход (decision tree)

### Загрузка связей

| Сценарий | Подход | Когда |
|----------|--------|-------|
| Связь нужна всегда | `resultMap` + JOIN | Малая связь (1:1, маленькая коллекция) |
| Связь нужна иногда | `select` | Средняя связь, не всегда нужна |
| Связь нужна иногда + не хотите N+1 | `select` + `batch="true"` | Списки с коллекциями |
| Связь нужна редко, объект тяжёлый | `select` + `lazy="true"` | Отложить до обращения |

Подробнее: [Маппинг отношений](association-mapping.md), [Batch-select](batch-select.md), [Lazy-загрузка](lazy-loading.md).

### Режимы flush (FlushOptions)

| Режим | Когда |
|-------|-------|
| `perFlush()` (default) | UoW сам управляет транзакцией. Поддерживает retry. |
| `joinExisting()` | Вы уже открыли транзакцию снаружи (например через `withTransaction`). |
| `withoutTransaction()` | Нетранзакционный путь (HTTP client, очередь, bulk без tx). |
| `fastSingleStatement()` | Ровно одна операция в очереди, mapper поддерживает fast-path. |

Подробнее: [Unit of Work](unit-of-work.md), [Транзакции](transactions.md).

### Ownership связей

| Режим | Смысл | Типичный пример |
|-------|-------|-----------------|
| `reference` (default) | "Я знаю о связи, но не владею" | User → Department |
| `owned` | "Дочерняя сущность живёт и удаляется вместе с родителем" | Order → OrderItem |
| `link` | "Связь через промежуточную таблицу" | Student ↔ Course |

Подробнее: [Маппинг отношений — ownership](association-mapping.md).

### Блокировки

| Подход | Когда |
|--------|-------|
| Ничего | Нет конкурентных записей или допустим last-write-wins |
| Optimistic lock (`version`) | Конкурентные записи редки; конфликт = retry в приложении |
| Pessimistic lock (`lock="update"`) | Конкурентные записи часты; нужна гарантия serialization |

Подробнее: [Оптимистичные блокировки](optimistic-locking.md), [Пессимистичные блокировки](pessimistic-locking.md).

### idStrategy

| Стратегия | Когда |
|-----------|-------|
| `assigned` (default) | Вы сами задаёте ID (UUID, slug, business key) |
| `generated` | ID генерирует БД (SERIAL, AUTO_INCREMENT) + `keyProperty`/`returning` |

---

## ⚡ Быстрые ссылки

- [Конфигурация ClientRegistry](configuration.md)
- [XML-атрибуты select/bulk/upsert/policies](xml-mapping-reference.md)
- [PHP-атрибуты: маппинг без XML](attribute-mapping.md)
- [UnitOfWork + FlushOptions](unit-of-work.md)
- [Result cache `cacheTtl`](caching.md)
- [L2 cache: contract / strategies / API](l2-cache.md)
- [L2 cache ops / manual eviction / rollout](l2-cache-ops.md)
- [Trace/slow hooks и bind redaction](logging.md)
- [Lifecycle events и PSR bridge](events-dispatcher.md)
- [FAQ: типовые ошибки и конфликты](faq.md)
- [SQL safety, `${...}` и secret fields](security.md)

---

## 📐 Соглашения

- `mapper` - XML-файл с описанием namespace/resultMap/statements.
- `statement` - один `select/insert/update/delete` в mapper.
- `client` - подключение из `ClientRegistry`.
- `bind` - значения параметров для `#{...}`.
- `registry` - сгенерированный класс `{Name}Registry`, который собирает зависимости и создаёт mapper.
- `data-access` - сгенерированный класс `{Name}DataAccess`, который готовит SQL/bind и вызывает `Client`.
- `object constructor` - сгенерированный `{Name}ObjectConstructor`, который строит сущности из строк результата.
- Примеры CLI используют `php bin/archetype ...`.
- Если поведение в примере и в коде расходится, источником истины считается `src/*`.
