# Archetype

[English documentation](docs/en/index.md) · [Документация на русском](docs/ru/index.md) · [Contributing](CONTRIBUTING.md)

Archetype is a Data Mapper for PHP 8.4+. You write SQL and a typed PHP interface. At build time, Archetype checks the mapping and generates the classes that bind parameters, run queries and turn rows into objects.

## A mapper in use

A weather station reports a temperature in a column called `degrees_c`. The application works with `Station::$temperature`. This excerpt from the [SQLite tutorial](docs/en/getting-started.md) connects the two.

```xml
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
```

```php
$station = $weather->readStation('MSK-01');
$station->temperature = 15;
$work->flush();
```

`#{code}` binds the method argument. The `id` mapping identifies the station, and `update` tells the unit of work which statement writes its changes.

[Run the complete example](docs/en/getting-started.md) with PDO SQLite. It creates its own table in memory, reads `12`, writes `15` and reads the new value back on the same connection.

## Use Archetype in an application

You need PHP 8.4 or later, Composer 2.2 or later, DOM, cURL, PDO and a driver for the database you use. OPcache is recommended in production.

If your Composer repository provides the package, install it in the application directory.

```sh
composer require vinogradsoft/archetype
```

Working from a checkout? The [installation steps](docs/en/getting-started.md#create-an-application) cover a local Composer path repository.

Once you have a mapping directory and an autoloadable interface, run

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

Configure Composer to load the generated classes and repeat generation when you change a contract. Your application owns its tables and migrations.

## Work on the library

From a source checkout, preview generation using the repository's test mappings. These commands require no database server.

```sh
composer install
php bin/archetype codegen --in tests/fixtures/xml/e2e --out var/generated --dry-run
```

See the [contributor guide](CONTRIBUTING.md) for the test suites and package checks. The separate `archetype-examples` project contains a starter application, integrations and benchmarks.

## Reference

- [Mapping SQL to PHP](docs/en/mapping.md) and the [XML schema](resources/xsd/mapper-v1.xsd)
- [Identity, writes and transactions](docs/en/runtime.md)
- [Command line tools](docs/en/cli.md)
- [Changes](CHANGELOG.md) and [private security reports](SECURITY.md)

Archetype is distributed under the [BSD 3-Clause License](LICENSE).
