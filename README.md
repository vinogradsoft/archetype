# Archetype

[English documentation](docs/en/index.md) · [Документация на русском](docs/ru/index.md) · [Contributing](CONTRIBUTING.md)

Archetype is an experimental Data Mapper ORM for PHP 8.4+. You write the SQL and the PHP interface you want to call. At build time, Archetype checks that the two agree and generates the PHP code that binds arguments, runs queries and builds objects.

The project grew out of an idea I liked in MyBatis. You can read a query in one place and see exactly what the database will do. I wanted to keep that experience in PHP while letting ordinary PHP objects participate in change tracking and transactions.

## A mapper in use

Suppose an existing database stores temperatures in `degrees_c`. The application calls that property `temperature`. Here is the interface from the [SQLite tutorial](docs/en/getting-started.md).

```php
interface Observations
{
    public function readStation(string $code): Station;
    public function changeTemperature(Station $station): void;
}
```

Each method has a statement with the same name. The result map tells Archetype how to recognise a station and where to put the value it reads.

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

With the generated mapper and its unit of work connected to the same database, the application can edit the station directly.

```php
$station = $weather->readStation('MSK-01');
$station->temperature = 15;
$work->flush();
```

`readStation()` binds `'MSK-01'` to `#{code}`. The assignment changes the PHP object. When `flush()` detects the change, it uses `update="changeTemperature"` to find the SQL above. The `Station` class needs no database methods.

## Try it locally

[Build the example in English](docs/en/getting-started.md) or [пройдите пример на русском](docs/ru/tutorials/getting-started.md). The script creates its own table in memory, reads `12`, writes `15` and reads the new value back. You'll need PHP 8.4+, Composer 2.2+, DOM, cURL and PDO SQLite.

If you cloned this repository, put the example application in a **separate directory** next to `archetype/`. The tutorial shows how to install the checkout through a Composer path repository. If your Composer repository already provides the package, use `composer require vinogradsoft/archetype` in the application directory.

## Use Archetype in an application

Start with a query you already use. Describe the arguments and return type in an interface, then [map the result](docs/en/mapping.md) using XML or PHP attributes. Once Composer can load your interface, run these commands from the application root.

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

The first command checks the mapping without connecting to a database. The second writes ordinary PHP files you can inspect. [Configure autoloading](docs/en/getting-started.md#create-an-application) for those files and regenerate them whenever you change a mapping or interface. Your application owns its tables and migrations.

## Work on the library

To see what the generator would produce, run the following from **this repository**. The preview uses the test mappings and needs no database server.

```sh
composer install
php bin/archetype codegen --in tests/fixtures/xml/e2e --out var/generated --dry-run --list
```

Archetype is under active development. Check the [changelog](CHANGELOG.md) before upgrading. Feedback is especially helpful when it includes the mapping, the SQL you expected and what happened instead. See [Contributing](CONTRIBUTING.md) for test instructions and [Security](SECURITY.md) for private reports.

## Further reading

- [Mapping SQL to PHP](docs/en/mapping.md) and the [XML schema](resources/xsd/mapper-v1.xsd)
- [Object identity, writes and transactions](docs/en/runtime.md)
- [Command line tools](docs/en/cli.md)
- [Примеры запросов, связей и транзакций на русском](docs/ru/tutorials/README.md)

The separate `archetype-examples` project contains a starter application, integrations and benchmarks.

Archetype is distributed under the [BSD 3-Clause License](LICENSE).
