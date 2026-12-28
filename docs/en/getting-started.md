# A first mapper with SQLite

[Documentation](index.md) · [Русский](../ru/tutorials/getting-started.md)

Read the temperature at a weather station, change it and verify the stored value. The example creates a table in memory on each run. You need PHP 8.4+, Composer 2.2+, DOM, Tokenizer and PDO SQLite. No database server or environment file is involved.

To run the finished [SQLite example](https://github.com/vinogradsoft/archetype-examples), clone the repository and run `composer install` followed by `composer demo`. The steps below build the same application from scratch.

## Create an application

Create the application in its own directory. Run all subsequent commands from `weather/`.

```sh
mkdir -p weather/src/Weather weather/mappers
cd weather
```

Save the following file in `weather/`. Composer will look for application classes in `src/` and generated classes in `var/generated/App/`.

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

Archetype is under development. Use disposable data for this tutorial. The second command selects the development branch `dev-main` and records its current revision in `composer.lock`. Composer shows the project's installation warning only in a checkout of the library itself.

```sh
composer config repositories.archetype vcs https://github.com/vinogradsoft/archetype
composer require vinogradsoft/archetype:dev-main
```

To test local changes in a checkout at `../archetype`, use these two commands in place of the GitHub commands.

```sh
composer config repositories.archetype path ../archetype
composer require vinogradsoft/archetype:@dev
```

## Define the PHP contract

Create the two files below. The interface defines the method names, argument types and return types. Archetype generates the implementation.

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

## Map columns and write SQL

Follow the `code` argument through `readStation()`. Archetype binds it to `#{code}` in the query. When a row comes back, `StationMap` identifies the station by `station_key` and turns `degrees_c` into an integer for the `temperature` property.

The update takes the reverse path. `#{station.temperature}` reads a property of the object passed to `changeTemperature()`. The `update` attribute tells the unit of work which statement saves a changed station. The XSD path enables completion in your editor.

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

Check the mapping and generate its PHP implementation from the application root.

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

Neither command needs a database table. Open `var/generated/App/Weather/` to find the `WeatherRegistry` used below and the `SELECT` in `WeatherDataAccess.php`. In `WeatherObjectConstructor.php`, look for `new \App\Weather\Station()` and the integer cast for `temperature`. Repeat generation after changing a mapping, an interface or a [model constructor](mapping.md#choose-how-to-construct-objects).

## Read, update and verify

The same connection must serve all queries because the SQLite database lives on that connection. Clearing managed state after `flush()` makes the last call read the row back from SQLite.

Pass the same `SessionContext` to `WeatherRegistry::create()` and `MapperRegistry`. The first read through `$weather` already tracks the station for `flush()`. You can also [create a mapper lazily](runtime.md#register-a-mapper-factory).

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

Run `php run.php` and compare the output with these two readings.

```text
12
15
```

**Try removing just `$work->flush();`.** Leave the call to `clearManagedState()` in place. The next run prints `12` twice. The assignment changed the object, but the second read went back to SQLite and found the original row. Restore the call to `flush()` before continuing.

Now insert `$weather->changeTemperature($station);` just before `$work->flush();`. The script prints `12` and `15` again. The direct call saves the temperature and updates the station's snapshot. The flush skips that edit, so SQLite receives one `UPDATE`. Remove the extra line. For ordinary edits, `flush()` alone is enough. See [when a direct call updates the snapshot](runtime.md#call-an-update-directly).

If `WeatherRegistry` is missing, check the PSR-4 paths, run `composer dump-autoload` after changing them and repeat generation. A missing driver means that the CLI PHP binary needs PDO SQLite. The table disappears when the process exits.

To see what happens when a transaction rolls back after `flush()`, try the [Unit of Work experiment in Archetype Weather Station](https://github.com/vinogradsoft/archetype-weather-station#1-see-when-the-orm-writes-a-change). This separate Symfony application uses PostgreSQL and runs with Docker Compose.

Continue with the [mapping guide](mapping.md), [runtime guide](runtime.md) or [command reference](cli.md).
