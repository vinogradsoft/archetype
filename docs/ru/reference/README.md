# Справочник Archetype

[Документация](../index.md) · [Учебные примеры](../tutorials/README.md) · [Практические задачи](../cookbook/README.md)

Если разбираетесь с конкретным методом, проследите его путь от [XML](xml-mapping.md) или [PHP-атрибута](attribute-mapping.md) до [объекта](result-mapping.md). За повторное чтение того же объекта отвечает [карта идентичности](identity-map.md), за запись изменений при `flush()` — [Unit of Work](unit-of-work.md).

Впервые открыли проект? Начните с [примера на SQLite](../tutorials/getting-started.md). Если уже получили ошибку, найдите её по [симптому](troubleshooting.md).

## Установка и генерация

- [Установка и автозагрузка](installation.md)
- [Структура проекта](project-structure.md)
- [Архитектура](architecture.md)
- [Настройка подключений](configuration.md)
- [Команды CLI](cli-reference.md)
- [Диагностика](diagnostics.md)

## От SQL к объекту

- [Основы XML-маппинга](xml-mapping.md)
- [Элементы и атрибуты XML](xml-mapping-reference.md) и [XSD для редактора](../../../resources/xsd/mapper-v1.xsd)
- [Маппинг через PHP-атрибуты](attribute-mapping.md)
- [Объединение файлов XML](xml-merge.md)
- [Динамический SQL](dynamic-sql-reference.md)
- [Карта результата и создание объектов](result-mapping.md)
- [Преобразование типов](type-conversion.md)
- [Встраиваемые объекты](embeddables.md)
- [Наследование](inheritance-mapping.md)

## Запросы и связи

- [Критерии, проекции и пагинация](query-api.md)
- [BindableQuery и конструктор запросов](bindable-query.md)
- [Описание связей](association-mapping.md)
- [Пакетная загрузка и N+1](batch-select.md)
- [Ленивая загрузка](lazy-loading.md)

## Изменение данных

- [Идентичность объектов](identity-map.md)
- [Unit of Work](unit-of-work.md)
- [Транзакции](transactions.md)
- [Оптимистическая блокировка](optimistic-locking.md)
- [Пессимистическая блокировка](pessimistic-locking.md)
- [События](events-dispatcher.md)
- [Снимки схемы, миграции и загрузка данных](schema-tools.md)

## Эксплуатация

- [Кэширование](caching.md)
- [Кэш второго уровня](l2-cache.md) и [управление его регионами](l2-cache-ops.md)
- [Производительность](performance.md)
- [Журналирование и метрики](logging.md)
- [Безопасность приложения](security.md)
- [Ограничения](limitations.md)
- [Типичные ошибки](troubleshooting.md)
- [Частые вопросы](faq.md)
