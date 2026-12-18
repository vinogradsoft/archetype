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

For PostgreSQL, MySQL or MariaDB, configure a [test connection](../ru/reference/diagnostics.md#подключение-к-тестовой-базе), omit `--no-sql` and add `--schema` to check column metadata. Check the two `skipped` flags and read any warnings for individual statements. The CLI uses its own connection and cannot see an in-memory SQLite database in another PHP process.

### Where the generator looks for files

`codegen` accepts a single XML file or a directory. A directory can contain XML mappings and PHP interfaces with `#[Mapper]`. To try attributes, [add a scalar query](mapping.md#declare-a-query-with-php-attributes) in `src/Stats` and scan that directory.

Specify `--out` to keep generated files separate from the input. Without it, the default is `src/` under the Composer project root. When a mapping defines named profiles, select the SQL profile with `--profile` and the relation profile with `--fetch-profile`.

## Inspect an XML merge

`codegen` and `diagnostics` merge XML in memory. `schema diff` and `schema plan` follow the same rules for each mapping directory. You can pass them the source directory directly. To inspect the merged XML and trace a query back to its source, export to a separate directory.

```sh
php vendor/bin/archetype xml:merge --in mappers --out var/merged --strict --json
```

With just `weather.xml` you should find both `readStation` and `changeTemperature` in the merged XML. In a larger project, files are processed in sorted order by their resolved paths. Within one mapper namespace a later statement replaces an earlier one with the same ID and SQL profile. Overriding `profile="pg"` leaves the default SQL intact. The `origins` report names the winning file for each variant.

Use a new directory outside the input tree for the first export. Rerun the same command after disabling a module. Its obsolete XML files disappear and queries it overrode revert to the remaining definitions. The tool checks the previous file names and SHA-256 hashes against `.archetype-xml-merge.json` before writing. If you edited an export, added another XML file or have an older export without this manifest, keep that directory, move any intended changes into your source mappings and export to a fresh directory.

Changing a `select` to an `update` is a conflict even across profiles. With `--strict`, a conflict leaves the previous XML in place and returns exit code 2. Add `--report-out var/merge-report.json` to keep the conflict details, including an empty `merged.writtenFiles` list. Always wait for a successful exit before using the export.

For a hybrid mapper, point `codegen --in` at the directory containing the PHP interface and its XML files. The path in `#[Mapper(xml: ...)]` identifies the mapper. The generator merges its XML overrides first and then adds the statements declared in PHP. The XML export alone contains no PHP attributes.

Try the [package, module and application example](../../tests/fixtures/xml/merge/weather) from a source checkout. The package defines the table, the module filters out nonpositive temperatures and the application sorts the list. The second command should report an empty `changes` array.

```sh
php bin/archetype xml:merge --in tests/fixtures/xml/merge/weather --out var/merged-xml/weather --strict --json
php bin/archetype schema diff --from-mapping tests/fixtures/xml/merge/weather --to-mapping var/merged-xml/weather --json
```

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

A structural diff between two XML directories needs no driver. To generate SQL or a plan when neither input specifies a driver, pass `--db pg` for PostgreSQL or `--db mysql` for MySQL and MariaDB. Missing, unsupported or conflicting drivers stop SQL generation with exit code `2`. For `schema apply`, use snapshots or `db`.

**A mapping directory describes the whole target schema.** A plan against a directory containing only `notes.xml` will propose dropping other tables present in the source.

For an existing application, take a fresh snapshot with `schema export`. It reads the current PostgreSQL schema or the selected MySQL or MariaDB database. Pass `--schema` to choose one explicitly. Older MySQL 8.4 exports could omit tables, and older snapshots could contain invalid integer types.

Use `schema plan` to save a plan for review. Inspect the SQL, manual steps and rollback policy before running `schema apply` against a test database. Check `schema status` afterwards to see the recorded migration.

## Inspect fixtures and caches

- To see which [fixture files](../ru/reference/schema-tools.md#как-загрузить-тестовую-строку) the loader found, run `php vendor/bin/archetype seed --in var/schema/fixtures --dry-run`. Removing `--dry-run` executes the SQL. The optional `--truncate` flag clears tables first. Use a disposable database.
- To see the available cache names, run `php vendor/bin/archetype l2-cache --bootstrap var/l2-cache.php --list`. The [cache example](../ru/reference/l2-cache-ops.md) supplies the PHP file that returns the application's `L2CacheRuntime`. The command also accepts a single `L2CacheApi`.

Only run application autoloaders, cache bootstraps and migration hooks you trust.

With `--hook-policy=repo-strict`, start a migration hook with an approved system path such as `#!/bin/sh` or `#!/usr/bin/env sh`. The operating system can provide that path through a symlink. A project-local symlink to the same interpreter is rejected.
