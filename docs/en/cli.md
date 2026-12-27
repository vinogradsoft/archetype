# Command line tools

[Documentation](index.md) · [Russian command reference](../ru/reference/cli-reference.md)

Run these examples from the `weather/` application in the [SQLite tutorial](getting-started.md). The application uses `php vendor/bin/archetype`. In a checkout of the library itself, use `php bin/archetype` instead. Run `list` to see all commands, or `help codegen` for one command's options.

## Read console reports

Each name, path, diagnostic and migration history entry stays on one line. For example, a line break in a filename appears as `\n`. Console reports escape terminal controls and directional formatting characters. They preserve ordinary Unicode and print text such as `<info>` literally, with or without `--no-ansi`. A long diagnostic is limited to 4,096 bytes before `...`, at a UTF-8 character boundary.

SQL, templates and `selectKey` can span multiple lines. Continuation lines are indented. **Use `--json` where available or the saved migration plan to read the original values.** Display escapes and indentation are for people. They do not change the SQL sent to the database, mapping data, filenames, generated code or command exit codes.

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

Keep the selected files, symlinks and parent directories under trusted control and unchanged throughout the build. An explicit file selects its resolved target. Within a directory, a file link must stay under its resolved root. The scan does not descend into linked directories. Use regular files on a local filesystem that reports reliable size, device and inode information.

`xml:merge`, `diagnostics` and `codegen` first capture the identity and SHA-256 digest of each distinct XML file. Both passes check the opened file against the canonical path and bound the read. The parser receives exactly the bytes checked against that digest. A failed read, detected change or oversized input stops the build before publication, including the export report. Strict merge conflicts have their own [reporting rules](#inspect-an-xml-merge). The checks cannot freeze a directory tree or provide an atomic snapshot across files. Build from a read-only checkout if another process might modify the inputs.

Pass an XML file or directory with `--in`. Repeat the option to choose the order. A directory can contain XML mappings and PHP interfaces with `#[Mapper]`. To try attributes, [add a scalar query](mapping.md#declare-a-query-with-php-attributes) in `src/Stats` and scan that directory.

An explicit file always goes to the XML parser, whatever its extension. For an attribute mapper in `src/Stats/Readings.php`, make the interface autoloadable and run `codegen --in src/Stats` or `explain --in src/Stats --statement temperature`. If a file looks like PHP and XML parsing fails, these commands suggest the directory. The CLI never executes a file just because it was passed to `--in`. `diagnostics`, `xml:merge` and schema mapping inputs accept XML only.

Specify `--out` to keep generated files separate from the input. Without it, the default is `src/` under the Composer project root. When a mapping defines named profiles, select the SQL profile with `--profile` and the relation profile with `--fetch-profile`.

The compiler checks each directory and file name in the final relative path, including paths added through `GeneratedFiles::add()`. The same [Windows naming rules](https://learn.microsoft.com/en-us/windows/win32/fileio/naming-a-file) apply on all build hosts. For example, PSR-0 turns `Page_NUL` into `Page/NUL.php`. The device name is reserved with or without an extension, in any letter case. `Company` and `Console` are valid. Custom paths must also avoid forbidden characters and trailing periods or spaces. A rejected path stops the build before publication. Rename the offending generated type or namespace and regenerate. External mapped types, SQL names and property names are unaffected unless they determine a generated path.

### XML include size

Compilation uses `ARCHETYPE_MAPPER_MAX_XML_BYTES` separately for the sum of expanded `<include>` contents across the statements of one mapper input, including profile variants. Each use counts the decoded text (including whitespace and CDATA), dynamic element names, attribute names and values, and the contents of nested references. XML comments and the reference markup itself cost zero. The compiler checks each top-level dynamic instruction in unused fragments separately.

The exact limit is allowed. On `Expanded SQL includes exceed … bytes`, check the source fragment and its callers. A small input with many repeated references can now fail. Reduce repetitions or raise `ARCHETYPE_MAPPER_MAX_XML_BYTES` for a trusted build with sufficient memory. Raising it also increases the permitted XML file size. `xml:merge` exports the references as written. Check the merged input with `diagnostics --no-sql` before generation.

### Targeting one database

Use `--dialect pg`, `mysql`, `mariadb` or `sqlite` when every statement in a build uses that database. Pass the same option to `diagnostics` and `codegen`. Rebuild when the target changes. Keep the default `auto` for mixed connections.

`--profile` selects the statement definition. The dialect determines how the compiler handles quoting, comments, bindings and locks. For example, PostgreSQL treats the tail of `SELECT 5 --2 + #{p}` as a comment. MySQL evaluates the expression with `:p`. Both builds keep the same PHP signature and emit only the selected branch.

If `auto` reports a nested block comment, remove the inner comment delimiters or use `--dialect pg` for `diagnostics`, `explain` and `codegen`. Regenerate the full set of classes. In `SELECT 5 /* a /* b */ #{ghost} */ + #{n}`, `explain` shows only `:n` as a binding. When preparing the SQL, `PdoClient` replaces the inner delimiters with spaces so PDO skips the whole block. The mapper and the statement cache retain the original SQL.

SQLite treats `[limit]` and `[#{id}]` as quoted column names. PostgreSQL can use `[#{id}]` as an array subscript. In `auto`, arguments may include inputs needed by any variant. The generated method binds only the values used by the selected SQL. Use `--dialect sqlite` for a mapper dedicated to SQLite so a quoted placeholder never adds an argument. For `textSubstitution="raw"`, automatic selection also applies to a nested query supplied at runtime.

An error such as `Cannot locate WHERE in ambiguous sqlite SQL` can appear in `auto` for a PostgreSQL array slice like `(ARRAY[1,2,3])[1:array_length(ARRAY[7],1)]`. SQLite ends a bracketed identifier at the first `]`. The compiler stops if it cannot place a required filter such as `tenant_id = :tenantId`. For a PostgreSQL build, run `diagnostics`, `explain` and `codegen` with `--dialect pg`. Check the WHERE clause and its bindings in `explain` before deploying the regenerated classes.

The selected quoting rules also apply when the mapper adds filters, projections, ordering, pagination and row locks. For an `upsert` the insert directive selects the syntax before the compiler reads any placeholders, including those in `<include>` fragments.

In SQLite and ordinary PostgreSQL strings, the backslash before the closing quote in `SELECT 'C:\', #{id}` belongs to the value. PostgreSQL `E'…'` strings and default MySQL and MariaDB strings use backslash escapes. If `auto` sees an unterminated literal under one of the escaping rules, select the intended target in all three commands or use `#{path}`. For PostgreSQL, the compiler can emit an equivalent `E'…'` literal for a dollar-quoted body so PDO can still recognize the following placeholder.

For `auto`, `mysql` and `mariadb`, statements with a row filter or write policy must keep the same quote boundaries when [the session mode changes](runtime.md#mysql-and-mariadb-session-modes). An odd number of backslashes before the matching single or double quote makes the boundary ambiguous. This also applies inside a `globalFilter` or a scoped `selectKey`, even with the server defaults.

Replace `label = 'O\'Brien'` with `label = #{label}` or the constant `label = 'O''Brien'`. Leave the placeholder unquoted. Static SQL fails validation at the statement. Generated methods check the actual SQL for dynamic branches, raw substitutions and provider predicates before execution. **Regenerate affected mappers** and deploy them with the updated runtime.

Use `upsert="pg"` for the generated `ON CONFLICT` form on PostgreSQL and SQLite, and `upsert="mysql"` for MySQL and MariaDB. An incompatible directive, a SQLite row lock or MySQL `returning` fails at compile time. The driver still checks features at runtime. Test your own SQL on the target server. CLI diagnostics uses the matching PostgreSQL or MySQL connection settings when available. For SQLite, run the generated mapper against your application's test database.

### Removing obsolete classes on rebuild

By default, `codegen` replaces the requested paths, including any manual edits there, and keeps other files. This lets you generate modules one at a time. Both modes parse the generated PHP and check destinations before writing, skip unchanged files and attempt to restore previous files on failure.

To remove obsolete classes when you rename a mapper or disable a module, start with a fresh, dedicated directory outside the inputs. Pass **all active inputs together** on every managed build. For example, to disable an alerts module after the first build, run

```sh
php vendor/bin/archetype codegen --in mappers --in modules/alerts --managed --out var/compiled
php vendor/bin/archetype codegen --in mappers --managed --out var/compiled --dry-run --list
php vendor/bin/archetype codegen --in mappers --managed --out var/compiled
```

The preview shows `create`, `update`, `keep` and `remove` without writing anything. Point Composer at the directory you deploy. Keep `.archetype-codegen.json` with the PHP files. A modified, missing, linked or unexpected file stops the build. Review the difference or build in a fresh directory. Additive writes into managed output are blocked.

If you call `AggregateOrder::apply()`, check its class name with `--dry-run --list` when the set of mappers changes. Both modes use the common namespace prefix of the current invocation. Building `App\Weather` and `App\User` together produces `App\Generated\AggregateOrder`. Building just `App\Weather` produces `App\Weather\Generated\AggregateOrder`.

For inputs containing PHP, make sure all PHP files parse and Composer can load each interface with attributes. A managed build checks this even during a dry run, so a missing autoload entry cannot silently remove generated classes.

### Publishing to a trusted directory

Use a local build directory controlled by trusted processes for `codegen` and `xml:merge`. Protect **all parents**, including the parent of a root that does not exist yet, subdirectories, staging files, backups and the directory of `--report-out`. Keep them protected through rollback and cleanup. Other users and unrelated processes must be unable to replace entries or edit the files. Checking input mappings does not establish control over these destinations. Use separate trees for independent jobs.

On Linux, a private directory such as a freshly allocated `0700` workspace under a properly protected temporary directory works. Check ownership, effective permissions and inherited ACLs before starting. Existing files, including manifests and reports, keep their `0777` permission bits on replacement. Set the service umask for new files.

We have not tested `codegen` or `xml:merge` on Windows. Windows is currently unsupported. On Linux, the generator still checks file names for portability.

The publisher checks resolved paths and the directory and file identities reported by PHP. It rejects linked output roots, verifies regular files with one link and checks contents before moving or deleting them. It stops affected operations if it detects a change. **A path check and the following operation are separate.** A process allowed to change a parent between them can redirect an operation (TOCTOU). Use a protected workspace even for a report alone.

Concurrent first builds can create the same root. A writer acquires its staging directory exclusively, `.archetype-codegen.tmp` or `.archetype-xml-merge.tmp`. A competing writer of the same kind can finish in sequence or fail with code `30`. A dry run makes no reservation and creates nothing. The plan holds while the tree stays unchanged. Readers can see intermediate states across files. Build a separate release and switch only after success.

**Recovery.** Code `2` covers invalid or unexpected destinations. Code `30` covers I/O failures and busy work areas. Before retrying, check for active writers. Keep outstanding files and match them against the messages and manifests.

- Before commit, the publisher tries to restore each verified backup to a vacant path. `Incomplete rollback` (code `30`) lists outstanding paths and backups. PHP originals are under `.archetype-codegen.tmp/old/`. XML originals are under `.archetype-xml-merge.tmp/old-N`. Leave changed or unverified files for inspection.
- `Published files but ...` (code `30`) means installation succeeded and cleanup failed. Check the new set and the listed leftovers. Do not restore old files over it.

After an interruption, preserve the work areas. Rebuild with the same options and all active inputs in fresh directories. For an application using just `mappers`, run the applicable command below. Moving to a trusted workspace requires no change to generated PHP or the manifest format.

```sh
php vendor/bin/archetype codegen --in mappers --managed --out var/recovery/php
php vendor/bin/archetype xml:merge --in mappers --strict --out var/recovery/xml --report-out var/recovery/reports/merge.json
```

## Explain a mapper statement

Inspect the selected source, bindings and object mapping before generating PHP. In the SQLite example, `readStation` binds the method argument `code` to `:code` and reads a `Station` using `StationMap`.

```sh
php vendor/bin/archetype explain --in mappers --statement readStation
php vendor/bin/archetype explain --in mappers --statement readStation --dialect sqlite --json
```

Use the same ordered inputs, SQL profile, fetch profile and target as `codegen`. The command compiles the entire input, including attributes and hybrid mappings. If several mappers declare the same ID, add `--namespace 'App\Weather'`. An unknown or ambiguous ID exits with code `2`.

In JSON, `source` identifies the winning XML definition or PHP method. Compare `requestedProfile` with `profile` to spot a fallback. Check `inputs` for each path, its source, root, declared type and access strategy. A loop-local name also has a `scope`. For `user.id`, a selected getter appears under `method`. Each entry in `variants` gives the SQL and binding sources. When the final shape depends on the call, `sql` is `null`. Check `runtime` and the template or dynamic nodes. Loop placeholders depend on the actual items. The report also covers policies, identity tracking, relation loading, caches, write order and any separate `selectKey`. Lazy relations include the proxy class, loader and collection reset strategy when applicable.

If you previously read `variants.*.filters`, switch to `sql` for a complete query or `template` for a static body with optional inputs. Both include the fixed row filters. When the body depends on a branch or text substitution, `deferred.conditions` holds the prepared predicate to insert after assembly. For example, with `policyScopeParam` and a static body, look for the organisation filter in `template` and the reason for `sql: null` in `runtime`.

Check `result` alongside `returnType` and `allowsNull`. For example, `rows` means a list of raw rows and `returningKey` means the first column of the returned row supplies the key. If the final clause depends on the arguments, `deferred.returning` in the variant shows which columns will be requested after the SQL is assembled.

Run `php vendor/bin/archetype explain --in mappers --statement changeTemperature --json` to inspect `write.singleRowUpdate`. It lists the result map, entity argument, key bindings, property bindings and whether a field mask applies. If absent, a [direct call](runtime.md#call-an-update-directly) cannot confirm the edit. The graph's snapshot action is reported separately in `write.writeGraph`.

The command writes no classes and opens no database connection. It shows the mapper compiler's decisions. Use `diagnostics` for driver checks and the database's own tools for execution plans. The optional `--schema` check uses the selected static SQL, including columns added by insert policies.

## Inspect an XML merge

Use a real directory for `--out` in `xml:merge` and `codegen`. Both commands reject a linked output root, including names ending in `/` or `/.`.

`codegen` and `diagnostics` merge XML in memory. To inspect the merged XML and trace a query back to its source, pass the same inputs to `xml:merge` and export to a separate directory.

```sh
php vendor/bin/archetype xml:merge --in mappers --out var/merged --strict --json
```

With just `weather.xml` you should find both `readStation` and `changeTemperature` in the merged XML. Within one mapper namespace, a later statement replaces an earlier one with the same operation, ID and SQL profile. Overriding `profile="pg"` leaves the default SQL intact.

If your application orders modules by dependency, supply their paths in that order. Archetype processes `--in` arguments from left to right. It sorts resolved paths within each directory. If several arguments include the same resolved file, it applies once at its last position. The JSON report shows the arguments in `input.paths`, the effective sequence in `input.files` and the winning file for each definition in `origins`.

When calling `XmlMergeService` directly, iterate `$result->origins()` for the report order. For one definition call `$result->origin($mapperKey, 'statement', 'readStation', 'pg')` or `sourceOf()` with the same arguments for just the path. These lookups replace indexing `$result->origins` with `XmlMergeOrigin::key()`. The CLI JSON list stays the same.

Use a new directory separate from all input trees for the first export. Rerun the command after removing a disabled module from the inputs. Its obsolete XML files disappear and queries it overrode revert to the remaining definitions. The tool checks the previous file names and SHA-256 hashes against `.archetype-xml-merge.json` before writing. If you edited an export, added another XML file or have an older export without this manifest, keep that directory, move any intended changes into your source mappings and export to a fresh directory.

Changing a `select` to an `update` is a conflict even across profiles. With `--strict`, a conflict leaves the previous XML in place and returns exit code 2. Add `--report-out var/merge-report.json` to keep the conflict details, including an empty `merged.writtenFiles` list. Always wait for a successful exit before using the export.

When publishing XML and JSON together, `xml:merge` checks the report path up front. It reads the previous XML manifest and report state while holding the same XML lock, even if `--report-out` is outside `--out`. If another export finishes before this command takes the lock, the command builds on that completed export. A busy lock returns `30`. If the report unexpectedly appears or changes after planning, the command refuses to replace it and returns `2` after a successful rollback.

For just the JSON report, omit `--out`. Its directory may be on a different filesystem. Choose a dedicated file outside the inputs and the publishers' work areas. Keep each export and its own staging area on the same filesystem. The command exclusively creates `.archetype-report-<hash>` next to the report, checks the previous destination and replaces it last. A failed replacement leaves the previous report in place and triggers an attempt to restore the XML and manifest. A leftover temporary file blocks another writer of that report. Follow the [directory and recovery rules](#publishing-to-a-trusted-directory) before retrying.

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

In `schema diff --sql --json`, read `up.statements` and `down.statements`. Each direction has its own `affectedTables`, `compatibility`, `manual`, `risk`, `idempotent` and `idempotencyWarnings`. A risk step identifies the operation and statement. A guarded `DROP TABLE IF EXISTS` can be repeated and still destroy data. The `manual` list identifies work that needs explicit authorization. The separate `rollbackPolicy` applies to the whole migration.

If your XML already describes the columns, you can use it as either side of a diff or plan. Save the [notes mapping](../ru/reference/schema-tools.md#как-сравнить-снимок-с-маппингом) in `var/schema/mapping/notes.xml` and run the following command.

```sh
php vendor/bin/archetype schema plan --from var/schema/before.json --to-mapping var/schema/mapping --json --pretty
```

Under `plan.migration`, check that `driver` matches the snapshot and that `up.statements` creates `station_notes` and `down.statements` drops it. The plan uses the target schema name when present, then the source name. You can override it with `--schema`. The SQL uses unqualified table names.

For `schema diff` and `schema plan`, repeat `--from-mapping` and `--to-mapping` independently. Each side uses the same file and directory order as `codegen`. A structural diff between XML mappings needs no driver. To generate SQL or a plan when neither input specifies a driver, pass `--db pg` for PostgreSQL or `--db mysql` for MySQL and MariaDB. Missing, unsupported or conflicting drivers stop SQL generation with exit code `2`. For `schema apply`, use snapshots or `db`.

**The combined target mappings describe the whole target schema.** A plan against only `notes.xml` will propose dropping other tables present in the source.

For an existing application, take a fresh snapshot with `schema export`. It reads the current PostgreSQL schema or the selected MySQL or MariaDB database. Pass `--schema` to choose one explicitly. Older MySQL 8.4 exports could omit tables, and older snapshots could contain invalid integer types.

### Set column defaults

Use a single balanced SQL fragment for a type or expression. Keep comments, semicolons and top-level commas out of SQL fragments. Commas inside `numeric(10,2)` are fine. Use a separate migration for `USING` in a type change or `ON UPDATE` in a MySQL default. PostgreSQL defaults remain SQL expressions, including casts, quoted strings and arrays.

For MySQL and MariaDB use `"driver": "mysql"`. Save the following snapshot as `var/schema/mysql-notes.json`. For `var/schema/mysql-empty.json` use `{"driver":"mysql","tables":{}}`.

```json
{
  "driver": "mysql",
  "tables": {
    "station_notes": {
      "columns": {
        "id": {"type": "int", "nullable": false},
        "code": {"type": "varchar(8)", "nullable": false, "default": "007"},
        "body": {"type": "varchar(80)", "nullable": false, "default": {"literal": "O'Brien\\notes 🌿"}},
        "status": {"type": "varchar(16)", "nullable": false, "default": {"literal": "NULL"}},
        "created_at": {"type": "timestamp", "nullable": false, "default": "CURRENT_TIMESTAMP"}
      },
      "primaryKey": ["id"]
    }
  }
}
```

```sh
php vendor/bin/archetype schema diff --from var/schema/mysql-empty.json --to var/schema/mysql-notes.json --sql --show-rollback
```

| Snapshot `default` | Meaning for MySQL and MariaDB |
|---|---|
| Omitted or JSON `null` | Omit the `DEFAULT` clause. On a nullable column the catalog can report the same result for `DEFAULT NULL`. |
| `"NULL"` | SQL `NULL`, valid on nullable columns only. |
| `{"literal":""}`, `{"literal":"NULL"}`, `{"literal":"now()"}` | Exact text, including empty strings, quotes and SQL-looking values. Export uses this form for text. |
| `"007"` or `42` | Preserve leading zeros on text columns. Numeric columns compare decimal values without insignificant zeros. Use a decimal string for digits beyond floating-point precision. |
| `12` or `"b'1100'"` on `BIT(8)` | Both forms set the same bits. Export uses bit notation. Use it for values above `PHP_INT_MAX`. Values must fit the column width. |
| `"CURRENT_TIMESTAMP"`, `"NOW(3)"` or `"CURRENT_DATE"` | A server expression. Timestamp precision ranges from 0 to 6. |

An insert specifying only `id` gets code `007`, the text `O'Brien\notes 🌿`, the four letters `NULL` and the server time. The same DDL works with and without `NO_BACKSLASH_ESCAPES`. Use a UTF-8 connection and columns that can store the text. The renderer uses UTF-8 hex bytes. For `TEXT`, a question mark or a four-byte character it uses a `CONVERT` expression to preserve the value in both catalogs. MySQL limits `DEFAULT(column)` for expression defaults.

For ordinary text a string is enough. Use `literal` to preserve parentheses, SQL keywords or leading and trailing quotes. XML `default="''"` denotes empty text. SQL-quoted strings use doubled apostrophes. Backslashes in raw MySQL expressions, quoted SQL defaults or type fragments are ambiguous and stop generation. Put the original text in `literal` without SQL escaping. JSON still escapes a backslash as `\\`.

The round trip covers the values above. For other SQL expressions review the DDL separately. Export stops at an unsupported catalog expression or a plain catalog string containing `?`. Older tables can report that same character for other Unicode data, even on an empty table. Check the original definition and use a reviewed snapshot with the exact `literal` before proceeding.

### Review and apply a plan

Save the plan, check it against the same inputs and preview the result. With two files as inputs these commands work offline.

```sh
php vendor/bin/archetype schema plan --from var/schema/before.json --to var/schema/after.json --out var/schema/notes-plan.json --pretty
php vendor/bin/archetype schema plan --from var/schema/before.json --to var/schema/after.json --out var/schema/notes-plan.json --verify
php vendor/bin/archetype schema apply --from var/schema/before.json --to var/schema/after.json --dry-run --report-out var/schema/preview.json
```

**Upgrade pending plans to version 2.** Export the current schema again. Check the meaning of text in older MySQL snapshots against the original values. Regenerate the pending chain from its baseline in order, using each new `migration.id` as the next `--prev`. Review both directions afresh. Version 1 fails verification with code `2` and approval with code `24`. Existing history stays in place. A change in rendered SQL can change the history key, so compare the live schema with the target before reapplying anything.

`--verify` compares the saved plan with a fresh one from the same inputs and `--prev`. `--verify-chain` checks the links between files. Both check the ID and checksum, validate each direction's steps and recalculate risk and idempotency from the recorded operations and driver. Each JSON input file has a default limit of 50 MiB, adjustable in bytes with `ARCHETYPE_SCHEMA_MAX_JSON_BYTES`.

If you supply `--verify-chain` or `--manual-approval-plan`, pass a nonempty path. An empty value stops the command before it can replace a plan or execute migration SQL.

To preview the reverse change, keep the original files in the same order. In the saved file, `migration.up.manualSteps` is empty and `migration.down.manualSteps[0]` asks you to review the loss of notes.

```sh
php vendor/bin/archetype schema apply --from var/schema/before.json --to var/schema/after.json --rollback --preflight-only --json
```

The report shows `apply.direction` as `down`, `apply.preflight.decision` as `block` and one breaking change. The matching SQL is in `sqlDiff.down.statements`. Check the data retention plan and backup first. Once approved, change only the status of `down_manual_001` in `migration.down.manualSteps` from `pending` to `approved` or `done`. Then try the authorized preview.

```sh
php vendor/bin/archetype schema apply --from var/schema/before.json --to var/schema/after.json --rollback --dry-run --fail-on-unapproved-manual --manual-approval-plan var/schema/notes-plan.json --json
```

All selected steps must be approved. The other direction may still be pending. An explicit approval file is always checked. The path alone grants no permission. A stale, invalid or incomplete approval stops execution with code `24`. The checksum checks consistency. Keep review permissions and the approval file under your own access controls.

| Rule | Effect on the selected direction |
|---|---|
| `--compat-strict`, `--manual-strict`, `--idempotent-strict` | Reject breaking changes (`20`), manual steps (`21`) or SQL without a repeatability guarantee (`22`). These checks remain active with approvals, `--allow-manual` and `--force`. |
| `--allow-manual` | Authorize manual work after review. An explicit `--fail-on-unapproved-manual` requirement still applies. |
| `rollbackPolicy.mode = manual-only` | Rollback needs review (`23`). A forward data loss can require `--allow-manual` even when the reverse adds a column and has no steps to approve. |

`diff` and `plan` check `up`. The manual and idempotency flags on `diff` require `--sql`. `--show-rollback` adds the reverse checks and SQL to text output. Only `apply --rollback` selects `down`. Hook payloads, approval counts and preflight warnings follow the selected direction.

`apply` generates SQL from `--from` and `--to`. Approval must match the driver, schema, rollback policy and both directions' SQL, operations, affected tables, compatibility and manual work. The chain link belongs to plan verification. **Check the connection's current schema or database before writing.** The `--schema` option selects metadata for reads and the plan. Migration SQL and history writes use the connection's default target.

If an export includes `schema_migrations`, keep its definition unchanged in the target snapshot. `diff` and `plan` show proposed changes to this table. `apply` refuses to change its own history, including on rollback and with `--allow-manual` or `--force`. For MySQL and MariaDB the check ignores case because the server may treat both names as the same table.

`--dry-run` skips migration SQL and history writes. A `db` input still reads the server. Both `--dry-run` and `--preflight-only` run explicitly configured hooks and can write `--report-out`. For a preflight, check `apply.preflight.decision` for `apply` or `block` even when the exit code is zero.

### Check history and recover from errors

On the test database, run `php vendor/bin/archetype schema status --db pg --limit 1 --json`. Use `--schema` to read a specific schema or database. A missing history table gives `tableExists: false` and stays absent. The summary describes the returned rows. The latest `applied_at` comes first, with descending `id` for ties. A successful reapplication updates the original row. When timestamps tie, the display order alone cannot tell you which direction is in effect.

`--rollback` runs the reverse migration. It cannot recover deleted rows. Use the same `--from` and `--to` inputs for both directions. Swapping the snapshots creates a separate forward migration. Transaction rollback during a failed attempt is a separate operation.

History keeps one row per direction and SQL. Each successful execution records which successful execution of the opposite direction it reversed. After `up → down`, the next `up` executes without `--force`. Likewise, `down → up` allows another `down`. Repeating the same successful direction skips the SQL. All approval and policy checks still apply. A failed attempt leaves the last successful link intact. Check the actual schema after partial DDL or changes outside the tool.

**Upgrading an existing history table.** The first real apply with SQL adds the nullable columns `success_id` and `reverses_id` to `schema_migrations` if needed. Allow the tool to alter the table and refresh any snapshots that include it. Existing IDs and rows stay in place. A single old success is still recognized. If both directions succeeded and their order cannot be established, apply stops with exit code `40` before executing migration SQL. Compare the live schema with the snapshots. Use `--force` only for a direction you have verified needs to run. This records the link for subsequent runs. Status, dry runs and preflight do not upgrade the table.

| Situation | What to do |
|---|---|
| PostgreSQL with `--tx-scope=auto` or `all` | The DDL runs in a transaction. `--retry` retries transient failures only after a failed start or a confirmed rollback. |
| MySQL or MariaDB, or `--tx-scope=none` | DDL can persist before a later statement fails. Check the schema before starting another run. MySQL and MariaDB reject `all` for nonempty migrations. |
| `--continue-on-error` | Use `--tx-scope=none` without retries. The command finishes the remaining statements, records `failed` and returns `40` if any failed. Inspect `apply.errors` in the report. |
| A migration is `running` or `unknown` | Check for another process and compare the actual schema with the target. SQL may already have committed. Use `--force` only after deciding it is safe to run the SQL again. |

History is written outside the DDL transaction. A failed final write cannot undo the SQL. A failing pre-hook prevents the migration from starting. If a post-hook fails after the history write, the error includes the migration ID and the recorded status (`success` or `failed`). It also identifies a previously successful migration skipped on this run. Check history and the actual schema before deciding whether to retry.

### Migration hook policies

All hooks must be trusted, readable, executable local files. Protect their parent directories, interpreters and dependencies until the process finishes. Hooks run with the migration process's privileges. Use a dedicated unprivileged account.

| `--hook-policy` | Requirements |
| --- | --- |
| `any` (default) | A hook may be outside the project. |
| `repo` | The resolved file must be inside the Composer project. |
| `repo-strict` | Apply `repo` and require the script's owner to match the effective UID, including UID 0. Deny group or other write access. Require a permitted interpreter and a positive timeout. |

Each `--hook-allow-root` adds a directory to an optional list. If set, the script must be under one of those roots. Both repository policies require every root to stay within the project. Strict mode refuses the script if permissions, the owner or `posix_geteuid()` are unavailable. Install scripts for the migration account with mode `0700`, enable POSIX in CLI PHP and use a system interpreter such as `#!/bin/sh` or `#!/usr/bin/env sh`. A system symlink at that path is allowed. A project-local alias is rejected. Strict mode fixes `PATH` and restricts `--hook-env`.

Initial policy checks cover pre- and post-hooks before any hook or migration DDL runs. A policy rejection here returns `2`. The tool checks the file again immediately before execution. A failed recheck, execution error or timeout returns `41`, stops further hooks and skips writing the apply report. The timeout still applies after the script closes stdout and stderr. Only `any` and `repo` allow `--hook-timeout=0`.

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
- For shared query eviction use the same account, namespace and [revision files](runtime.md#share-query-results-across-processes) as the application. An unsafe journal makes eviction exit with code `1` without a success report. Check earlier actions separately. Evictions do not form a transaction.
- Omitting `--mapper` selects all caches. An explicit blank mapper or eviction target stops the command before eviction. Numeric names such as `--mapper=0` and `--evict-query-region=0` are strings. Repeated names select a target once. In `--json` output, read `summary.regions` as an object keyed by region name. A single region named `"0"` keeps that key. An empty set is `{}`.

Only run application autoloaders, cache bootstraps and migration hooks you trust.

### Which tables are cleared

**`seed --truncate` clears tables before reading the first script.** It also clears tables that the scripts never mention. A later script failure does not restore the original data. `--dry-run` only lists files and never connects to the database.

`schema_migrations` and views are excluded. Application tables named `orders`, `pgorders` and `pg_orders` are all eligible. An explicitly blank `--schema` is rejected.

- PostgreSQL uses `--schema` or the connection's `current_schema()`. That schema becomes the search path for the scripts. Missing, inaccessible and system schemas are rejected. The command includes ordinary and partitioned tables, excluding extension members. It locks and rechecks the selection, then issues one `TRUNCATE ... RESTART IDENTITY RESTRICT`. If a partition or inheritance hierarchy crosses the selection, or an excluded table references a target through a foreign key, the operation stops without clearing tables or loading scripts.
- MySQL and MariaDB select `BASE TABLE` entries in the database chosen by `--schema` or the connection. They truncate each table separately with foreign key checks temporarily disabled. Use a disposable database without references from other databases.

The selection only controls automatic truncation. Review the SQL files and any triggers before running them.
