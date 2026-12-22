# Command line tools

[Documentation](index.md) · [Russian command reference](../ru/reference/cli-reference.md)

Run these examples from the `weather/` application in the [SQLite tutorial](getting-started.md). The application uses `php vendor/bin/archetype`. In a checkout of the library itself, use `php bin/archetype` instead. Run `list` to see all commands, or `help codegen` for one command's options.

## Check and generate a mapper

Suppose you just renamed `readStation()`. You need the same name in the PHP interface and the XML statement. Before replacing the generated PHP files, run these two checks.

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict --json
php vendor/bin/archetype codegen --in mappers --out var/generated --list --dry-run
```

1. Read the JSON report. With just `weather.xml` you should see `parse.parsed` equal to `1` and `status` equal to `ok`. With `--strict`, a parse error stops the command before either database check.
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

### Check a write against the database

Suppose the PostgreSQL table `public.t` has only `id` and `note`. Save this as `mappers/notes.xml` and configure the PostgreSQL [test connection](../ru/reference/diagnostics.md#подключение-к-тестовой-базе).

```xml
<mapper namespace="Notes">
  <update id="change">UPDATE t SET note = 'ok where needed', tag = 7 WHERE id = 1</update>
</mapper>
```

```sh
php vendor/bin/archetype diagnostics --in mappers/notes.xml --dialect pg --schema --no-sql --strict --json
```

Expect exit code `2` and `[Notes] update change: unknown column 'tag' in public.t` in `schema.errors`. Replace the assignments with `note = 'color=red'` and run it again. The exit code is `0`. Both `where` and `color=red` belong to the string values.

`--schema` checks the target of a simple `INSERT`, `UPDATE` or `DELETE`, the explicit insert columns and the left sides of assignments in `SET`. Use a qualified name if the table is outside `current_schema()` or `DATABASE()`. For a `SELECT`, a complex write or SQL that depends on arguments, read `schema.warnings` to see what was skipped. A failed metadata query is an error.

Diagnostics uses the connected database's dialect. For a build that must identify a previous collection owner, set `--dialect` if the target depends on the dialect. In `UPDATE IGNORE t`, MySQL updates `t`. PostgreSQL can read `ignore` as the table and `t` as its alias. The compiler leaves ambiguous targets unresolved in `auto`.

Omit `--no-sql` to run both checks. With `--strict` each stops at its own first error. For example, PDO PostgreSQL may defer preparation until execution, so `sql.errors` can be empty even with a missing column. Neither check executes the write.

Diagnostics reads only `ARCHETYPE_TEST_*`. In `auto`, a complete PostgreSQL configuration takes priority. A MySQL socket overrides the host and port. Missing settings can skip the check. A configured connection that fails to open exits with `40` before the JSON report. A value of `0` counts as supplied, including in a password. For `schema` and `seed`, each nonempty `ARCHETYPE_SCHEMA_*` setting overrides its test counterpart.

### Find a duplicate field

In the [two-file example](../../tests/fixtures/xml/merge/duplicate-column), `01.xml` selects `1 AS id, 2 AS t`. In `02.xml`, both the identifier and the temperature read from `id`. The first entry in `parse.errors` from `diagnostics --strict --no-sql --json` points to the second declaration.

```text
[parse] /app/mappers/02.xml:4: Duplicate resultMap column: id (Station.temperature)
```

Open line 4 of the original `02.xml`. In the `Station` result map, change the field to `<result property="temperature" column="t"/>`. The line number stays the same if you add lines to `01.xml`. For this error, `diagnostics` exits with code 2. Both `codegen --dry-run` and `explain --statement read` exit with code 1 and show the same location and reason without the `[parse]` prefix.

An unknown reference such as `01.xml:2: select 'read': Unknown resultMap id: Unknown` identifies the statement even if several share one line. For PHP attributes, look for the interface and method in the compiler error.

When merging inputs, a later `resultMap`, `sql` fragment or statement of the same kind and profile can replace an earlier definition. For definitions such as `criteria`, the second occurrence of the same ID is an error even if there is a third. A conflict between a PHP attribute and an XML statement identifies the interface and method.

If a merged mapper has a `namespace`, its `mapper` entry in `origins` points to the last file that supplied the attribute. A later fragment grouped by `interface` alone preserves that location. For an invalid namespace, the CLI reports the file and line of the original `<mapper>`.

### Where the generator looks for files

Use local filesystem paths. The compiler and tools reject stream URIs such as `file://` and `https://`, network shares and names containing a null byte. Pass the local path itself even if `allow_url_fopen` is enabled. A directory passed explicitly sets the search root. Discovered XML files, relative XML references in `#[Mapper]` and SQL fixtures must resolve within their respective roots. An explicitly selected file can live outside the checkout. Autoload files, bootstraps and hooks have their own policies and must be trusted PHP or executable code.

`--autoload-policy` and `--bootstrap-policy` default to `repo`. The resolved PHP file must stay inside the Composer project root, even through a symlink. Use `any` only for a trusted local file elsewhere. Policy names ignore case and surrounding whitespace. An unknown autoload policy returns `1`, an unknown bootstrap policy returns `2`. An autoload file is optional. The L2 bootstrap must exist.

The compiler and merger parse mapper XML without fetching the editor schema or resolving external entities. A `DOCTYPE` is rejected. The default limit is 10 MiB per XML input. Set `ARCHETYPE_MAPPER_MAX_XML_BYTES` to a positive byte count to change it.

Pass an XML file or directory with `--in`. Repeat the option to choose the order. A directory can contain XML mappings and PHP interfaces with `#[Mapper]`. To try attributes, [add a scalar query](mapping.md#declare-a-query-with-php-attributes) in `src/Stats` and scan that directory.

An explicit file always goes to the XML parser, whatever its extension. For an attribute mapper in `src/Stats/Readings.php`, make the interface autoloadable and run `codegen --in src/Stats` or `explain --in src/Stats --statement temperature`. If a file looks like PHP and XML parsing fails, these commands suggest the directory. The CLI never executes a file just because it was passed to `--in`. `diagnostics`, `xml:merge` and schema mapping inputs accept XML only.

Specify `--out` to keep generated files separate from the input. Without it, the default is `src/` under the Composer project root. When a mapping defines named profiles, select the SQL profile with `--profile` and the relation profile with `--fetch-profile`.

### Targeting one database

Use `--dialect pg`, `mysql`, `mariadb` or `sqlite` when every statement in a build uses that database. Pass the same option to `diagnostics` and `codegen`. Rebuild when the target changes. Keep the default `auto` for mixed connections.

`--profile` selects the statement definition. The dialect determines how the compiler handles quoting, comments, bindings and locks. For example, PostgreSQL treats the tail of `SELECT 5 --2 + #{p}` as a comment. MySQL evaluates the expression with `:p`. Both builds keep the same PHP signature and emit only the selected branch.

If `auto` reports a nested block comment, remove the inner comment delimiters or use `--dialect pg` for `diagnostics`, `explain` and `codegen`. Regenerate the full set of classes. In `SELECT 5 /* a /* b */ #{ghost} */ + #{n}`, `explain` shows only `:n` as a binding. When preparing the SQL, `PdoClient` replaces the inner delimiters with spaces so PDO skips the whole block. The mapper and the statement cache retain the original SQL.

SQLite treats `[limit]` and `[#{id}]` as quoted column names. PostgreSQL can use `[#{id}]` as an array subscript. In `auto`, arguments may include inputs needed by any variant. The generated method binds only the values used by the selected SQL. Use `--dialect sqlite` for a mapper dedicated to SQLite so a quoted placeholder never adds an argument. For `textSubstitution="raw"`, automatic selection also applies to a nested query supplied at runtime.

An error such as `Cannot locate WHERE in ambiguous sqlite SQL` can appear in `auto` for a PostgreSQL array slice like `(ARRAY[1,2,3])[1:array_length(ARRAY[7],1)]`. SQLite ends a bracketed identifier at the first `]`. The compiler stops if it cannot place a required filter such as `tenant_id = :tenantId`. For a PostgreSQL build, run `diagnostics`, `explain` and `codegen` with `--dialect pg`. Check the WHERE clause and its bindings in `explain` before deploying the regenerated classes.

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

`codegen` and `xml:merge` preserve the existing file permission bits on replacement, including the manifest and any XML merge report. If installation fails, each command tries to restore every backup. `Incomplete rollback` (exit `30`) lists outstanding paths and their backups. Check those files before retrying. `Published files but ...` means installation succeeded and cleanup failed. In either case, keep the staging directory until you have accounted for its contents.

## Explain a mapper statement

Inspect the selected source, bindings and object mapping before generating PHP. In the SQLite example, `readStation` binds the method argument `code` to `:code` and reads a `Station` using `StationMap`.

```sh
php vendor/bin/archetype explain --in mappers --statement readStation
php vendor/bin/archetype explain --in mappers --statement readStation --dialect sqlite --json
```

Use the same ordered inputs, SQL profile, fetch profile and target as `codegen`. The command compiles the entire input, including attributes and hybrid mappings. If several mappers declare the same ID, add `--namespace 'App\Weather'`. An unknown or ambiguous ID exits with code `2`.

In JSON, `source` identifies the winning XML definition or PHP method. Compare `requestedProfile` with `profile` to spot a fallback. Check `inputs` for each path, its source, root, declared type and access strategy. A loop-local name also has a `scope`. For `user.id`, a selected getter appears under `method`. Each entry in `variants` gives the SQL and binding sources. When the final shape depends on the call, `sql` is `null`. Check `runtime` and the template or dynamic nodes. Loop placeholders depend on the actual items. The report also covers policies, identity tracking, relation loading, caches, write order and any separate `selectKey`. Lazy relations include the proxy class, loader and collection reset strategy when applicable.

Check `result` alongside `returnType` and `allowsNull`. For example, `rows` means a list of raw rows and `returningKey` means the first column of the returned row supplies the key. If the final clause depends on the arguments, `deferred.returning` in the variant shows which columns will be requested after the SQL is assembled.

Run `php vendor/bin/archetype explain --in mappers --statement changeTemperature --json` to inspect `write.singleRowUpdate`. It lists the result map, entity argument, key bindings, property bindings and whether a field mask applies. If absent, a [direct call](runtime.md#call-an-update-directly) cannot confirm the edit. The graph's snapshot action is reported separately in `write.writeGraph`.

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

The JSON report is staged next to its destination and replaced last. If that replacement fails, the previous report stays in place and the tool attempts to restore the XML export. Keep any backups under `.archetype-xml-merge.tmp` and [check the recovery messages](#removing-obsolete-classes-on-rebuild).

For a hybrid mapper, the path in `#[Mapper(xml: ...)]` is relative to the `--in` directory where the generator found the PHP interface. Later inputs can override its XML. The generator merges the XML first and then adds the statements declared in PHP. A result map can therefore set `update="changeTemperature"` when `changeTemperature()` carries `#[Update]` in the interface. Declare each statement once. The XML export alone contains no PHP attributes.

Try the [package, module and application example](../../tests/fixtures/xml/merge/weather) from a source checkout. The package defines the table, the module filters out nonpositive temperatures and the application sorts the list. The second command should report an empty `changes` array.

```sh
maps=tests/fixtures/xml/merge/weather
php bin/archetype xml:merge --in "$maps/10-package" --in "$maps/20-module" --in "$maps/30-app/stations.xml" --out var/merged-xml/weather --strict --json
php bin/archetype schema diff --from-mapping "$maps" --to-mapping var/merged-xml/weather --json
```

Try moving `--in "$maps/10-package"` to the end. The package now supplies both the filter and the sort order. Look up `scope` and `stations` in `origins` to confirm.

## Preview a schema change

Choose separate files for snapshots, migration plans and reports. Writes reject symbolic links, files with multiple hard links and existing input files. Use a directory you control. For `schema plan --verify-chain`, an existing directory is taken literally, including brackets in its name. For a glob, matches must resolve under the directory preceding its first wildcard. Quote the pattern to keep the shell from expanding it.

Suppose you want to record notes about a station. The [schema walkthrough](../ru/reference/schema-tools.md#сравнение-без-подключения-к-базе) provides two complete files. Save them as `var/schema/before.json` and `var/schema/after.json`. The first describes an empty database. The second adds `station_notes`.

```sh
php vendor/bin/archetype schema diff --from var/schema/before.json --to var/schema/after.json --sql --show-rollback
```

This preview needs no server. Look for `CREATE TABLE` in the forward SQL and `DROP TABLE` in the rollback. Dropping the table would also delete any notes added since the migration.

Use one balanced SQL expression per type or default in a snapshot. Keep comments, semicolons and top-level commas out of those fragments. Use a separate migration step for `USING` in a type change or `ON UPDATE` in a MySQL default. Commas inside expressions such as `numeric(10,2)` are allowed.

If your XML already describes the columns, you can use it as either side of a diff or plan. Save the [notes mapping](../ru/reference/schema-tools.md#как-сравнить-снимок-с-маппингом) in `var/schema/mapping/notes.xml` and run the following command.

```sh
php vendor/bin/archetype schema plan --from var/schema/before.json --to-mapping var/schema/mapping --json --pretty
```

Under `plan.migration`, check that `driver` matches the snapshot and that `statements.up` creates `station_notes` and `statements.down` drops it. The plan uses the target schema name when present, then the source name. You can override it with `--schema`. The SQL uses unqualified table names.

For `schema diff` and `schema plan`, repeat `--from-mapping` and `--to-mapping` independently. Each side uses the same file and directory order as `codegen`. A structural diff between XML mappings needs no driver. To generate SQL or a plan when neither input specifies a driver, pass `--db pg` for PostgreSQL or `--db mysql` for MySQL and MariaDB. Missing, unsupported or conflicting drivers stop SQL generation with exit code `2`. For `schema apply`, use snapshots or `db`.

**The combined target mappings describe the whole target schema.** A plan against only `notes.xml` will propose dropping other tables present in the source.

For an existing application, take a fresh snapshot with `schema export`. It reads the current PostgreSQL schema or the selected MySQL or MariaDB database. Pass `--schema` to choose one explicitly. Older MySQL 8.4 exports could omit tables, and older snapshots could contain invalid integer types.

### Review and apply a plan

Save the plan, check it against the same inputs and preview the result. With two files as inputs these commands work offline.

```sh
php vendor/bin/archetype schema plan --from var/schema/before.json --to var/schema/after.json --out var/schema/notes-plan.json --pretty
php vendor/bin/archetype schema plan --from var/schema/before.json --to var/schema/after.json --out var/schema/notes-plan.json --verify
php vendor/bin/archetype schema apply --from var/schema/before.json --to var/schema/after.json --dry-run --report-out var/schema/preview.json
```

Both `--verify` and `--verify-chain` check each plan's checksum, ID, risk assessment, idempotency warnings and coverage of manual steps. Pass the original `--prev` when verifying a linked plan. Rebuild incomplete plans from the current inputs and review them again. Each JSON input file has a default limit of 50 MiB, adjustable in bytes with `ARCHETYPE_SCHEMA_MAX_JSON_BYTES`.

If you supply `--verify-chain` or `--manual-approval-plan`, pass a nonempty path. An empty value stops the command before it can replace a plan or execute migration SQL.

For a change that needs manual work, review `migration.manual`, carry out the checks and set each corresponding `manualSteps[].status` to `approved` or `done`. Use `--fail-on-unapproved-manual --manual-approval-plan var/schema/notes-plan.json` on `apply`. An explicit approval file is always checked. Supplying a path alone does not authorize manual work. A stale, invalid or incomplete approval stops execution with code `24`. The checksum checks consistency. Keep review permissions and the approval file under your own access controls.

`apply` generates SQL from `--from` and `--to`. The approval must match the driver, schema, SQL in both directions, manual work and rollback policy. The chain link belongs to plan verification. **Check the connection's current schema or database before writing.** The `--schema` option selects metadata for reads and the plan. Migration SQL and history writes use the connection's default target.

If an export includes `schema_migrations`, keep its definition unchanged in the target snapshot. `diff` and `plan` show proposed changes to this table. `apply` refuses to change its own history, including on rollback and with `--allow-manual` or `--force`. For MySQL and MariaDB the check ignores case because the server may treat both names as the same table.

`--dry-run` skips migration SQL and history writes. A `db` input still reads the server. Both `--dry-run` and `--preflight-only` run explicitly configured hooks and can write `--report-out`. For a preflight, check `apply.preflight.decision` for `apply` or `block` even when the exit code is zero.

### Check history and recover from errors

On the test database, run `php vendor/bin/archetype schema status --db pg --limit 1 --json`. Use `--schema` to read a specific schema or database. A missing history table gives `tableExists: false` and stays absent. The summary describes the returned rows. The latest `applied_at` comes first, with descending `id` for ties. A forced run updates the date on the original row.

| Situation | What to do |
|---|---|
| PostgreSQL with `--tx-scope=auto` or `all` | The DDL runs in a transaction. `--retry` retries transient failures only after a failed start or a confirmed rollback. |
| MySQL or MariaDB, or `--tx-scope=none` | DDL can persist before a later statement fails. Check the schema before starting another run. MySQL and MariaDB reject `all` for nonempty migrations. |
| `--continue-on-error` | Use `--tx-scope=none` without retries. The command finishes the remaining statements, records `failed` and returns `40` if any failed. Inspect `apply.errors` in the report. |
| A migration is `running` or `unknown` | Check for another process and compare the actual schema with the target. SQL may already have committed. Use `--force` only after deciding it is safe to run the SQL again. |

History is written outside the DDL transaction. A failed final write cannot undo the SQL. A failing pre-hook prevents the migration from starting. A failing post-hook can leave a successful migration in history. Either failure stops further hooks and report output and returns `41`. Check history before deciding whether to run anything again. Hook timeouts still apply after a script closes its output streams.

A hook report captures up to 64 KiB each from stdout and stderr. It shows the first 512 bytes of each cleaned stream, followed by `...` if either capture or display truncated that stream. Console errors have a separate 4,096-byte limit per message. Line breaks within a value are escaped.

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

For `seed`, omitting `--pattern` selects `*.sql`. An explicit `--pattern=0` matches a file named `0`. An empty pattern is an error. The loader splits commands at semicolons outside comments and quoted text, including PostgreSQL dollar-quoted strings. Plain SQL files have no mapper placeholders. In MySQL a `#` starts a line comment even when followed by `{`. The loader checks for unterminated quotes and comments as it reads each file. Earlier files may already have run. Review the SQL, including any executable MySQL comments. `--dry-run` only lists files.

- To see which [fixture files](../ru/reference/schema-tools.md#как-загрузить-тестовую-строку) the loader found, run `php vendor/bin/archetype seed --in var/schema/fixtures --dry-run`. Removing `--dry-run` executes the SQL. Use `--truncate` only with a disposable database. See [which tables are cleared](#which-tables-are-cleared).
- To see the available cache names, run `php vendor/bin/archetype l2-cache --bootstrap var/l2-cache.php --list`. The [cache example](../ru/reference/l2-cache-ops.md) supplies the PHP file that returns the application's `L2CacheRuntime`. The command also accepts a single `L2CacheApi`.
- Omitting `--mapper` selects all caches. An explicit blank mapper or eviction target stops the command before eviction. Numeric names such as `--mapper=0` and `--evict-query-region=0` are strings. Repeated names select a target once. In `--json` output, read `summary.regions` as an object keyed by region name. A single region named `"0"` keeps that key. An empty set is `{}`.

Only run application autoloaders, cache bootstraps and migration hooks you trust.

With `--hook-policy=repo-strict`, start a migration hook with an approved system path such as `#!/bin/sh` or `#!/usr/bin/env sh`. The operating system can provide that path through a symlink. A project-local symlink to the same interpreter is rejected.

### Which tables are cleared

**`seed --truncate` clears tables before reading the first script.** It also clears tables that the scripts never mention. A later script failure does not restore the original data. `--dry-run` only lists files and never connects to the database.

`schema_migrations` and views are excluded. Application tables named `orders`, `pgorders` and `pg_orders` are all eligible. An explicitly blank `--schema` is rejected.

- PostgreSQL uses `--schema` or the connection's `current_schema()`. That schema becomes the search path for the scripts. Missing, inaccessible and system schemas are rejected. The command includes ordinary and partitioned tables, excluding extension members. It locks and rechecks the selection, then issues one `TRUNCATE ... RESTART IDENTITY RESTRICT`. If a partition or inheritance hierarchy crosses the selection, or an excluded table references a target through a foreign key, the operation stops without clearing tables or loading scripts.
- MySQL and MariaDB select `BASE TABLE` entries in the database chosen by `--schema` or the connection. They truncate each table separately with foreign key checks temporarily disabled. Use a disposable database without references from other databases.

The selection only controls automatic truncation. Review the SQL files and any triggers before running them.
