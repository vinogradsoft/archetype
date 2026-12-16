# Mapping SQL to PHP

[Documentation](index.md) · [SQLite tutorial](getting-started.md) · [XML reference in Russian](../ru/reference/xml-mapping-reference.md)

A mapping connects a method signature, a SQL statement and the shape of its result. The [weather example](getting-started.md#map-columns-and-write-sql) shows how all three fit together.

## Choose the shape of the result

| Query | PHP contract | Mapping |
| --- | --- | --- |
| One required station | `readStation(string $code): Station` | `resultMap="StationMap"` |
| One optional station | `findStation(string $code): ?Station` | The same result map and a nullable return type |
| Several stations | `allStations(): array` | The same result map and a query that returns several rows |
| A count | `countStations(): int` | `resultType="int"` and a single column |

For a required object, a missing row raises an exception. Use a nullable return type when absence is a valid result. Choose the query's ordering and limits explicitly.

In XML, `mapper@namespace` determines the generated namespace. The fully qualified name in `mapper@interface` points to a PHP interface that Composer can load. Each statement `id` names a method on that interface.

A `resultMap` connects the column aliases in the result to properties on a PHP class. The `id` field supplies the identity key. Select every part of a composite key. Set `cast` when the driver and PHP property use different scalar types.

Use `cast="strict:int"` when the value must fit in a PHP integer. A decimal string outside that range raises an exception before it can become a different key. `strict:float` rejects non-finite results, nonzero numbers that round to zero and integer inputs that lose precision. Decimal fractions and exponent notation use normal floating-point precision. The same conversions apply to bound values in a `propertyMap`.

A scalar ID must keep its identity key after conversion. Converting `"1"` to the integer `1` is valid. Converting `"001"` to `1` raises `UnexpectedValueException`. Use string identifiers when leading zeroes are significant. This applies to each part of a composite ID.

With a discriminator, each case must use the base map's ID properties and columns in the same order. Select the discriminator column even with `default="base"`. Integer `1` and string `"1"` choose the same case. The string `"01"` remains distinct. When accessing mapped fields by reflection, the mapper uses the closest declaration, including a private field inherited from a parent.

For a `LEFT JOIN`, select all child key aliases. For an association without a key, select all mapped columns, including embedded fields. A missing alias raises an exception. An absent child sets the association to `null`, even on a previously loaded parent. Declare that property or setter parameter nullable. For embedded objects, `nullIfAll` and `nullIfAny` inspect the raw columns before casts, converters and required-field checks.

## Bind values

`#{code}` binds the value of the method's `$code` argument. In an update, `#{station.temperature}` reads a property of the `$station` argument. Keep identifiers such as table names in SQL. When a user controls the sort order, map each supported choice to a fixed SQL fragment in application code.

For conditional clauses, repeated lists and reusable SQL, see the [dynamic SQL reference](../ru/reference/dynamic-sql-reference.md). Use the [XML schema](../../resources/xsd/mapper-v1.xsd) for editor completion. Run the generator to check the mapping against actual PHP contracts.

## Declare a query with PHP attributes

To add a scalar query to the tutorial, create the interface below in a separate namespace. It reads the table created by `run.php`.

### `src/Stats/Readings.php`

```php
<?php
declare(strict_types=1);

namespace App\Stats;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\Stats')]
interface Readings
{
    #[Select(sql: 'SELECT degrees_c FROM weather_stations WHERE station_key = #{code}')]
    public function temperature(string $code): int;
}
```

Scan the directory containing the interface.

```sh
php vendor/bin/archetype codegen --in src/Stats --out var/generated
```

Append these lines to the tutorial's `run.php` and run it again. The last line should be `15`.

```php
$stats = \App\Stats\StatsRegistry::create($clients);
echo $stats->temperature('MSK-01'), PHP_EOL;
```

Use `resultType` for `int`, `float`, `string`, `bool` or `array`. A query returning `array` with `resultType: 'int'` gives a list of integers from the first column. Without an explicit result type, an `array` return type gives a list of rows.

To read objects, define the result map in XML and reference it with `#[ResultMap('StationMap')]` on the select method. Set the `xml` argument on `#[Mapper]` to a path relative to the input directory. Define each statement once. The [attribute reference](../ru/reference/attribute-mapping.md) includes a runnable example that uses XML and attributes together.

## Change a mapping

For a graph insert with `idStrategy="generated"`, leave the ID unset. The first insert must supply a scalar key or hydrate the same result map through `returning="*"` and `assignToParam`. The graph rejects an insert that returns no key. For a direct insert that may skip a row, declare a nullable key result. Use a concrete, non-nullable object parameter for key assignment and provide a writable instance property or reversible getter and setter.

Run [diagnostics and generation](cli.md) after changing column names, return types or statements. Deploy the new PHP classes with the application. If the database schema also changes, review and apply that migration separately.
