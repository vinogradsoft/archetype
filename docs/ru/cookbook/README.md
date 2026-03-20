# 🍳 Cookbook

Прикладные рецепты для типовых задач в реальном проекте.

Cookbook полезен, когда у вас есть конкретная задача/симптом и нужен рабочий рецепт “копируй и адаптируй”.  
Если вы только начинаете — сначала пройдите [🎓 Tutorials](../tutorials/README.md), а за точными контрактами идите в [📖 Reference](../reference/README.md).

---

## 📋 Содержание

1. [Как пользоваться cookbook](#-как-пользоваться-cookbook)
2. [Быстрый выбор по задаче](#-быстрый-выбор-по-задаче)
3. [Карта рецептов](#-карта-рецептов)
4. [См. также](#-см-также)

---

## 🧭 Как пользоваться cookbook

- Если вам нужен “первый результат” или базовый флоу, начинайте с: [🎓 Tutorials](../tutorials/README.md).
- Ищите задачу по симптомам (например, "нужен read-after-write", "нужен partial update").
- Берите минимальный пример и адаптируйте под свой mapper/client.
- После внедрения сверяйтесь с Reference для ограничений и edge cases.
- Перед релизом пройдитесь по чеклисту: [✅ Путь в прод (checklist)](../tutorials/path-to-production.md).

---

## ⚡ Быстрый выбор по задаче

- Нужны update только по изменённым полям: [✏️ Частичные обновления](partial-updates.md)
- Нужно скрывать удалённые записи по умолчанию: [🗑️ Мягкое удаление](soft-deletes.md)
- Нужна tenant-изоляция и чтобы нельзя было “забыть tenant-фильтр”: [🏢 Мультитенантность](multi-tenancy.md)
- Нужны реплики и защита от stale-read после записи: [📖 Чтение с реплик](read-replicas.md)
- Нужен аудит created/updated + actor: [📝 Аудит изменений](audit-logging.md)
- Нужно выполнять statement через удалённый SQL-gateway: [🌐 HTTP-транспорт для микросервисов](http-transport.md)
- Нужны value objects / касты / секреты: [🔄 Кастомные конвертеры](custom-converters.md)
- Нужны кастомные коллекции для relations: [📚 Кастомные коллекции](custom-collections.md)
- Нужна интеграция с DI фреймворка: [🧩 Интеграция с Laravel](integration-laravel.md), [🧩 Интеграция с Symfony](integration-symfony.md)
- Нужны интеграционные тесты SQL-контракта: [🧪 Тестирование с Archetype](testing.md)
- Нужен план миграции с Doctrine: [🔄 Миграция с Doctrine на Archetype](migration-from-doctrine.md)
- Нужен отчёт с GROUP BY, подзапрос, полнотекстовый поиск: [🔍 Сложные запросы](complex-queries.md)

---

## 🗺️ Карта рецептов

### Запросы и маппинг
- [🔍 Сложные запросы](complex-queries.md)
- [🔄 Кастомные конвертеры](custom-converters.md)
- [📚 Кастомные коллекции](custom-collections.md)
- [✏️ Частичные обновления](partial-updates.md)

### Политики доступа к данным
- [🗑️ Мягкое удаление](soft-deletes.md)
- [🏢 Мультитенантность](multi-tenancy.md)
- [📝 Аудит изменений](audit-logging.md)

### Инфраструктура и интеграции
- [📖 Чтение с реплик](read-replicas.md)
- [🌐 HTTP-транспорт для микросервисов](http-transport.md)
- [🧩 Интеграция с Laravel](integration-laravel.md)
- [🧩 Интеграция с Symfony](integration-symfony.md)

### Качество и миграция
- [🧪 Тестирование с Archetype](testing.md)
- [🔄 Миграция с Doctrine на Archetype](migration-from-doctrine.md)

---

## 🔗 См. также

- [Reference](../reference/README.md)
- [Tutorials](../tutorials/README.md)
- [Главная](../index.md)
