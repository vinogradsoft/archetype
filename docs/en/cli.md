# Command line tools

[Documentation](index.md) · [Russian command reference](../ru/reference/cli-reference.md)

Run these examples from the `weather/` application in the [SQLite tutorial](getting-started.md). The application uses `php vendor/bin/archetype`. In a checkout of the library itself, use `php bin/archetype` instead. Run `list` to see all commands, or `help codegen` for one command's options.

## Check and generate a mapper

Suppose you just renamed `readStation()`. You need the same name in the PHP interface and the XML statement. Before replacing the generated PHP files, run these two checks.

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict --json
php vendor/bin/archetype codegen --in mappers --out var/generated --list --dry-run
```

1. Read the JSON report. With just `weather.xml` you should see `parse.parsed` equal to `1` and `status` equal to `ok`. The `--strict` flag stops the check on the first error.
2. Look at the file list. You should see the weather mapper and its registry under `App/Weather`. A dry run leaves the existing files in place.

**What did that check?** The first command reads XML offline. With `--no-sql`, both `sql.skipped` and `schema.skipped` are true. SQL can still refer to a column that doesn't exist. To check the query in this example, run the application against the SQLite table it creates.

```sh
php vendor/bin/archetype codegen --in mappers --out var/generated
php run.php
```

If you renamed a method, update its callers in `run.php` as well. You should still see `12` followed by `15`.

With an interface, both commands check for a statement for every method, including inherited ones, in the selected profile or its fallback. Diagnostics reads XML only. To check a mapper that also uses PHP attributes, run `codegen --dry-run` on the directory containing the interface.

For PostgreSQL, MySQL or MariaDB, configure a [test connection](../ru/reference/diagnostics.md#подключение-к-тестовой-базе), omit `--no-sql` and add `--schema` to check column metadata. Check the two `skipped` flags and read any warnings for individual statements. The CLI uses its own connection and cannot see an in-memory SQLite database in another PHP process.

Diagnostics and code generation share a plan for each statement. Even with `--no-sql`, diagnostics reports a cached collection update that cannot identify its previous owner. The error names the statement and relation. With `--strict`, the first error stops the check. Without it, diagnostics continues with the other mappers.

The SQL check prepares static statements without executing them. This includes fixed filters, lock clauses and a separate static `selectKey`. For example, `#{user.id}` and `#{user__id}` become `:user__id_1` and `:user__id` in both the check and the generated method. Look in `sql.warnings` for queries that depend on dynamic SQL, text substitution, criteria, projection, pagination, `withDeletedParam` or `policyScopeParam`. Test those queries with representative arguments against the target database.

### Find a duplicate field

In the [two-file example](../../tests/fixtures/xml/merge/duplicate-column), `01.xml` selects `1 AS id, 2 AS t`. In `02.xml`, both the identifier and the temperature read from `id`. The first entry in `parse.errors` from `diagnostics --strict --no-sql --json` points to the second declaration.

```text
[parse] /app/mappers/02.xml:4: Duplicate resultMap column: id (Station.temperature)
```

Open line 4 of the original `02.xml`. In the `Station` result map, change the field to `<result property="temperature" column="t"/>`. The line number stays the same if you add lines to `01.xml`. For this error, `diagnostics` exits with code 2. Both `codegen --dry-run` and `explain --statement read` exit with code 1 and show the same location and reason without the `[parse]` prefix.

When merging inputs, a later `resultMap`, `sql` fragment or statement of the same kind and profile can replace an earlier definition. For definitions such as `criteria`, the second occurrence of the same ID is an error even if there is a third. A conflict between a PHP attribute and an XML statement identifies the interface and method.

If a merged mapper has a `namespace`, its `mapper` entry in `origins` points to the last file that supplied the attribute. A later fragment grouped by `interface` alone preserves that location. For an invalid namespace, the CLI reports the file and line of the original `<mapper>`.

### Where the generator looks for files

Pass an XML file or directory with `--in`. Repeat the option to choose the order. A directory can contain XML mappings and PHP interfaces with `#[Mapper]`. To try attributes, [add a scalar query](mapping.md#declare-a-query-with-php-attributes) in `src/Stats` and scan that directory.

Specify `--out` to keep generated files separate from the input. Without it, the default is `src/` under the Composer project root. When a mapping defines named profiles, select the SQL profile with `--profile` and the relation profile with `--fetch-profile`.

### Targeting one database

Use `--dialect pg`, `mysql`, `mariadb` or `sqlite` when every statement in a build uses that database. Pass the same option to `diagnostics` and `codegen`. Rebuild when the target changes. Keep the default `auto` for mixed connections.

`--profile` selects the statement definition. The dialect determines how the compiler handles quoting, comments, bindings and locks. For example, PostgreSQL treats the tail of `SELECT 5 --2 + #{p}` as a comment. MySQL evaluates the expression with `:p`. Both builds keep the same PHP signature and emit only the selected branch.

If `auto` reports a nested block comment, remove the inner comment delimiters or use `--dialect pg` for `diagnostics`, `explain` and `codegen`. Regenerate the full set of classes. In `SELECT 5 /* a /* b */ #{ghost} */ + #{n}`, `explain` shows only `:n` as a binding. When preparing the SQL, `PdoClient` replaces the inner delimiters with spaces so PDO skips the whole block. The mapper and the statement cache retain the original SQL.

SQLite treats `[limit]` and `[#{id}]` as quoted column names. PostgreSQL can use `[#{id}]` as an array subscript. In `auto`, arguments may include inputs needed by any variant. The generated method binds only the values used by the selected SQL. Use `--dialect sqlite` for a mapper dedicated to SQLite so a quoted placeholder never adds an argument. For `textSubstitution="raw"`, automatic selection also applies to a nested query supplied at runtime.

The selected quoting rules also apply when the mapper adds filters, projections, ordering, pagination and row locks. For an `upsert` the insert directive selects the syntax before the compiler reads any placeholders, including those in `<include>` fragments.

In SQLite and ordinary PostgreSQL strings, the backslash before the closing quote in `SELECT 'C:\', #{id}` belongs to the value. PostgreSQL `E'…'` strings and default MySQL and MariaDB strings use backslash escapes. For `NO_BACKSLASH_ESCAPES`, bind such values as parameters. If `auto` sees an unterminated literal under one of the escaping rules, select an explicit target in all three commands or use `#{path}`. For PostgreSQL, the compiler can emit an equivalent `E'…'` literal for a dollar-quoted body so PDO can still recognize the following placeholder.

Use `upsert="pg"` for the generated `ON CONFLICT` form on PostgreSQL and SQLite, and `upsert="mysql"` for MySQL and MariaDB. An incompatible directive, a SQLite row lock or MySQL `returning` fails at compile time. The driver still checks features at runtime. Test your own SQL on the target server. CLI diagnostics uses the matching PostgreSQL or MySQL connection settings when available. For SQLite, run the generated mapper against your application's test database.

### Removing obsolete classes on rebuild

By default, `codegen` replaces the requested paths, including any manual edits there, and keeps other files. This lets you generate modules one at a time. Both modes parse the generated PHP and check destinations before writing, skip unchanged files and roll back failed replacements.

To remove obsolete classes when you rename a mapper or disable a module, start with a fresh, dedicated directory outside the inputs. Pass **all active inputs together** on every managed build. For example, to disable an alerts module after the first build, run

```sh
php vendor/bin/archetype codegen --in mappers --in modules/alerts --managed --out var/compiled
php vendor/bin/archetype codegen --in mappers --managed --out var/compiled --dry-run --list
php vendor/bin/archetype codegen --in mappers --managed --out var/compiled
```

The preview shows `create`, `update`, `keep` and `remove` without writing anything. Point Composer at the directory you deploy. Keep `.archetype-codegen.json` with the PHP files. A modified, missing, linked or unexpected file stops the build. Review the difference or build in a fresh directory. Additive writes into managed output are blocked.

If you call `AggregateOrder::apply()`, check its class name with `--dry-run --list` when the set of mappers changes. Both modes use the common namespace prefix of the current invocation. Building `App\Weather` and `App\User` together produces `App\Generated\AggregateOrder`. Building just `App\Weather` produces `App\Weather\Generated\AggregateOrder`.

For inputs containing PHP, make sure all PHP files parse and Composer can load each interface with attributes. A managed build checks this even during a dry run, so a missing autoload entry cannot silently remove generated classes.

Readers can see intermediate states across files. For live applications, build a separate release and switch after success. If `.archetype-codegen.tmp` remains after an interruption, check for another writer. Preserve the directory for inspection, including the original paths under `old/`, and rebuild in a fresh location.

## Explain a mapper statement

Inspect the selected source, bindings and object mapping before generating PHP. In the SQLite example, `readStation` binds the method argument `code` to `:code` and reads a `Station` using `StationMap`.

```sh
php vendor/bin/archetype explain --in mappers --statement readStation
php vendor/bin/archetype explain --in mappers --statement readStation --dialect sqlite --json
```

Use the same ordered inputs, SQL profile, fetch profile and target as `codegen`. The command compiles the entire input, including attributes and hybrid mappings. If several mappers declare the same ID, add `--namespace 'App\Weather'`. An unknown or ambiguous ID exits with code `2`.

In JSON, `source` identifies the winning XML definition or PHP method. Compare `requestedProfile` with `profile` to spot a fallback. Check `inputs` for each path, its source, root, declared type and access strategy. A loop-local name also has a `scope`. For `user.id`, a selected getter appears under `method`. Each entry in `variants` gives the SQL and binding sources. When the final shape depends on the call, `sql` is `null`. Check `runtime` and the template or dynamic nodes. Loop placeholders depend on the actual items. The report also covers policies, identity tracking, relation loading, caches, write order and any separate `selectKey`. Lazy relations include the proxy class, loader and collection reset strategy when applicable.

Check `result` alongside `returnType` and `allowsNull`. For example, `rows` means a list of raw rows and `returningKey` means the first column of the returned row supplies the key. If the final clause depends on the arguments, `deferred.returning` in the variant shows which columns will be requested after the SQL is assembled.

The command writes no classes and opens no database connection. It shows the mapper compiler's decisions. Use `diagnostics` for driver checks and the database's own tools for execution plans. The optional `--schema` check uses the selected static SQL, including columns added by insert policies.

## Inspect an XML merge

`codegen` and `diagnostics` merge XML in memory. To inspect the merged XML and trace a query back to its source, pass the same inputs to `xml:merge` and export to a separate directory.

```sh
php vendor/bin/archetype xml:merge --in mappers --out var/merged --strict --json
```

With just `weather.xml` you should find both `readStation` and `changeTemperature` in the merged XML. Within one mapper namespace, a later statement replaces an earlier one with the same operation, ID and SQL profile. Overriding `profile="pg"` leaves the default SQL intact.

If your application orders modules by dependency, supply their paths in that order. Archetype processes `--in` arguments from left to right. It sorts resolved paths within each directory. If several arguments include the same resolved file, it applies once at its last position. The JSON report shows the arguments in `input.paths`, the effective sequence in `input.files` and the winning file for each definition in `origins`.

Use a new directory separate from all input trees for the first export. Rerun the command after removing a disabled module from the inputs. Its obsolete XML files disappear and queries it overrode revert to the remaining definitions. The tool checks the previous file names and SHA-256 hashes against `.archetype-xml-merge.json` before writing. If you edited an export, added another XML file or have an older export without this manifest, keep that directory, move any intended changes into your source mappings and export to a fresh directory.

Changing a `select` to an `update` is a conflict even across profiles. With `--strict`, a conflict leaves the previous XML in place and returns exit code 2. Add `--report-out var/merge-report.json` to keep the conflict details, including an empty `merged.writtenFiles` list. Always wait for a successful exit before using the export.

For a hybrid mapper, the path in `#[Mapper(xml: ...)]` is relative to the `--in` directory where the generator found the PHP interface. Later inputs can override its XML. The generator merges the XML first and then adds the statements declared in PHP. A result map can therefore set `update="changeTemperature"` when `changeTemperature()` carries `#[Update]` in the interface. Declare each statement once. The XML export alone contains no PHP attributes.

Try the [package, module and application example](../../tests/fixtures/xml/merge/weather) from a source checkout. The package defines the table, the module filters out nonpositive temperatures and the application sorts the list. The second command should report an empty `changes` array.

```sh
maps=tests/fixtures/xml/merge/weather
php bin/archetype xml:merge --in "$maps/10-package" --in "$maps/20-module" --in "$maps/30-app/stations.xml" --out var/merged-xml/weather --strict --json
php bin/archetype schema diff --from-mapping "$maps" --to-mapping var/merged-xml/weather --json
```

Try moving `--in "$maps/10-package"` to the end. The package now supplies both the filter and the sort order. Look up `scope` and `stations` in `origins` to confirm.

## Preview a schema change

Suppose you want to record notes about a station. The [schema walkthrough](../ru/reference/schema-tools.md#сравнение-без-подключения-к-базе) provides two complete files. Save them as `var/schema/before.json` and `var/schema/after.json`. The first describes an empty database. The second adds `station_notes`.

```sh
php vendor/bin/archetype schema diff --from var/schema/before.json --to var/schema/after.json --sql --show-rollback
```

This preview needs no server. Look for `CREATE TABLE` in the forward SQL and `DROP TABLE` in the rollback. Dropping the table would also delete any notes added since the migration.

If your XML already describes the columns, you can use it as either side of a diff or plan. Save the [notes mapping](../ru/reference/schema-tools.md#как-сравнить-снимок-с-маппингом) in `var/schema/mapping/notes.xml` and run the following command.

```sh
php vendor/bin/archetype schema plan --from var/schema/before.json --to-mapping var/schema/mapping --json --pretty
```

Under `plan.migration`, check that `driver` matches the snapshot and that `statements.up` creates `station_notes` and `statements.down` drops it. The plan uses the target schema name when present, then the source name. You can override it with `--schema`. The SQL uses unqualified table names.

For `schema diff` and `schema plan`, repeat `--from-mapping` and `--to-mapping` independently. Each side uses the same file and directory order as `codegen`. A structural diff between XML mappings needs no driver. To generate SQL or a plan when neither input specifies a driver, pass `--db pg` for PostgreSQL or `--db mysql` for MySQL and MariaDB. Missing, unsupported or conflicting drivers stop SQL generation with exit code `2`. For `schema apply`, use snapshots or `db`.

**The combined target mappings describe the whole target schema.** A plan against only `notes.xml` will propose dropping other tables present in the source.

For an existing application, take a fresh snapshot with `schema export`. It reads the current PostgreSQL schema or the selected MySQL or MariaDB database. Pass `--schema` to choose one explicitly. Older MySQL 8.4 exports could omit tables, and older snapshots could contain invalid integer types.

Use `schema plan` to save a plan for review. Inspect the SQL, manual steps and rollback policy before running `schema apply` against a test database. Check `schema status` afterwards to see the recorded migration.

### Add an index and a foreign key

Use the [two station snapshots](../ru/reference/schema-tools.md#таблица-с-индексом-и-внешним-ключом) to try this offline. Save the first JSON block as `var/schema/stations.json` and the second as `var/schema/stations-with-notes.json`. Both include the parent table, `stations`. Use `--db mysql` for MySQL or MariaDB.

```sh
php vendor/bin/archetype schema diff --from var/schema/stations.json --to var/schema/stations-with-notes.json --db pg --sql --show-rollback
```

Expect three statements. The first creates `notes` with its primary key. The second creates `ix_notes_station` for lookups by station. The third adds `fk_notes_station` so the database rejects a note for a missing station. Rollback drops `notes` and its rows, leaving `stations` intact. The index and foreign key both require review (`recheck`). A second run would reuse their names, so `--idempotent-strict` blocks the plan.

In a composite foreign key, each entry in `columns` references the entry at the same position in `refColumns`. The generator creates all tables and indexes before adding foreign keys, even when two tables reference each other. It removes the links between those tables before dropping both. For InnoDB, the plan includes a supporting index if no existing key starts with the child columns in order.

XML supports `<index name="ix_notes_station" columns="station_id"/>` inside a `resultMap` with a table and a mapped `station_id` column. **To keep foreign keys, include them in a target JSON snapshot.** An XML target has no foreign keys, so a diff from a database with constraints can propose dropping them.

After upgrading, export the current schema and rebuild pending plans. Older plans could omit indexes and foreign keys on new tables. Older PostgreSQL exports could also mispair composite keys or miss references to unique indexes. If you already ran a migration, compare the actual database with your target and review only the remaining changes.

## Inspect fixtures and caches

- To see which [fixture files](../ru/reference/schema-tools.md#как-загрузить-тестовую-строку) the loader found, run `php vendor/bin/archetype seed --in var/schema/fixtures --dry-run`. Removing `--dry-run` executes the SQL. The optional `--truncate` flag clears tables first. Use a disposable database.
- To see the available cache names, run `php vendor/bin/archetype l2-cache --bootstrap var/l2-cache.php --list`. The [cache example](../ru/reference/l2-cache-ops.md) supplies the PHP file that returns the application's `L2CacheRuntime`. The command also accepts a single `L2CacheApi`.

Only run application autoloaders, cache bootstraps and migration hooks you trust.

With `--hook-policy=repo-strict`, start a migration hook with an approved system path such as `#!/bin/sh` or `#!/usr/bin/env sh`. The operating system can provide that path through a symlink. A project-local symlink to the same interpreter is rejected.
