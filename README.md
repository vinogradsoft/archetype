# Archetype

> [!WARNING]
> **Pre-release software.** Archetype is under active development. APIs, mappings and generated code can change between commits. Use a disposable database for evaluation. Avoid production data until a stable release.
>
> We test Archetype on Linux. Windows is untested and currently unsupported.

[English documentation](docs/en/index.md) · [Документация на русском](docs/ru/index.md) · [Roadmap](ROADMAP.md) · [Contributing](CONTRIBUTING.md)

Composer archives omit the guides and roadmap. [Browse the repository on GitHub](https://github.com/vinogradsoft/archetype) and select the revision shown by `composer show vinogradsoft/archetype` to match your installation.

Archetype is an experimental Data Mapper ORM for PHP 8.4+. You write the SQL and the PHP interface you want to call. At build time, Archetype checks that the two agree and generates the PHP code that binds arguments, runs queries and builds objects.

I wanted to keep ordinary PHP objects independent of the database and still be able to review the SQL that saves them. In the example below, you can trace a change to a single property all the way to its `UPDATE` statement.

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

The [weather station example](https://github.com/vinogradsoft/archetype-examples) runs in memory with SQLite. You need PHP 8.4+, Composer 2.2+, DOM, Tokenizer and PDO SQLite. Composer installs Archetype from GitHub.

```sh
git clone https://github.com/vinogradsoft/archetype-examples.git
cd archetype-examples
composer install
composer demo
```

You should see `12` and then `15`. To see what `flush()` does, comment out just that line in [run.php](https://github.com/vinogradsoft/archetype-examples/blob/main/run.php) and run `composer demo` again. The second query now reads `12` from SQLite.

The demo uses the revision in its own `composer.lock`. Older revisions with the built-in SQL gateway also require cURL. If you update it to a build that requires `SessionContext`, use the shared context shown above in `run.php` and rerun `composer demo` to regenerate the classes.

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

- [Mapping SQL to PHP](docs/en/mapping.md) and the [XML schema](resources/xsd/mapper-v1.xsd)
- [Object identity, writes and transactions](docs/en/runtime.md)
- [Command line tools](docs/en/cli.md)
- [Примеры запросов, связей и транзакций на русском](docs/ru/tutorials/README.md)

Archetype is distributed under the [BSD 3-Clause License](LICENSE).
