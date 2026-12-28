# Первый маппер на SQLite

[Документация](../index.md) · [English](../../en/getting-started.md)

Прочитаем показание метеостанции, изменим температуру и проверим сохранённое значение. При каждом запуске пример сам создаёт таблицу в памяти. Понадобятся PHP 8.4+, Composer 2.2+, расширения DOM, Tokenizer и PDO SQLite. Сервер базы данных и файл окружения не нужны.

Чтобы сразу запустить [готовый пример на SQLite](https://github.com/vinogradsoft/archetype-examples), клонируйте репозиторий и выполните в нём `composer install` и `composer demo`. Дальше мы соберём это же приложение с нуля.

## Создайте приложение

Создайте приложение в отдельном каталоге. Все дальнейшие команды выполняйте из `weather/`.

```sh
mkdir -p weather/src/Weather weather/mappers
cd weather
```

Сохраните в этом каталоге `composer.json`. Composer будет искать классы приложения в `src/` и сгенерированные классы в `var/generated/App/`.

### `composer.json`

```json
{
  "name": "example/weather",
  "description": "A SQLite weather station example for Archetype",
  "type": "project",
  "license": "proprietary",
  "require": {
    "php": ">=8.4",
    "ext-pdo_sqlite": "*"
  },
  "autoload": {
    "psr-4": {
      "App\\": ["src/", "var/generated/App/"]
    }
  }
}
```

Archetype пока в разработке. Для примера используйте тестовые данные. Вторая команда выбирает ветку разработки `dev-main` и записывает идентификатор коммита в `composer.lock`. Предупреждение проекта при установке Composer показывает только в клоне самой библиотеки.

```sh
composer config repositories.archetype vcs https://github.com/vinogradsoft/archetype
composer require vinogradsoft/archetype:dev-main
```

Если вы проверяете свои изменения в локальной копии `../archetype`, вместо команд для GitHub выполните две команды из [инструкции по установке](../reference/installation.md#из-локальной-копии).

## Опишите контракт на PHP

Создайте два файла. Интерфейс задаёт имена методов, типы аргументов и возвращаемых значений. Реализацию создаст генератор.

### `src/Weather/Station.php`

```php
<?php
declare(strict_types=1);

namespace App\Weather;

final class Station
{
    public string $code;
    public int $temperature;
}
```

### `src/Weather/Observations.php`

```php
<?php
declare(strict_types=1);

namespace App\Weather;

interface Observations
{
    public function readStation(string $code): Station;
    public function changeTemperature(Station $station): void;
}
```

## Сопоставьте колонки со свойствами и напишите SQL

Посмотрите на запрос `readStation`. Значение `#{code}` берётся из аргумента `$code`. Результат запроса проходит через `StationMap`. По `station_key` маппер узнаёт станцию, а значение `degrees_c` преобразует в целое число и записывает в свойство `temperature`.

При записи всё происходит в обратную сторону. `#{station.temperature}` читает свойство объекта, который передали в `changeTemperature()`. Атрибут `update` связывает этот запрос с картой станции. Благодаря ему Unit of Work знает, как сохранить изменённый объект.

### `mappers/weather.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Weather" interface="App\Weather\Observations"
        xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:noNamespaceSchemaLocation="../vendor/vinogradsoft/archetype/resources/xsd/mapper-v1.xsd">
  <resultMap id="StationMap" type="App\Weather\Station" update="changeTemperature">
    <id property="code" column="station_key"/>
    <result property="temperature" column="degrees_c" cast="int"/>
  </resultMap>

  <select id="readStation" resultMap="StationMap">
    SELECT station_key, degrees_c FROM weather_stations WHERE station_key = #{code}
  </select>

  <update id="changeTemperature">
    UPDATE weather_stations SET degrees_c = #{station.temperature}
    WHERE station_key = #{station.code}
  </update>
</mapper>
```

Путь к XSD нужен для подсказок в редакторе. Теперь проверьте соответствие XML интерфейсу и сгенерируйте реализацию.

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

Обе команды работают с исходниками, поэтому таблица пока не нужна. Загляните в `var/generated/App/Weather/`. Оттуда скрипт ниже возьмёт `WeatherRegistry`, а в `WeatherDataAccess.php` можно найти ваш `SELECT`. В `WeatherObjectConstructor.php` найдите `new \App\Weather\Station()` и приведение `temperature` к `int`. После изменения интерфейса, маппинга или [конструктора модели](../reference/result-mapping.md#когда-вызывается-конструктор) повторите генерацию.

## Прочитайте и измените показание

Сначала скрипт создаёт таблицу и одну запись со значением `12`. Клиент `$db` здесь один, потому что каждое новое соединение с `sqlite::memory:` получило бы собственную пустую базу.

Обратите внимание на три соседние строки в конце скрипта. Присваивание меняет объект в памяти. Вызов `flush()` записывает новое значение в таблицу. Затем `clearManagedState()` убирает из маппера уже загруженные объекты, чтобы повторное чтение проверило именно содержимое таблицы.

Передайте один `SessionContext` в `WeatherRegistry::create()` и `MapperRegistry`. Тогда `UnitOfWork` увидит станцию с первого чтения через `$weather`. Можно также [создавать маппер лениво](../reference/identity-map.md#как-разделить-одну-карту-между-мапперами).

### `run.php`

```php
<?php
declare(strict_types=1);

use App\Weather\Station;
use App\Weather\WeatherRegistry;
use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

require __DIR__ . '/vendor/autoload.php';

$db = new PdoClient(new class([]) extends AbstractPdoDatabaseAccess {
    public function getDsn(): string
    {
        return 'sqlite::memory:';
    }
});
$db->update('CREATE TABLE weather_stations (station_key TEXT PRIMARY KEY, degrees_c INTEGER NOT NULL)');
$db->update("INSERT INTO weather_stations VALUES ('MSK-01', 12)");

$clients = new ClientRegistry();
$clients->register('default', static fn() => $db);
$context = new SessionContext();
$weather = WeatherRegistry::create($clients, $context);
$mappers = new MapperRegistry([Station::class => $weather], $context);
$work = new UnitOfWork($mappers, $db->getTransactionManager());

$station = $weather->readStation('MSK-01');
echo $station->temperature, PHP_EOL;
$station->temperature = 15;
$work->flush();
$work->clearManagedState();

echo $weather->readStation('MSK-01')->temperature, PHP_EOL;
```

Запустите `php run.php` и сравните результат с ожидаемым.

```text
12
15
```

**Попробуйте убрать только `$work->flush();`.** Оставьте очистку состояния и запустите скрипт ещё раз. Вы увидите `12` дважды. Объект успел измениться, но SQL для записи так и не выполнился. Верните строку с `flush()` перед следующим уроком.

Теперь вставьте `$weather->changeTemperature($station);` перед `$work->flush();`.
Вы снова увидите `12` и `15`. Прямой вызов записал температуру и обновил снимок
станции. Поэтому `flush()` не повторил `UPDATE`. Для обычной правки достаточно
одного `flush()`. Уберите дополнительную строку. Для других запросов проверьте
[условия обновления снимка](../reference/identity-map.md#запись-и-сброс).

Если PHP не нашёл `WeatherRegistry`, проверьте [пути PSR-4](../reference/installation.md#автозагрузка-сгенерированных-классов), выполните `composer dump-autoload` после их изменения и повторите генерацию. При ошибке `could not find driver` убедитесь, что в выводе `php -m` есть `pdo_sqlite`.

Что будет, если после `flush()` откатить транзакцию? [Проведите опыт в «Метеопосте»](https://github.com/vinogradsoft/archetype-weather-station/blob/main/README_RU.md#1-что-сохраняет-orm) и сравните объект PHP со строкой PostgreSQL. Это отдельное приложение на Symfony. Для запуска нужен Docker Compose.

В [следующем уроке](first-crud.md) вы добавите в приложение на SQLite репозиторий пользователей. Если хотите подробнее разобраться в `flush()`, переходите к [Unit of Work](using-unit-of-work.md). Все параметры команд собраны в [справочнике CLI](../reference/cli-reference.md).
