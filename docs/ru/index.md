# Archetype для PHP

[Репозиторий](../../README.md) · [Планы развития (EN)](../../ROADMAP.md) · [English documentation](../en/index.md)

> [!WARNING]
> Archetype находится в разработке. До первого стабильного выпуска могут меняться API, маппинги и сгенерированный код. Для оценки используйте отдельную базу с тестовыми данными.
>
> Мы тестируем Archetype на Linux. Работу на Windows не проверяли. Поддержка Windows пока не заявлена.

Представьте, что у вас уже есть таблица метеостанций и запрос, который возвращает температуру в столбце `degrees_c`. В приложении вы хотите вызвать `$weather->readStation('MSK-01')` и получить объект со свойством `temperature`.

В Archetype вы оставляете SQL в маппинге, задаёте сигнатуру `readStation()` в PHP-интерфейсе и указываете, как превратить строку в объект. При сборке генератор проверяет, совпадают ли имена методов, параметров и свойств, и создаёт реализацию интерфейса. Если температура изменилась, Unit of Work может записать новое значение тем запросом `UPDATE`, который вы указали для станции.

Так работает паттерн Data Mapper. Код метеостанции ничего не знает о таблицах, а разработчик видит SQL для чтения и записи.

## Метеопост на Symfony

[Запустите «Метеопост»](https://github.com/vinogradsoft/archetype-weather-station/blob/main/README_RU.md#запуск) через Docker Compose. Выберите **RU**, затем **Режим разработчика → Unit of Work → Провести опыт**. Сравните статус станции в PHP и в PostgreSQL до и после `flush()`. Что изменится при откате транзакции?

Затем [проследите путь замера через RabbitMQ](https://github.com/vinogradsoft/archetype-weather-station/blob/main/README_RU.md#2-как-замер-становится-предупреждением). Приостановите воркер и передайте **−1 °C**. График обновится раньше, чем появится предупреждение о заморозках. Возобновите обработку и повторите доставку события. Предупреждение останется одно.

## Первый запуск

Для первого запуска без Docker подойдёт [пример с одним маппером на SQLite](https://github.com/vinogradsoft/archetype-examples). Понадобятся PHP 8.4+, Composer 2.2+, DOM, Tokenizer и PDO SQLite.

```sh
git clone https://github.com/vinogradsoft/archetype-examples.git
cd archetype-examples
composer install
composer demo
```

Скрипт создаст таблицу в памяти, прочитает `12`, запишет `15` и прочитает новое значение. Закомментируйте в `run.php` только строку `$work->flush();` и повторите `composer demo`. Теперь оба чтения вернут `12`.

В [пошаговом уроке](tutorials/getting-started.md) вы соберёте это же приложение с нуля. Для работы над самой библиотекой начните с [инструкции участника](../../CONTRIBUTING.md).

## Что вы хотите сделать

| Задача | С чего начать |
| --- | --- |
| Подключить ORM к приложению | [Установка](reference/installation.md) и [структура проекта](reference/project-structure.md) |
| Описать запрос | [XML](reference/xml-mapping.md), [PHP-атрибуты](reference/attribute-mapping.md), [динамический SQL](tutorials/dynamic-sql.md) |
| Сохранить изменения | [CRUD](tutorials/first-crud.md), [Unit of Work](tutorials/using-unit-of-work.md), [транзакции](reference/transactions.md) |
| Загрузить связанные объекты | [Связи](tutorials/working-with-relations.md) и [пакетная загрузка](reference/batch-select.md) |
| Понять, почему запрос вернул прежнее значение | [Карта идентичности](reference/identity-map.md) и [кэширование](reference/caching.md) |
| Найти причину ошибки | [Диагностика](reference/diagnostics.md), [типичные ошибки](reference/troubleshooting.md), [ограничения](reference/limitations.md) |
| Подготовить приложение к выпуску | [Проверки перед развёртыванием](tutorials/path-to-production.md) и [работа со схемой](reference/schema-tools.md) |

## Все материалы

В [учебных примерах](tutorials/README.md) можно пройти путь от первого запроса до оформления заказа. В [справочнике](reference/README.md) собраны точные правила маппинга, параметры команд и ограничения. Если вы уже выбрали подход и ищете решение конкретной задачи, загляните в [подборку рецептов](cookbook/README.md).

Проект находится на ранней стадии. При обновлении сверяйтесь с [журналом изменений](../../CHANGELOG.md). Если пример не сработал, в отзыве полезно приложить минимальный маппинг и показать, какой результат вы ожидали и что получили.

[Как сообщить об уязвимости](../../SECURITY.md) · [Лицензия BSD-3-Clause](../../LICENSE)
