# Command line tools

[Documentation](index.md) · [Russian command reference](../ru/reference/cli-reference.md)

Run `php vendor/bin/archetype list` in an application installed with Composer. From a checkout of the library itself, use `php bin/archetype list`. Add `--help` to a command for its full set of options.

## Check and generate a mapper

From the [SQLite tutorial](getting-started.md) directory, run

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict --json
php vendor/bin/archetype codegen --in mappers --out var/generated --list --dry-run
php vendor/bin/archetype codegen --in mappers --out var/generated
```

`diagnostics` reads XML. With `--no-sql` it can check the mapping offline. With a configured test connection it can also check SQL, and `--schema` requests metadata checks. Inspect the JSON report for skipped checks. `--strict` stops on the first error.

`codegen` accepts an XML file or a directory. A directory can contain XML mappings and PHP interfaces with `#[Mapper]`. Choose an output directory explicitly. The default is `src` under the Composer project root. Keep generated files outside the directory scanned for PHP interfaces. Use `--profile` or `--fetch-profile` when selecting named SQL or relation profiles at generation time.

## Inspect an XML merge

```sh
php vendor/bin/archetype xml:merge --in mappers --out var/merged --strict --json
```

Use a separate output directory to inspect the merged XML and diagnose conflicting overrides. [Merge rules and examples](../ru/reference/xml-merge.md) describe the input format.

## Inspect a schema change

Given two exported snapshots, preview the SQL without running a migration.

```sh
php vendor/bin/archetype schema diff --from before.json --to after.json --sql
```

Use `schema export` to capture a PostgreSQL or MySQL schema and `schema plan` to prepare a migration. An intentionally empty snapshot contains `{"tables":{}}`. Review the SQL, manual steps and rollback policy before using `schema apply`. Use `schema status` to inspect recorded migrations. The [schema reference](../ru/reference/schema-tools.md) explains database settings and review options.

## Inspect fixtures and caches

- `php vendor/bin/archetype seed --in fixtures --dry-run` lists the SQL input files. Without `--dry-run` this command executes SQL. The optional `--truncate` flag clears tables first. Use a disposable database for fixtures.
- `php vendor/bin/archetype l2-cache --bootstrap cache.php --list` loads an application bootstrap that returns an `L2CacheRuntime` and lists its entries. [Cache operations](../ru/reference/l2-cache-ops.md) describes how to select regions.

Only run application autoloaders, cache bootstraps and migration hooks you trust.
