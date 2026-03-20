# 🚀 Archetype Documentation (RU)

Archetype - Data Mapper для PHP 8.4+ с декларативным XML-маппингом и генерацией кода.

---

## 🧭 Быстрые маршруты

### 👶 Я новичок (первый результат)

1. [Tutorials: Быстрый старт](tutorials/getting-started.md) — первый `SELECT` и codegen.
2. [Tutorials: Первое CRUD-приложение](tutorials/first-crud.md) — CRUD end-to-end.
3. [Tutorials: Использование Unit of Work](tutorials/using-unit-of-work.md) — запись, `flush()`, транзакции.
4. [Tutorials: Путь в прод (checklist)](tutorials/path-to-production.md) — что проверить перед релизом.
5. [Reference: XML-маппинг (основы)](reference/xml-mapping.md) — когда понадобятся опции и ограничения.

### 🧰 Я внедряю в существующий проект (короткий путь)

1. [Reference: Установка и первый запуск](reference/installation.md) — зависимости/CLI/первый запуск.
2. [Reference: Конфигурация](reference/configuration.md) — `ClientRegistry`, клиенты, политики.
3. [Reference: CLI-команды](reference/cli-reference.md) — `codegen`, `diagnostics`, schema tools.
4. [Reference: Диагностика и валидация](reference/diagnostics.md) — как ловить ошибки до runtime.
5. [Reference: Troubleshooting](reference/troubleshooting.md) — симптомы → причины → решения.
6. [Tutorials: Путь в прод (checklist)](tutorials/path-to-production.md) — production-ready интеграция.

Если хочется сначала понять “как оно устроено” (codegen vs runtime): [Reference: Архитектура](reference/architecture.md).

## 📋 Содержание

1. [Быстрые маршруты](#-быстрые-маршруты)
2. [Что это и для кого](#-что-это-и-для-кого)
3. [Что вы получаете](#-что-вы-получаете)
4. [Когда не подходит](#-когда-не-подходит)
5. [С чего начать](#-с-чего-начать)
6. [Навигация по документации](#-навигация-по-документации)
7. [Быстрые ссылки](#-быстрые-ссылки)
8. [Статус документации](#-статус-документации)

---

## 🎯 Что это и для кого

Archetype подойдёт, если вам нужен:
- ручной контроль SQL,
- предсказуемый runtime без heavy-reflection,
- явная модель персистентности (Identity Map + Unit of Work),
- генерация инфраструктурного кода из XML.

---

## ✅ Что вы получаете

- Репозитории и data-access слой, сгенерированные из XML (меньше рутины, меньше “магии”).
- Явный жизненный цикл сущностей: `UnitOfWork`, identity/snapshot maps, контролируемый `flush()`.
- Диагностику перед деплоем: парсинг/валидации/SQL prepare, runtime capabilities (`diagnostics`).
- Предсказуемость SQL: bind через `#{...}`, контролируемые `${...}` режимы, policy-ограничения.

---

## 🚫 Когда не подходит

- Вам нужен runtime-mapping “на лету” (сканирование моделей) без codegen. Archetype [поддерживает PHP-атрибуты](reference/attribute-mapping.md), но они проходят через codegen, а не работают в runtime.
- Основной объём запросов: сложные ad-hoc отчёты, которые удобнее писать вручную без mapper-слоя.
- Вы хотите “ORM, которая сама всё сделает” без явных контрактов и ограничений (Archetype про контроль и предсказуемость).

---

## ⚡ С чего начать

1. [Tutorials: Быстрый старт](tutorials/getting-started.md)
2. [Tutorials: Первое CRUD-приложение](tutorials/first-crud.md)
3. [Tutorials: Путь в прод (checklist)](tutorials/path-to-production.md)
4. [Reference: XML-маппинг (основы)](reference/xml-mapping.md)
5. [Reference: PHP-атрибуты — маппинг без XML](reference/attribute-mapping.md)
6. [Reference: CLI-команды](reference/cli-reference.md)

---

## 📚 Навигация по документации

### 🎓 Tutorials

Пошаговый путь от установки до рабочих сценариев.

- [Оглавление Tutorials](tutorials/README.md)
- [Быстрый старт](tutorials/getting-started.md)
- [Первое CRUD-приложение](tutorials/first-crud.md)
- [Путь в прод (checklist)](tutorials/path-to-production.md)
- [Работа с отношениями](tutorials/working-with-relations.md)
- [Использование Unit of Work](tutorials/using-unit-of-work.md)

### 📖 Reference

Технический справочник по API, runtime и инструментам.

- [Оглавление Reference](reference/README.md)
- [Конфигурация](reference/configuration.md)
- [Unit of Work](reference/unit-of-work.md)
- [Кэширование](reference/caching.md)
- [L2 cache](reference/l2-cache.md)
- [SQL-логирование и метрики](reference/logging.md)
- [Безопасность](reference/security.md)

### 🍳 Cookbook

Практические рецепты для типовых задач.

- [Оглавление Cookbook](cookbook/README.md)
- [Soft delete policy](cookbook/soft-deletes.md)
- [Read replicas](cookbook/read-replicas.md)
- [Частичные обновления](cookbook/partial-updates.md)
- [Кастомные конвертеры](cookbook/custom-converters.md)

---

## 🔗 Быстрые ссылки

- [XML-маппинг (полная спецификация)](reference/xml-mapping-reference.md)
- [PHP-атрибуты — маппинг без XML](reference/attribute-mapping.md)
- [Диагностика и валидация](reference/diagnostics.md)
- [L2 cache](reference/l2-cache.md)
- [Archetype vs Doctrine ORM](reference/comparison-doctrine.md)
- [Schema export/diff/plan/apply/status](reference/schema-tools.md)
- [Типы, касты и конвертеры](reference/type-conversion.md)
- [Транзакции](reference/transactions.md)

---

## 📌 Статус документации

Документация поддерживается по принципу «код как источник истины»: сначала сверка с `src/*`, затем обновление соответствующей страницы.
