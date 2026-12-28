# Archetype

Archetype is a SQL-first ORM for PHP 8.4+ built on the Data Mapper pattern. You write SQL in XML or PHP attributes and declare a PHP interface. At build time, Archetype checks the mapping and generates the code that binds arguments, runs queries and builds objects.

> [!WARNING]
> **Pre-release software.** We test Archetype on Linux. Windows is untested and currently unsupported.
> APIs, mappings and generated code can change between commits. Use a disposable database with test data.

[Weather Station](https://github.com/vinogradsoft/archetype-weather-station) · [SQLite quick start](#try-it-locally) · [English docs](docs/en/index.md) · [На русском](docs/ru/index.md) · [Roadmap](ROADMAP.md) · [Contributing](CONTRIBUTING.md)

## See Archetype in action

What happens to a PHP object when you roll back a transaction? [Run Weather Station](https://github.com/vinogradsoft/archetype-weather-station#run-locally) with Docker Compose. Open **Developer Mode → Unit of Work → Run experiment**.

After `flush()`, both the object and the row on the same connection show `suspended`. Rollback restores the PostgreSQL row to `active`. The original PHP object still says `suspended`.

![Weather Station compares the PHP object and the PostgreSQL row before and after flush, rollback and reload.](https://raw.githubusercontent.com/vinogradsoft/archetype-weather-station/f5b97b77584ea54eeeba7f1dc94e6f5d6d475856/docs/unit-of-work-en.png)

Expand **SQL statements executed** and compare the `UPDATE` with [the station mapping](https://github.com/vinogradsoft/archetype-weather-station/blob/main/api/mappers/observations/stations.xml). In the same Symfony app, [pause the worker and replay a RabbitMQ event](https://github.com/vinogradsoft/archetype-weather-station#2-follow-a-reading-through-rabbitmq) to see why two deliveries produce one frost alert.

## A mapper in use

In the [SQLite tutorial](docs/en/getting-started.md), a single mapper connects the `degrees_c` column to the `temperature` property of a `Station`. The application calls this interface.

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

Create one `SessionContext` for the unit of work. It holds the managed objects and their original values from the first read. Here `$clients` contains the database client `$db`.

```php
use App\Weather\Station;
use App\Weather\WeatherRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

$context = new SessionContext();
$weather = WeatherRegistry::create($clients, $context);
$mappers = new MapperRegistry([Station::class => $weather], $context);
$work = new UnitOfWork($mappers, $db->getTransactionManager());

$station = $weather->readStation('MSK-01');
$station->temperature = 15;
$work->flush();
```

`readStation()` binds `'MSK-01'` to `#{code}`. The assignment changes the PHP object. When `flush()` detects the change, it uses `update="changeTemperature"` to find the SQL above. The `Station` class needs no database methods.

When upgrading from a build that injected maps on first use, [migrate the factories and regenerate all classes together](docs/en/runtime.md#upgrade-to-sessioncontext).

## Try it locally

The [SQLite example](https://github.com/vinogradsoft/archetype-examples) runs the mapper above against an in-memory database. You need PHP 8.4+, Composer 2.2+, DOM, Tokenizer and PDO SQLite. Composer installs Archetype from GitHub at the revision in the example's `composer.lock`.

```sh
git clone https://github.com/vinogradsoft/archetype-examples.git
cd archetype-examples
composer install
composer demo
```

You should see `12` and then `15`. Comment out only `$work->flush();` in [run.php](https://github.com/vinogradsoft/archetype-examples/blob/main/run.php) and run `composer demo` again. This time you get `12` twice. The script clears the managed state before the second read, so it sees the original value stored in SQLite.

Build the same application step by step [in English](docs/en/getting-started.md) or [на русском](docs/ru/tutorials/getting-started.md).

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
php bin/archetype explain --in tests/fixtures/xml/e2e --statement pageForShare --dialect mariadb
php bin/archetype codegen --in tests/fixtures/xml/e2e --out var/generated --dry-run --list
```

[`explain`](docs/en/cli.md#explain-a-mapper-statement) shows how a statement binds parameters, builds SQL and reads or writes objects. To remove obsolete classes on rebuild, use [`codegen --managed`](docs/en/cli.md#removing-obsolete-classes-on-rebuild) with a dedicated directory and the complete set of inputs.

Check the [changelog](CHANGELOG.md) before upgrading. Feedback is especially helpful when it includes the mapping, the SQL you expected and what happened instead. See [Contributing](CONTRIBUTING.md) for test instructions and [Security](SECURITY.md) for private reports.

## Further reading

Composer archives omit the guides and roadmap. [Browse the repository on GitHub](https://github.com/vinogradsoft/archetype) and select the revision shown by `composer show vinogradsoft/archetype` to match your installation.

- [Mapping SQL to PHP](docs/en/mapping.md) and the [XML schema](resources/xsd/mapper-v1.xsd)
- [Object identity, writes and transactions](docs/en/runtime.md)
- [Command line tools](docs/en/cli.md)
- [Примеры запросов, связей и транзакций на русском](docs/ru/tutorials/README.md)

Archetype is distributed under the [BSD 3-Clause License](LICENSE).
