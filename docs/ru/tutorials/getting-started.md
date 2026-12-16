# Первый маппер на SQLite

[Документация](../index.md) · [English](../../en/getting-started.md)

Прочитаем показание метеостанции, изменим температуру и проверим сохранённое значение. При каждом запуске пример сам создаёт таблицу в памяти. Понадобятся PHP 8.4+, Composer 2.2+, расширения DOM, cURL и PDO SQLite. Сервер базы данных и файл окружения не нужны.

## Создайте приложение

Начните в пустом каталоге. Composer будет искать классы приложения в `src/`, а сгенерированные классы — в `var/generated/App/`.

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

Если пакет доступен в вашем Composer-репозитории, выполните `composer require vinogradsoft/archetype`.

До публикации пакета поместите приложение рядом с каталогом `archetype` и для установки из локальной копии выполните следующие команды.

```sh
composer config repositories.archetype path ../archetype
composer require vinogradsoft/archetype:@dev
```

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

Названия колонок отличаются от имён свойств объекта. Элемент `resultMap` задаёт соответствие, `id` определяет ключ станции, а `update` указывает метод для записи изменений через Unit of Work. Путь к XSD задаёт подсказки для IDE. Генератор проверяет маппинг по типам PHP.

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

Выполните из корня приложения

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

Эти команды читают файлы и не выполняют SQL. Повторяйте генерацию после изменения маппингов или контрактов PHP. Исключите сгенерированный каталог из Git и добавьте его в сборку приложения при развёртывании.

## Прочитайте и измените показание

SQLite хранит базу в памяти одного подключения. Поэтому все запросы идут через один клиент. После `flush()` вызов `clearManagedState()` очищает состояние ORM. При повторном чтении увидим значение из базы.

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
$mappers = new MapperRegistry([Station::class => WeatherRegistry::create($clients)]);
$weather = $mappers->getMapper(Station::class);
$work = new UnitOfWork($mappers, $db->getTransactionManager());

$station = $weather->readStation('MSK-01');
echo $station->temperature, PHP_EOL;
$station->temperature = 15;
$work->flush();
$work->clearManagedState();

echo $weather->readStation('MSK-01')->temperature, PHP_EOL;
```

Выполните `php run.php`. Программа выведет две строки

```text
12
15
```

Если не найден `WeatherRegistry`, проверьте пути PSR-4, выполните `composer dump-autoload` после их изменения и повторите генерацию. При ошибке драйвера проверьте наличие PDO SQLite у той версии PHP, которая запускается в терминале. После завершения скрипта таблица исчезнет.

Далее — [первое CRUD-приложение](first-crud.md), [Unit of Work](using-unit-of-work.md) и [справочник команд](../reference/cli-reference.md).
