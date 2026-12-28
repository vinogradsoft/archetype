# Структура проекта

[Справочник](README.md) · [Установка](installation.md)

Библиотека и [пример на SQLite](https://github.com/vinogradsoft/archetype-examples) лежат в разных репозиториях. Для запуска готового примера достаточно клонировать `archetype-examples` и выполнить в нём `composer install` и `composer demo`. В [пошаговом уроке](../tutorials/getting-started.md) приложение называется `weather/` и имеет ту же структуру.

## Приложение

В [учебном приложении](../tutorials/getting-started.md) интерфейсы и сущности хранятся в `src/`, SQL — в `mappers/`. Каталог для сгенерированных классов задаёт параметр `--out`.

```text
weather/
├── composer.json
├── mappers/
│   └── weather.xml
├── src/Weather/
│   ├── Observations.php
│   └── Station.php
├── var/generated/App/Weather/
│   ├── WeatherRegistry.php
│   ├── WeatherMapper.php
│   ├── WeatherRepository.php
│   ├── WeatherDataAccess.php
│   └── WeatherObjectConstructor.php
└── run.php
```

Подключите [автозагрузку обоих каталогов](installation.md#автозагрузка-сгенерированных-классов). В репозитории приложения достаточно хранить интерфейсы, классы модели и маппинг. Пересобирайте PHP-код при изменении контракта и включайте результат в поставку приложения.

Приложение само определяет таблицы и способ их создания. Для SQLite из учебника таблица создаётся в `run.php`. Для постоянной базы используйте миграции своего приложения.

В [«Метеопосте» на Symfony](https://github.com/vinogradsoft/archetype-weather-station/blob/main/README_RU.md) миграции PostgreSQL находятся в `api/migrations/`. Сопоставьте [классы двух контекстов](https://github.com/vinogradsoft/archetype-weather-station/tree/main/api/src) с [каталогами XML-маппингов](https://github.com/vinogradsoft/archetype-weather-station/tree/main/api/mappers). После `make generate` реализации репозиториев появятся в `api/var/generated/`.

## Исходники библиотеки

| Каталог | Что в нём находится |
| --- | --- |
| [src/Codegen](../../../src/Codegen) | Парсер, промежуточная модель, [связывание](../../../src/Codegen/Linking), проверка контрактов, планирование и генерация PHP |
| [src/Sql](../../../src/Sql) | Общие правила разбора SQL, секции, идентификаторы и имена параметров |
| [src/Query](../../../src/Query) | Построитель запросов, вложенные запросы и их привязки |
| [src/Mapper](../../../src/Mapper) | Реестр мапперов, учёт объектов и изменений |
| [src/Database](../../../src/Database) | Клиенты, подключения и транзакции |
| [src/Schema](../../../src/Schema) | Экспорт снимков и сравнение схем |
| [src/Cli](../../../src/Cli) и [src/Tool](../../../src/Tool) | Консольные команды и их программный интерфейс |
| [resources/xsd](../../../resources/xsd) | Схема XML для редактора |
| [tests/Support](../../../tests/Support) | Вспомогательные классы тестов |
| [tests/fixtures](../../../tests/fixtures) | XML, классы модели и другие входные данные тестов |

В архив Composer входят код библиотеки, шаблоны генератора, [точка входа CLI](../../../bin/archetype), XSD и сведения о пакете. Тесты и полное руководство доступны в исходниках.

Для работы с исходниками см. [инструкцию участника](../../../CONTRIBUTING.md) и [проверку на серверных БД](../tutorials/e2e-db-tests.md).
