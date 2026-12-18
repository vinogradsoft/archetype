# Changelog

## Unreleased

### Added

- Repeat `--in` in `xml:merge`, `diagnostics` and `codegen` to apply XML files and directories in the order supplied. For `schema diff` and `schema plan`, repeat `--from-mapping` and `--to-mapping` independently. Each directory is sorted by resolved path. Repeated files apply once at their last position.
- A runnable SQLite tutorial in English and Russian. A package test installs the distribution and runs the documented application.
- Validation of schema snapshot JSON before generating a migration. An empty schema must explicitly contain `tables`.

### Changed

- For compiler integrations, `MapperIr::getInterface()` now returns `?InterfaceIr`. Read the name with `$mapper->getInterface()?->name`. Its `methods` map contains the checked signatures. Parameters and return types share `SignatureTypeIr`, with `name`, `allowsNull` and `builtin`.
- Pass a list to `CodegenOptions`, `DiagnosticsOptions` and `XmlMergeOptions`, for example `inputPaths: [$path]` instead of `inPath: $path`. Merge and diagnostics results use `inputPaths` and JSON reports use `input.paths` in place of `input.path`. The `fromMapping` and `toMapping` fields in `SchemaOptions` and `migration.source` are lists, empty for snapshot or database inputs.
- Start `xml:merge --out` in a fresh directory outside the input tree. Keep `.archetype-xml-merge.json` alongside the XML. Rebuilds verify the previous export before replacing or removing files. An older untracked export or manually edited XML stops the command. A conflict with `--strict` preserves the last XML export and still writes the requested JSON report.
- For direct callers of `XmlMergeService`, replace `$result->files` with `array_keys($result->mapperKeyByFile)`. The map includes fully overridden files. `$result->origins` now holds `XmlMergeOrigin` objects and replaces `originEntries`. Use `sourceOf($key)` in place of `sourceOfMapper($key)` or `sourceOf($key, 'statement', $id, $profile)` for a specific variant. Build keys with `XmlMergeOrigin::key($key, $kind, $id, $profile)`. The CLI report keeps `origins` as a list.
- The JSON for `schema diff --sql` and the `sqlDiff` section of apply reports now include `driver` and `schema`. Check the exit code for driver errors. The old `warnings` field has been removed. `idempotencyWarnings` and structural compatibility warnings are unchanged.
- Use `UnitOfWork` directly. The `EntityManager` facade has been removed. Replace `UnitOfWork::insert()` with `add()`, `UnitOfWork::update()` with `persist()`, and the facade's `delete()` and `deleteAll()` with `remove()` and `removeAll()`. Use `MapperRegistry::getMapper()` to obtain a mapper. SQL client methods are unchanged.
- Regenerate Criteria, Projection, pagination and data access classes together. Page parent rows and load collections through a separate `select` or `selectBatchId`. Declared pagination on a joined collection is rejected, and its Criteria class omits `limit()` and `offset()`.
- Include implicit tenant and filter arguments in relation column maps. A single key column supplies scalar batch items, including a one-entry map. Bind `#{item}` for a scalar and `#{item.member}` for each part of a composite key.
- Give each keyset field a distinct name and column. Give each projection a nonempty set of unique aliases. Only `count` accepts `column="*"`. Group every selected nonaggregate column when using aggregates or grouping.
- Regenerate mappers, data access classes, object constructors and lazy proxies together. Custom `WriteGraphMapper` implementations now take the owner first in `removeOrphans($owner, $relation, $items)` and `removeOrphansByOwner($owner, $relation)`, just like `UnitOfWork`.
- Pass an empty iterable to clear a link collection. A missing collection, an invalid element or a missing mapped child ID aborts the replacement. An owned `insertBatch` requires assigned child IDs.
- Custom `TransactionExecutor` implementations must provide `getScopeId(?int $level = null): ?int`. Use a new ID for each open transaction or savepoint. Subclasses of `AbstractDbTransactionExecutor` inherit this behavior and use `getLevel()` for depth.
- `persistAll()` and `removeAll()` flush the explicit queue without scanning unrelated managed objects. Call `flush()` to save other edits. When full and partial updates are queued together for one instance, the full update takes precedence.
- Regenerate all mappers and data access classes. Entity and collection regions now share `RegionPersister`. Retire the old cache namespace once all workers have switched.
- Custom `TransactionHookExecutor` implementations must accept `addAfterCommitCallback(callable $callback, bool $synchronize = false): void` and run synchronization callbacks before observers. A split client with a replica and sticky reads requires transaction hooks for writes in a transaction.
- Supply shared maps when constructing `MapperRegistry`. Custom mappers must implement `IdentityMapAware` and `SnapshotAware` for map injection. Use a first-class callable to register an invokable factory.
- PDO clients require exception mode and associative rows. Explicit parameters must be `[value, type]` pairs. Streams are buffered once per execution from their current position.
- Regenerate mappers, object constructors, data access classes and lazy proxies together. Lazy collections require `ArrayObject` or a public `clear()` without required arguments. Use an eager select for a single association with a discriminator.
- Backed properties with PHP hooks require a declared default when receiving a generated key. This allows rollback to restore the previous value.
- A missing child in a `LEFT JOIN` now clears the association. Allow `null` on optional links. Select every key column and the full projection for keyless associations.
- Redis and Memcached use a new region version key.
- Custom `TimestampRegion` implementations must issue a fresh integer stamp on every update. Query cache invalidation in an open transaction requires `TransactionHookExecutor`.
- Relation `cacheUsage` requires a collection with a mapped secondary select. Single and batch selects must use the same result map. Streaming and locking selects cannot populate the collection cache.
- Implementations of `WriteGraphMapper` now synchronize snapshots in `insertGraph()` and `updateGraph()`. Custom implementations must record the final ID and the fields actually written, including any version increment.
- A graph insert with `idStrategy="generated"` requires a missing ID and a mapping that supplies the new key. Key assignment requires a concrete object parameter and a reversible property or accessor pair.
- Composite transactions require at least one participant and reject clients that report no transaction support. The no-op executor now returns `false` on commit or rollback without a scope.
- Hybrid PHP statements inherit the XML mapper's policies. Text substitution requires an explicit mode.
- Reference each bulk item by its collection name, for example `#{users.id}` with `bulkParam="users"`. The unused `bulkChunk` attribute is now rejected. Automatic tenant and audit columns require an explicit column list and `VALUES`.
- On PostgreSQL, request generated keys with `returning="id"`. PDO no longer reads the connection's most recent sequence value. Providers implementing the internal `ProviderCapabilities` contract must declare `lastInsertId` support.
- Keyset pagination owns the outer sort and page size. Pass all cursor fields with non-null values. `after([])` restarts pagination.
- Locking reads require an active transaction on the mapped client. Custom implementations of the internal `TransactionCapabilitiesProvider` contract must implement `isTransactionActive()`.
- Standalone PHP attributes now pass the same argument and result checks as XML mappings. For objects, reference an XML result map with `#[ResultMap]`. Class names in `resultType` are rejected during generation.
- The `seed` command selects the requested MySQL database before listing tables or executing SQL.
- The XML schema remains at `resources/xsd/mapper-v1.xsd`. The [SQLite example](https://github.com/vinogradsoft/archetype-examples) is a standalone application with a Composer lock file.
- Run database tests with `composer test-e2e` from a source checkout. The library CLI no longer includes the development-only `ci-e2e` command.
- Composer metadata now matches the BSD 3-Clause license. OPcache is optional.

### Fixed

- Code generation rejects static mapper methods, returns by reference and unsupported compound types before writing files. Diagnostics name the interface and method. Nullable types, inherited methods, default arguments and parameters passed by reference remain supported.
- Inherited parameter types resolve `self` in the declaring interface across PHP versions. A query cannot return that interface via `self` or by name. Internal methods such as `Countable::count()` retain their tentative return types.
- A variadic parameter such as `int ...$ids` supplies an array to `<foreach collection="ids">`. Binding the whole array to one scalar placeholder now fails during parsing.
- CLI reports preserve paths containing console markup. Schema actions that cannot use mapping inputs reject them before connecting to a database or verifying a plan chain.
- `schema diff` and `schema plan` now read the same merged XML as `codegen` and `diagnostics`. A module can reuse result maps and SQL fragments from a package. Hybrid mappers apply XML overrides before adding PHP statements.
- XML merging preserves both named and default SQL profiles. Only the matching profile is replaced. The CLI reports malformed or empty XML with the source path and lists the files involved in a merged mapping error.
- `diagnostics` reports SQL validation as successful only when it ran. The input count includes each distinct XML path and the parsed count reflects merged mappers.
- Regenerate database snapshots before planning migrations. MySQL 8.4 exports now detect the selected database and retain table, column, index and constraint metadata. Exported types come from the database's SQL type declarations. Comparing `integer` with `int` or MariaDB's `int(11)` no longer schedules an unnecessary column change.
- On MySQL and MariaDB, adding a primary key to a table without one now issues just `ADD PRIMARY KEY`. Rolling back a dropped key works on both servers.
- Schema plans and SQL diffs now use one driver for both directions. An XML mapping paired with a snapshot inherits its driver and schema, so adding a table produces both `CREATE TABLE` and the corresponding `DROP TABLE`. When neither input supplies a driver, pass `--db pg` or `--db mysql`. Missing, unsupported or conflicting drivers stop SQL generation with exit code `2`.
- The mapper XSD now compiles on recent libxml versions. It declares property maps, projections and indexes explicitly so editors can validate their structure.
- Strict schema hooks accept system interpreter paths such as `/usr/bin/env` when the OS provides them through symlinks. Hooks that name a project-local alias for the same interpreter are rejected.
- XML parsing and merging preserve explicit separators between adjacent conditions and includes. A line beginning with the PHP nowdoc delimiter in a multiline query no longer breaks the generated class.
- Code generation checks all outputs against each other and mapped types before writing. The CLI also reports conflicts across inputs in dry runs. Query class IDs must be valid, nonreserved PHP names.
- Built-in client factories release their registry without waiting for PHP cycle collection. Keeping an HTTP client no longer retains unrelated database connections.
- Offset paging now merges size and offset independently. A Criteria offset no longer hides a page size. Existing SQL bounds, including `LIMIT offset, count` and `FETCH FIRST`, take precedence.
- Generated filters precede named windows and projection grouping. Trailing comments after a semicolon no longer detach added clauses. Quoted marker text stays intact and PostgreSQL keeps the case of projection aliases.
- Criteria, cursors and loop variables keep distinct bindings. Ordinary comments no longer leave dangling separators or empty conditions in dynamic SQL.
- Relation loading checks the full select signature and validates direct batch item bindings against the mapped key before generation. Batch grouping recognizes prefixed columns of embedded keys.
- Link replacement loads single proxies, reads collections and checks the original target IDs before deleting rows. Empty effective field masks leave links untouched. Orphan removal selects the relation by owner class and property.
- Graph writes, attach and merge dispatch on the concrete mapped class. Cascades follow discriminator cases and propagate updates through intermediate owners without a local update statement.
- Detaching an owned child checks its ID and evicts stale state. Subtype writes synchronize the root cache after commit and keep unrelated primary key lookups managed.
- Owned batch writes synchronize child identities and snapshots. Automatic change detection skips fields already written by an earlier cascade in the same flush. Conflicting automatic updates of evicted instances fail before they can overwrite a computed value.
- Scalar insert keys must survive conversion. Generated mappers check that custom key accessors preserve the identity of the affected row.
- Locking reads check the original transaction or savepoint during binding, execution and hydration. A cursor cannot continue yielding locked rows in a replacement transaction.
- Scalar ID conversions that change the identity key fail before registration. Keep identifiers with significant leading zeroes as strings.
- Strict numeric conversions reject out-of-range integers, non-finite floats, underflow to zero and lossy conversion of integers to floats.
- The mapper checks the incoming row before refreshing fields. A failed or rolled-back locked refresh invalidates the affected instance. Even an earlier queued write cannot restore these values to the database.
- Inherited private fields now use the declaring class for hydration, parameter binding and generated keys. Numeric discriminators match across PDO integer and string results.
- Rolling back a read restores replaced relation properties and makes lazy proxies loaded in that scope retry on the next method call.
- The write queue preserves its keys during aggregate sorting and checks its targets before each graph operation. A callback in an earlier operation can no longer redirect a later write to a different row.
- Primary key lookups preserve SQL arguments even when their names match generated lookup or cache variables.
- A PDO query observer that closes or replaces the current transaction or savepoint cannot pass a successful result to another scope. On SQL failure the original exception takes precedence.
- A managed operation stops if application code replaces its transaction at the same depth. A retry checks the parent scope and a multi-client commit checks each participant.
- Generated reads with transaction hooks discard new identity entries on rollback. Locking reads that changed an existing object detach it on rollback. Managed cursors reject rows after the original transaction ends.
- Mapper factory failures now reach the caller during automatic change detection. A successful flush retains work queued during SQL execution for the next flush.
- Batch writes avoid premature updates of later items. Bulk operations validate existing keys and transaction ownership before updating snapshots. Map changes follow the actual connection's savepoint during coordinated writes. Clearing managed state prevents rollback from restoring discarded entries.
- PDO preserves boolean, integer and binary values with native and emulated prepares. Invalid bindings fail before writing. Streams and mutable objects bypass result caches.
- SQL and cache logger failures no longer mask errors, interrupt invalidation or report a committed statement as failed.
- Cached collection reads no longer rewrite a hit or restore an evicted row. Mappers verify entity IDs and metadata and rebuild incomplete collection entries.
- Sticky reads start at the outer commit. Rolled-back writes leave the previous window intact. Commit observers see synchronized cache regions.
- Client and mapper registries detect circular dependencies and allow failed factories to be retried. Replacing a connection outside a transaction invalidates its dependent registrations.
- Query cache keys distinguish database clients. Transactions bypass query and collection caches. Invalidations follow commits and savepoints, including partially successful bulk writes in autocommit mode.
- Clearing an in-memory query region releases its rows even in long-running workers. A late query result or the loss of a region version key can no longer revive invalidated rows. Memcached lifetimes longer than 30 days now work for entries and locks.
- Generated signatures qualify class and global constants in the declaring scope. Generation rejects private default constants and object initializers that cannot be reproduced as valid PHP.
- Flat batch selects can consume a stream without buffering the whole result. Batch loaders group SQL rows by the original foreign key and preserve managed objects. Composite keys match across integer and string representations while preserving significant leading zeros.
- Lazy collections use the actual methods of their base class, including `ArrayObject` offset access. A failed query can be retried on the next access.
- A confirmed rollback restores generated keys, identities and snapshots, including changes made in released savepoints. Direct graph writes no longer cause a second update on the next flush.
- Managed and queued objects cannot redirect a write by changing their IDs. Reattaching the same instance preserves pending edits. Explicit updates through a detached copy evict the stale managed instance. Orphan removal retains generator input for retries and evicts deleted children.
- A recursive `flush()` fails before it can repeat a batch. Work scheduled by commit callbacks survives until the next flush, even if a later callback throws.
- `persistAll()` and `removeAll()` pin keys as input arrives. Repeated references count once for scheduling, the bulk threshold and the return value. Conflicting instances fail before the first write. Failed bulk operations restore the incoming queue.
- Generated graph writes preserve edits made by SQL observers for the next flush and detect changes to write targets between statements. Regenerate mappers to pick up these checks.
- A bulk callback that uses graph writes preserves their partial snapshots across savepoints. Custom graph mappers should pass the written object as the last argument of `SharedSnapshotMap::put()`.
- A failing rollback callback now raises `AfterRollbackException` after the remaining callbacks run. Automatic retries stop if state restoration fails, a hook replaces pending work, or a scheduled key changes.
- PostgreSQL transactions aborted by a caught SQL error can no longer report a successful commit. After an InnoDB deadlock, further statements remain blocked until the transaction is unwound.
- The transaction manager checks nesting levels before automatic flush and commit. The coordinator now checks all participants for known failures before committing the first one. A failed composite commit stops subsequent commits and rolls back the remaining scopes. A successfully released savepoint leaves the caller's outer transaction open.
- Tenant, visibility and cursor conditions now apply to every branch of a disjunction, including substituted predicates. Multi-row inserts receive policy values in every tuple. An explicit insert column that duplicates a policy column is rejected.
- Skipped inserts and conflict updates no longer assign a previous row's ID. Missing keys return `null` for nullable methods and raise an exception for required keys.
- Dynamic SQL isolates nested loops, local bindings and embedded queries. Placeholder parsing respects quoted text and comments. Invalid placeholders and out-of-scope bindings fail during mapping.
- Query conditions preserve `OR` precedence. Positional parameters are counted before modifying a query. Unions preserve each branch's bindings, sorting and limits.
- Offset-only queries work on SQLite, MySQL and MariaDB. Negative limits and offsets are clamped to zero. `fetchOne()` respects `limit(0)`.
- Pessimistic reads apply a single lock after filters and pagination, use MariaDB shared-lock syntax and refresh clean managed objects. Local edits and incompatible cache settings produce explicit errors.
- MySQL prepared statements keep separate cache entries for numeric and text bindings so a later text key selects the intended rows.
- Schema migrations can add missing metadata columns on MySQL 8.4.
- Generated criteria bind values for comparisons, ranges and lists.
- SQL filters, pagination and audit assignments respect row locks, quoted text and parameter names such as `:limit`.
