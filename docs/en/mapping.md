# Mapping SQL to PHP

[Documentation](index.md) · [SQLite tutorial](getting-started.md) · [XML reference in Russian](../ru/reference/xml-mapping-reference.md)

The application calls `$weather->readStation('MSK-01')` and gets a `Station` with a `temperature` property. The database knows that property as `degrees_c`. The mapping is where you connect those names.

## Follow one reading through the mapper

Keep [`weather.xml`](getting-started.md#map-columns-and-write-sql) open and follow the method in four steps.

1. **Find the method.** The `interface` attribute points to `App\Weather\Observations`, which Composer must be able to load. The statement `id="readStation"` matches the method name. The `namespace` attribute determines where the generated classes live.
2. **Bind the argument.** `#{code}` takes its value from the `$code` parameter. The driver receives `MSK-01` as a bound value.
3. **Identify the row.** The select names `StationMap` as its result map. Its `<id>` entry takes `station_key` from the row and assigns it to `Station::$code`.
4. **Fill in the other fields.** The `<result>` entry for `temperature` takes `degrees_c` and converts it to a PHP integer. If you alias that column in SQL, use the alias in the mapping.

The update goes the other way. Its argument is an object called `$station`, so `#{station.temperature}` reads the PHP property. The SQL still uses the database name `degrees_c`.

With a PHP interface, the parser checks each statement against its method signature. For example, `readStation(string $code)` accepts `#{code}`. Changing the placeholder to `#{station.code}` would require an object parameter named `$station`. The generated method keeps the PHP argument order even if the SQL mentions the parameters in a different order. Without an interface, the parser derives the arguments from the mapping.

Queries with `criteria`, `projection` or `pagination` require an interface. Declare a parameter of the type named by the corresponding ID. For example, a select with `pagination="UserPage"` can use `findUsers(UserPage $page): array`. A missing interface stops compilation before any files are written.

Declare instance methods that return by value. An inherited method follows the same rules. Use a single type such as `string` or a nullable type such as `?Station`. A union like `int|string` or an intersection like `Countable&Iterator` stops the build before it writes PHP files. The error identifies the interface, method and unsupported type.

For a method that reads an object, return the type in the result map. A method cannot return its own declaring interface, whether written as `self` or by name. The return types `static` and `never` are also unsupported.

The repository preserves parameter references, defaults and variadic arguments. For example, a call to `readMany('MSK-01', 'MSK-02')` passes two values to `readMany(string ...$codes)`. PHP collects them into an array. Use `<foreach collection="codes" item="code">` and bind each `#{code}` separately.

Use bound values for data. Keep identifiers such as table names in the SQL. For a sort order selected by a user, translate each supported choice to a fixed SQL fragment. See [dynamic SQL](../ru/reference/dynamic-sql-reference.md) for conditional clauses and lists.

### Keep SQL inside the right element

A `<choose>` needs one or more `<when>` branches and may end with one `<otherwise>`. Put SQL and CDATA inside a branch. Only whitespace and XML comments may appear between branches or inside `<bind>` and `<include>`. Move a condition shared by every branch outside `<choose>`.

Archetype joins adjacent text, CDATA and static includes before finding parameters. In `SELECT 'a<!-- note -->#{p}'`, the result is the literal string `a#{p}`. No argument is needed. Add spaces between SQL words yourself. Keep a quoted span or block comment within one branch and end a line comment with a newline before a dynamic tag.

Use `-- ` followed by comment text for portability. In `SELECT 5 --2 + #{p}`, PostgreSQL and SQLite see a comment and return 5 with no binding. MySQL and MariaDB evaluate the arithmetic expression and return 17 when `p` is 10. The method signature covers both variants. The client receives only the bindings used by its SQL.

## Filter rows for each organisation

Suppose the stations table also has `org_id`, `active` and `deleted_at` columns. Set `tenantColumn="org_id"`, `tenantParam="orgId"`, `globalFilter="active = 1"` and `softDeleteColumn="deleted_at"` on the mapper. Pass the organisation ID to each scoped method.

For a static select, code generation adds `org_id = :orgId AND active = 1 AND deleted_at IS NULL` before the outer sort and limit. Each call binds its own `orgId`. A name such as `#{scope.union}` refers to the argument's property even when the property name matches a SQL keyword. If a select uses dynamic nodes, text substitution, `withDeletedParam` or `policyScopeParam`, the generated method applies the global and soft-delete filters at execution time.

For a dynamic select, the compiler combines fixed conditions and puts parentheses around alternatives joined by `OR`. Once the method has assembled the SQL, it inserts the combined predicate in one pass. It evaluates any optional scope separately for each call.

## Choose the shape of the result

What should happen if the station doesn't exist? A lookup by a code supplied in a form might reasonably find nothing. A missing station in an import that expects every code to exist might instead signal an error. Express that choice in the return type.

| Query | PHP contract | Mapping |
| --- | --- | --- |
| One required station | `readStation(string $code): Station` | `resultMap="StationMap"` |
| One optional station | `findStation(string $code): ?Station` | The same result map and a nullable return type |
| Several stations | `allStations(): array` | The same result map and a query that returns several rows |
| A count | `countStations(): int` | `resultType="int"` and a single column |

A required object raises an exception when there is no matching row. A nullable return type lets the caller handle `null`. Specify ordering and limits in the SQL when they matter.

## Declare a query with PHP attributes

Sometimes a caller only needs a number. Add one method to the [tutorial application](getting-started.md) to read the stored temperature directly. The method uses the same table and connection as the XML mapper.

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

From the application root, scan the directory containing the new interface.

```sh
php vendor/bin/archetype codegen --in src/Stats --out var/generated
```

Append these lines to `run.php` and run `php run.php`. Leave the existing script in place so the new query can see the in-memory table.

```php
$stats = \App\Stats\StatsRegistry::create($clients);
echo $stats->temperature('MSK-01'), PHP_EOL;
```

The last line should be `15`. Try moving these two lines just above `$work->flush();`. You'll see `12` at that point, even though `$station->temperature` is already `15`. The scalar query reads the stored value. [Change tracking](runtime.md#understand-a-managed-object) explains what happens when you ask for the object again.

### Return a list or an object

For a method returning `array`, a plain select gives a list of rows. Add `resultType: 'int'` to the attribute to get a list of integers from the first column. The supported `resultType` values are `int`, `float`, `string`, `bool` and `array`.

To read objects with an attributed method, define a result map in XML. Set the `xml` argument of `#[Mapper]` to the file path relative to the input directory. Reference the map with `#[ResultMap('StationMap')]` on the method. Define each statement once. The [attribute guide](../ru/reference/attribute-mapping.md) has a complete example.

## Preserve the identity of a row

Imagine a station with the code `001`. Casting it to an integer would make it indistinguishable from `1`. Archetype rejects the conversion with `UnexpectedValueException`. Converting the string `"1"` to the integer `1` is fine because the key stays the same. Use a string for identifiers with significant leading zeroes. For a composite key, select every key column. The same rule applies to each part.

Use `cast="strict:int"` when the value must fit in a PHP integer. An out-of-range decimal string raises an exception. `strict:float` rejects non-finite results, nonzero values that round to zero and integer inputs that lose precision. Decimal fractions and exponent notation use normal floating-point precision. These conversions also apply to bound values in a `propertyMap`.

### When a join finds no related row

For a `LEFT JOIN`, the mapper needs to distinguish two cases. The query might return the child key as `NULL`, or the query might have left out the key column altogether.

- Select all child key aliases. For an association without a key, select all mapped columns, including embedded fields. A missing alias raises an exception.
- If there is no child, the mapper sets the association to `null`, even on a previously loaded parent. Declare the property or setter parameter nullable.
- For [embedded objects](../ru/reference/embeddables.md), `nullIfAll` and `nullIfAny` inspect the raw columns before casts, converters and required-field checks.

### When a column selects the class

A [discriminator](../ru/reference/inheritance-mapping.md) chooses a concrete class from a column value. Select that column even with `default="base"`. Integer `1` and string `"1"` choose the same case. The string `"01"` stays distinct.

Each case must use the base map's ID properties and columns in the same order. When accessing mapped fields by reflection, the mapper uses the closest declaration, including a private field inherited from a parent.

## Map a database-generated key

When inserting a graph with `idStrategy="generated"`, leave the ID unset. The first insert must return a scalar key or populate the same result map through `returning="*"` and `assignToParam`. The graph needs that key to save related rows. It rejects an insert that returns no key.

For a direct insert that can skip a row, declare a nullable key result. To assign a key to an argument, use a concrete, non-nullable object parameter. Provide a writable instance property or a getter and setter that can restore the previous value. See [retrieving an inserted key](runtime.md#retrieve-the-inserted-key) for a PostgreSQL example.

## Choose an UPSERT dialect

Set `upsert="pg"` for PostgreSQL or `upsert="mysql"` for MySQL and MariaDB on a static `<insert>`. Each statement selects its own dialect. Use profiles for alternate versions of one method. The runtime capability check does not translate the generated SQL.

Supply the conflict columns in `upsertConflict` and the columns to update in `upsertUpdate`. Omit `upsertUpdate` or set it to `""` to keep existing values on conflict. PostgreSQL uses `DO NOTHING`. MySQL and MariaDB assign the first conflict column to itself, which can still fire update triggers. Those servers use their unique indexes to detect conflicts.

Use `returning="id"` with `pg` to retrieve the affected key. A skipped row needs a nullable return type. Keep dynamic nodes, `${...}`, `selectKey`, `keyProperty`, `keyFromParam` and explicit conflict clauses out of inserts using the directive. Write the complete SQL yourself when you need different behavior.

## Integrate with the compiler

`MappingCompiler` collects XML and PHP attributes in a draft, checks the selected methods and their bindings, then seals the mapping and its nested objects. Compile a separate mapping for each profile. Pass the entire `CompiledMapping` returned by `compileXml()` or `compileAttributes()` to `StubGenerator::generate()` for in-memory output or `StubGenerator::write()` to write files. Repeated generation reuses its plans. Passing a mutable `MapperIr` rebuilds them. The low-level `parseString()`, `parseFile()` and `parseInto()` methods still support partial composition.

| Field | Contents |
|---|---|
| `mapper` | Checked definitions for the selected profiles |
| `sql[$id]` | SQL variants, binding sources, filters, lock clauses and the optional `selectKey` plan |
| `reads` | Result maps, criteria, projection and pagination arguments, relation loading, streaming, identity and lookup decisions |
| `writeGraph` | The helper methods and dependency order used during name validation |
| `writes` | That same graph, write operations and collection cache updates |

`WriteOperationPlanner` orders calls and assigns arguments, field masks, version checks and snapshot changes. `RelationWritePlanner` schedules reads and checks for all replacement collections before the first `unlinkByOwner` call. For direct statements, the L2 contract check returns a `DirectWritePlan` with the sources of the collection keys. A direct update that moves a child removes the obsolete snapshot. A graph write can replace the snapshot or merge just the written fields. Generated code performs these actions without loading the planners.

Both sources use `StatementBuilder`. When constructing `StatementIr` directly, pass the normalized options in `select: new SelectOptionsIr(...)` or `insert: new InsertOptionsIr(...)`. Existing getters read the same values. When an option combination fails, check the reported statement ID and the source file of that variant.

For a cached collection, `StatementAnalyzer` identifies assigned columns and predicates that hold in every supported branch. `CollectionKeyResolver` maps these facts to PHP properties and database columns. The validator and write planner share the same analysis for each generated mapper. For a read, `SelectFilterPlanner` determines which filters can be applied after assigning parameter names at build time.

`TemplateRenderer` reads each bundled template once per instance. A custom template directory can override [the collection cache fragment](../../src/Codegen/Generator/templates/collection_cache.php.tpl). Existing directories without that fragment use the bundled version.

## Check a change

Use the [XML schema](../../resources/xsd/mapper-v1.xsd) for editor completion. After changing a statement, a column alias or a PHP signature, [check the mapping and regenerate](cli.md). Deploy the generated classes with the application. If the database schema also changes, review and apply the migration separately.
