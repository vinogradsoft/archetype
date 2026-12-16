# Archetype для PHP

[Репозиторий](../../README.md) · [English documentation](../en/index.md)

Archetype связывает SQL с методами PHP-интерфейса. Вы описываете запросы и соответствие столбцов свойствам объекта. При сборке приложения генератор проверяет маппинг и создаёт реализацию интерфейса, классы доступа к данным и код сборки объектов.

## Первый запуск

[Создайте первый маппер на SQLite](tutorials/getting-started.md). Пример сам создаёт таблицу в памяти, читает температуру, меняет её с 12 до 15 градусов и проверяет сохранённое значение. Понадобятся PHP 8.4+, Composer 2.2+, DOM, cURL и PDO SQLite.

В [инструкции по установке](reference/installation.md) описаны оба варианта подключения библиотеки через Composer. Можно использовать опубликованный пакет или локальный клон. Для работы над самой библиотекой начните с [инструкции участника](../../CONTRIBUTING.md).

## Что вы хотите сделать

| Задача | С чего начать |
| --- | --- |
| Подключить ORM к приложению | [Установка](reference/installation.md) и [структура проекта](reference/project-structure.md) |
| Описать запрос | [XML](reference/xml-mapping.md), [PHP-атрибуты](reference/attribute-mapping.md), [динамический SQL](tutorials/dynamic-sql.md) |
| Сохранить изменения | [CRUD](tutorials/first-crud.md), [Unit of Work](tutorials/using-unit-of-work.md), [транзакции](reference/transactions.md) |
| Загрузить связанные объекты | [Связи](tutorials/working-with-relations.md) и [пакетная загрузка](reference/batch-select.md) |
| Найти причину ошибки | [Диагностика](reference/diagnostics.md), [типичные ошибки](reference/troubleshooting.md), [ограничения](reference/limitations.md) |
| Подготовить приложение к выпуску | [Проверки перед развёртыванием](tutorials/path-to-production.md) и [инструменты схемы](reference/schema-tools.md) |

## Все материалы

- [Учебные примеры](tutorials/README.md) показывают последовательность действий и ожидаемый результат.
- [Справочник](reference/README.md) описывает маппинг, работу с данными и параметры CLI.
- [Практические задачи](cookbook/README.md) охватывают интеграцию с фреймворками, тестирование, кеширование и перенос приложения.

[Журнал изменений](../../CHANGELOG.md) · [Как сообщить об уязвимости](../../SECURITY.md) · [Лицензия BSD-3-Clause](../../LICENSE)
