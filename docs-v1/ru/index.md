# 🚀 Archetype Documentation (RU)

Archetype - Data Mapper для PHP 8.4+ с декларативным XML-маппингом и генерацией кода.

---

## 📋 Содержание

1. [Что это и для кого](#-что-это-и-для-кого)
2. [С чего начать](#-с-чего-начать)
3. [Навигация по документации](#-навигация-по-документации)
4. [Быстрые ссылки](#-быстрые-ссылки)
5. [Статус документации](#-статус-документации)

---

## 🎯 Что это и для кого

Archetype подойдёт, если вам нужен:
- ручной контроль SQL,
- предсказуемый runtime без heavy-reflection,
- явная модель персистентности (Identity Map + Unit of Work),
- генерация инфраструктурного кода из XML.

---

## ⚡ С чего начать

1. [Tutorials: Быстрый старт](tutorials/getting-started.md)
2. [Tutorials: Первое CRUD-приложение](tutorials/first-crud.md)
3. [Reference: XML-маппинг (основы)](reference/xml-mapping.md)
4. [Reference: CLI-команды](reference/cli-reference.md)

---

## 📚 Навигация по документации

### 🎓 Tutorials

Пошаговый путь от установки до рабочих сценариев.

- [Оглавление Tutorials](tutorials/README.md)
- [Быстрый старт](tutorials/getting-started.md)
- [Первое CRUD-приложение](tutorials/first-crud.md)
- [Работа с отношениями](tutorials/working-with-relations.md)
- [Использование Unit of Work](tutorials/using-unit-of-work.md)

### 📖 Reference

Технический справочник по API, runtime и инструментам.

- [Оглавление Reference](reference/README.md)
- [Конфигурация](reference/configuration.md)
- [Unit of Work](reference/unit-of-work.md)
- [Кэширование](reference/caching.md)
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
- [Диагностика и валидация](reference/diagnostics.md)
- [Schema export/diff/plan/apply/status](reference/schema-tools.md)
- [Типы, касты и конвертеры](reference/type-conversion.md)
- [Транзакции](reference/transactions.md)

---

## 📌 Статус документации

Документация поддерживается по принципу «код как источник истины»: сначала сверка с `src/*`, затем обновление соответствующей страницы.
