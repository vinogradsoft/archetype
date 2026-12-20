# Identity, writes and transactions

[Documentation](index.md) · [Mapping](mapping.md) · [Unit of work reference in Russian](../ru/reference/unit-of-work.md)

The [SQLite tutorial](getting-started.md#read-update-and-verify) reads a station, changes the temperature and calls `flush()`. Why does a change to a plain PHP property lead to an `UPDATE`? Start with the objects that share responsibility for that one write.

## Connect a generated mapper

The generated `Registry::create()` and `DataAccess` constructor accept `ClientRegistryInterface`. You can supply a registry with `get()`, `has()` and `names()`. The built-in `ClientRegistry` resolves clients lazily and reuses them. You can [register a client factory](#register-a-client-factory) to create connections from application settings.

In `run.php`, two registries answer different questions. `ClientRegistry` knows which connection to use. `MapperRegistry` knows which mapper handles a `Station`.

1. Register the database client with `ClientRegistry`. The default client name is `default`. The tutorial registers an existing `PdoClient` so each query sees the same in-memory database.
2. Create `$context = new SessionContext()` and call `WeatherRegistry::create($clients, $context)`. The factory creates the mapper, data access class and object constructor.
3. Register the ready mapper with `new MapperRegistry([Station::class => $weather], $context)`. The registry checks that the mapper belongs to this exact context.
4. Construct `UnitOfWork` with that registry and the transaction manager of the connection that performs the writes.

The mapper uses its identity map and snapshot map from construction. Calls through `$weather`, a repository wrapping it or `$mappers->getMapper(Station::class)` all track the same objects. You can read before registration and still flush that edit. A ready mapper from another context causes an `InvalidArgumentException` when the registry is constructed.

For a standalone mapper, call `WeatherRegistry::create($clients, new SessionContext())`. Give independent requests or jobs separate contexts, even when they reuse a connection or an L2 cache. To share tracked objects across registries, explicitly pass one context to each registry. Each `UnitOfWork` owns its own queue. Clearing managed state clears both maps for everyone using that context and the calling unit's queue.

### Upgrade to SessionContext

1. Update the library and all callers in the same build. Pass an `Archetype\Mapper\SessionContext` as the second argument of generated `Registry::create()` methods and the third argument of direct mapper constructors, before any cache arguments.
2. Replace separate map arguments to `MapperRegistry` with one context. For a [factory](#register-a-mapper-factory), accept the context provided by the registry. Migrate custom stateful mappers to `ManagedMapper::sessionContext()`. If your application already has a query named `sessionContext`, rename both its interface method and the corresponding statement.
3. Regenerate **all** mappings into a clean output directory, rebuild the autoloader and deploy the generated PHP and its callers together. Restart long-running workers. Older generated classes refer to removed interfaces and cannot run with this version.

## Understand a managed object

Suppose you read `MSK-01` twice before calling `flush()`. Between the two reads, you set the temperature to `15`.

- The **identity map** remembers the instance for the station's class and key. An ordinary managed read can return that very object, including your edit. This can happen even if the mapper runs another `SELECT`.
- The **snapshot** still records `12`, the value originally read. With automatic change detection, `flush()` sees the difference and calls the update named by `StationMap`.
- The **database** holds `12` until the update runs. In the tutorial, `clearManagedState()` makes the final lookup build a fresh object from the stored row. A [scalar query](mapping.md#declare-a-query-with-php-attributes) can also show you the database value.

Keep the ID stable after loading or scheduling an object. During automatic change detection, `flush()` checks each writable object's type and ID against its managed key. The snapshot map uses that key to compare the current values with the original ones. If the snapshot is missing, the unit of work schedules a full update.

A second instance with the same key cannot join a queued write. If you explicitly update a detached copy, the mapper evicts the previous managed instance. Read the object again before making further edits.

### Decide when to write

For an ordinary edit to a managed station, `$work->flush()` is enough. To insert a new station or remove an existing one, first define the corresponding statements in your mapping. The tutorial only defines an update.

For explicit writes, use the same `UnitOfWork` that tracks your objects. Suppose you assign a new station the code `MSK-02`. Call `add()` to insert it. Calling `persist()` with that code would schedule an update, even if the row does not exist.

| Operation | Effect |
| --- | --- |
| `add($entity)` | Schedule an insert. Supply an assigned ID or leave a generated ID empty |
| `persist($entity)` | Schedule a full update for an entity with an ID |
| `remove($entity)` | Schedule a deletion or cancel a pending insert of the same instance |
| `flush()` | Detect changes, execute pending writes and clear the completed queue |
| `clear()` | Discard the pending queue while keeping managed objects and snapshots |
| `clearManagedState()` | Discard the queue, shared identity map and shared snapshots |

By default, `persist()` rejects an entity with a missing ID before changing the queue. To schedule an insert instead, map an insert statement and set both `idStrategy="generated"` and `persistMissingId="insert"` on the result map. The database assigns the ID during `flush()`.

Try calling `clear()` immediately before `flush()` in the original script. The final reading is still `15`. Although the queue is empty, change detection still sees the edit. Replace that first `clear()` with `clearManagedState()` and the final reading is `12`. In a worker, finish pending work before clearing managed state between jobs.

## Use a transaction

Restore the original `run.php`. Replace the assignment `$station->temperature = 15;` and the explicit `$work->flush();` with this block.

```php
$work->transactional(static function () use ($station): void {
    $station->temperature = 15;
});
```

The script still prints `12` and `15`. `transactional()` runs your callback, flushes pending work and commits. An exception that leaves the callback triggers a rollback.

### See what a rollback changes

Replace just the block above with this one. Leave the last `clearManagedState()` and the final read in place.

```php
try {
    $work->transactional(static function (UnitOfWork $inside) use ($station, $db): void {
        $station->temperature = 15;
        $inside->flush(\Archetype\Mapper\FlushOptions::joinExisting());
        $rows = $db->select("SELECT degrees_c FROM weather_stations WHERE station_key = 'MSK-01'");
        echo 'Inside the transaction: ', $rows[0]['degrees_c'], PHP_EOL;
        throw new DomainException('Reading rejected');
    });
} catch (DomainException $error) {
    echo $error->getMessage(), PHP_EOL;
    echo 'PHP object: ', $station->temperature, PHP_EOL;
}
```

Run `php run.php`. This time the explicit flush makes the change visible on the same connection before the exception.

```text
12
Inside the transaction: 15
Reading rejected
PHP object: 15
12
```

The database rolled back the update. The variable `$station` still points to the object you edited. To discard that edit, clear managed state and use the fresh instance returned by the next read. Restore the original example before trying another exercise.

### Decide whether a failed operation can be repeated

On failure before commit, `transactional()` restores the queue it received. With `TransactionHookExecutor`, a confirmed rollback restores generated IDs, incremented versions and the affected entries in the identity and snapshot maps.

An `AfterCommitException` means the write has already committed. Do not repeat it. Commit callbacks can queue work for the next `flush()`. Calling `flush()` recursively while a flush is in progress raises `LogicException`.

An `AfterRollbackException` means the database rolled back but a callback failed. All remaining rollback callbacks still run. Inspect `$error->callbackFailure` for the first failure and `$error->getPrevious()` for the original operation error, if any. Clear the session and reload the affected objects before issuing new writes. Automatic retries require the same queued operations, instances, field masks and keys after rollback.

Leave the transaction open for `transactional()` to finish. Close any additional savepoints before returning. Ending the original transaction and starting another at the same depth aborts the automatic flush or commit. The replacement belongs to the caller. A retry also requires the original parent scope.

### What happens to related objects

With transaction hooks, rolling back a read removes the objects first loaded within that scope from the identity map and restores their previous snapshot entries. A released savepoint passes its rollback work to the parent. A commit keeps those objects managed. Clearing managed state prevents a later rollback from bringing back discarded entries.

When a join builds a new graph, rollback detaches it while preserving the links between its new objects. A constructor, getter or setter that replaces the active transaction or savepoint during hydration prevents the new object from being registered.

When a read replaces an association, collection or back-reference, rollback restores the previous property value if it still matches the assigned value (`===`). This includes a secondary query on a separate connection. Ordinary uninitialized typed properties return to their uninitialized state. Restoration requires writable storage. It cannot undo setter side effects or in-place edits to a collection, or unset a hooked property.

A lazy proxy first loaded inside a rolled-back transaction or savepoint reloads on the next intercepted method call. A lazy collection must extend `ArrayObject` or have a public instance method `clear()` with no required arguments. The proxy clears partial contents before retrying a failed load. For a single association whose class depends on a discriminator, use an eager select. A lazy collection can contain multiple subtypes.

Finish consuming a managed stream within the transaction or savepoint that opened it. If another transaction replaces that scope, the mapper rejects the next row before registering it.

### More than one connection

Use `withTransaction()` with transactional clients only. The coordinator rejects clients such as HTTP that report no database transaction support. Before committing the first connection, it checks every participant's scope ID and looks for known failures such as a PostgreSQL statement error caught by application code. Commits run sequentially. A subsequent failure can still leave a partial commit.

Inside a multi-client bulk operation, map changes made by a generated mapper follow the query connection's savepoint. Rolling it back restores those entries immediately. Bulk synchronization skips changes already applied by the mapper.

For applications that already control the transaction boundary, check [transaction scopes](../ru/reference/transactions.md) and [flush options](../ru/reference/unit-of-work.md). For concurrent updates, see [optimistic locking](../ru/reference/optimistic-locking.md).

## Retrieve the inserted key

On PostgreSQL, declare the key in the mapping. For example, a method `add(string $label): int` can use the following statement.

```xml
<insert id="add" returning="id">
  INSERT INTO tags (label) VALUES (#{label})
</insert>
```

The key comes from the affected row. PostgreSQL's `LASTVAL()` can refer to a sequence used by an earlier statement on the same connection. The PostgreSQL client leaves `lastInsertId` empty and rejects implicit key retrieval before writing. MySQL and SQLite support implicit IDs for ordinary inserts. For `ON CONFLICT DO UPDATE` use `returning="id"` to retrieve the existing key.

If `ON CONFLICT DO NOTHING` skips a row, a nullable key method returns `null`. A method that requires a key throws. The mapper leaves the object's key unchanged in both cases. Use a `bool` return type without key mapping when you only need to know whether a row changed.

Choose `string` for keys with significant leading zeroes or values beyond the PHP integer range. A lossy conversion raises `UnexpectedValueException`. A key supplied via `keyFromParam` is checked before the insert. A returned key can only be checked after the statement runs. Use a transaction if rejecting that key must also undo the insert.

If a generated key maps to a backed property with PHP hooks, declare a default value such as `= null` on a nullable ID. PHP cannot unset a hooked property on rollback. The generator rejects this mapping without a declared default, even if the constructor normally assigns the key.

## Write a graph

A graph write can save an owner together with its children. For example, changing an order might replace its links to products and update the quantities on the order lines. Decide which records the owner controls before choosing the [relation mapping](../ru/reference/association-mapping.md).

### Choose the update for each object

Map each concrete class that participates in a write. A relation accepts its declared type and the variants listed in its discriminator. The concrete map selects the SQL for each write. All variants share the root identity space and its entity cache. After commit, a subtype write evicts the affected key or refreshes it through the root lookup for `read_write`.

An owned update can pass through an intermediate owner that has no update of its own. Call `updateGraph($owner)` in that case. A partial update needs an update statement with a `fields` parameter on the owner.

### Replace links or detach children

When a link declares `unlinkByOwner`, the mapper reads and validates all replacement targets before it deletes the links. It loads a single lazy proxy before reading the ID. For a collection or iterator it holds the targets and their IDs in memory until replacement. Assign `[]` to clear a collection explicitly. A nullable single association can be cleared with `null`. Use a transaction for the complete write, since a database constraint can still reject a later statement.

When deleting an owner with `deleteMode="detach"`, a statement taking a child removes that child from the identity and snapshot maps. A statement taking only the owner can affect unseen rows, so the mapper evicts the entire child type. Save pending changes before calling the mapper directly. A rollback restores the previous entries.

### Save children in batches

An owned `insertBatch` needs assigned keys for all variants. The mapper records child identities and snapshots per chunk. For a direct `CASE id WHEN … THEN … END` update over the same IDs, it advances only the mapped fields that the statement assigns.

When the compiler cannot identify the assignments, the mapper evicts the affected children. Reload them before editing them again. If an evicted child also has an automatic update pending, the unit of work rejects that flush to protect the database result. An explicit update remains an explicit request.

## Flush a queue or write a batch

Use `flush()` to save pending operations and detected changes. Use `persistAll()` or `removeAll()` when the input to the operation is a specific set of objects. See the [batch walkthrough](../ru/tutorials/batch-operations.md) for an example.

### Which changes belong to a flush?

A flush includes work scheduled by `preFlush` and `onFlush`. Once SQL execution starts, newly scheduled operations belong to the next flush. A failed write restores the original batch and discards additions from that attempt. Multiple field masks for an instance are combined. An explicit `persist()` requests a full update even when the same instance also has a partial mask.

The queue retains its keys during aggregate sorting. Before each graph operation the unit of work checks that its target still has the scheduled ID. If an earlier callback changes a later target's ID, the flush stops before using that ID. With transactions disabled, earlier SQL statements remain in effect.

Generated writes capture field values before executing SQL. Edits made by an SQL observer remain visible to the next flush. The snapshot includes generated keys, the updated optimistic version and any row hydrated by `RETURNING` with `assignToParam`. A change to an assigned key during a write or to tracked fields between statements of one insert or update interrupts the operation.

### How batches count and group objects

`persistAll()` and `removeAll()` read the entire input before writing and capture each key as the iterator yields its object. Repeating an instance counts once, in order of first appearance. Two different instances with the same identity are rejected. The return value and `bulkThreshold` use this distinct object count.

Regular batches merge requests with pending changes before the first flush. Removing a pending insert cancels it. Batches process the explicit queue and skip the session-wide scan. Call `flush()` separately to save other managed edits. Each batch commits independently by default. Wrap the call in `transactional()` for a shared rollback on one connection.

### When you supply a bulk callback

When a bulk callback is selected, the ORM drains the earlier queue and rechecks the input keys. Keep the transaction and assigned keys unchanged. Inserts may assign distinct missing IDs.

The callback may queue future work. Calling `flush()`, `persistAll()`, `removeAll()` or `transactional()` again on the same unit of work during a write throws. A failed callback or rolled-back commit restores the queue as it stood at callback entry. An exception after commit preserves queued work. In autocommit mode, successful statements can remain committed if a later check fails.

If the bulk callback calls a graph mapper, `persistAll()` keeps that mapper's snapshot, including the mask of a partial update. Rolling back a savepoint removes the writes made within it. For custom bulk SQL, write each submitted object in full and leave its properties equal to the stored values when the callback returns. The ORM uses these properties for its snapshot.

## Connect to a server database

For a server database, `registerPdoPg()` and `registerPdoMy()` create named PostgreSQL and MySQL clients. Provide connection settings from the application environment. Choose a matching client name in the mapping when using multiple connections.

### Read replicas and connection changes

With `registerReadWrite()`, SQL reads use the primary during a transaction. The `stickySeconds` interval starts after a successful autocommit write or the outer commit. Rolled-back writes do not extend it. With a replica and a positive interval, transactional writes require a primary with `TransactionHookExecutor`. The interval belongs to this client instance.

When replacing a connection to the same data source, register the new factory outside an active transaction. A subsequent `get()` rebuilds dependent clients, including read/write pairs. Existing references keep their original connection. When changing databases or tenants, start with fresh registries and a separate cache namespace.

### PDO settings and bindings

`PdoClient` requires `PDO::ERRMODE_EXCEPTION` and `PDO::FETCH_ASSOC`. It binds integers, booleans and nulls using their native PDO types. An explicit binding is a pair such as `[$id, PDO::PARAM_INT]`. A stream is read from its current position into memory once per execution. Repeated occurrences of that parameter receive the same bytes. The client clears binary bindings before returning a statement to the cache.

## Lock a row

Use `lock="update"` on a `<select>` to reserve rows for a write, or `lock="share"`
to allow other shared readers. Start a transaction on the mapped client before
calling the method. Keep the dependent write in that transaction. With read/write
splitting, the transaction routes the read to the primary.
When `UnitOfWork::transactional()` runs inside an existing transaction on the
same connection, releasing its savepoint keeps the row locked until the outer
transaction ends.

`lockWait="nowait"` requests an immediate error on a row conflict.
`lockWait="skip_locked"` skips busy rows, so a queue can appear empty while
another worker holds the remaining jobs. See the [two-worker example](../ru/reference/pessimistic-locking.md).
PostgreSQL and MySQL 8.4 use `FOR SHARE`. MariaDB uses `LOCK IN SHARE MODE`.
SQLite and HTTP clients do not support this mapping option.

### What a locking read can refresh

The mapper computes a snapshot before registering a new instance. A locking
read refreshes a clean managed instance and its snapshot. It checks the
incoming columns, conversions and read-only values before assigning fields.
If hydration or the new snapshot fails, the mapper detaches the instance.
A setter may already have changed it.

A missing snapshot, local edits, a different discriminator type or a changed
read-only field cause a `LogicException`. Finish local changes before locking.
Keep the original transaction and savepoint open while binding arguments and
consuming results, including scalar and detached streams. Replacing a savepoint
at the same depth raises a `LogicException`. Use the transaction executor for
all boundaries.

### Recover after a failed or rolled-back refresh

If a locking read changed the object's tracked values, a rollback with
transaction hooks detaches it and discards the refreshed snapshot. References
held by application code still contain those values. Clearing managed state
cancels pending detachments from the old session. An instance attached after
the clear keeps its own snapshot even if it has the same key.

After a failed or rolled-back refresh, the session rejects graph writes,
`attach()` and `merge()` for the discarded instance. Even a `persist()` queued
before the refresh will fail at `flush()` with a `LogicException`. If the queue
still contains that instance, save any other pending changes you need to
reapply, then call `clear()` to discard the whole queue. Reload the row and
apply the intended edits to the fresh instance.

## Read through the cache

The identity map answers “which PHP object represents this key?” A query cache answers “can I reuse the rows from an earlier query?” Keeping those questions separate helps explain what you see inside a transaction.

Without caching, use `Registry::create($clients, $context)`. With an L2 region configured, you can pass `Registry::create($clients, $context, $factory, $logger)`. The optional parameters are named `l2CacheFactory` and `l2CacheLogger`. Only a query cache adds these dependencies to `DataAccess`. The mapper receives them for entities or collections.

A query with `cacheTtl` caches rows by client name, region, SQL and bound values. Without a factory, the cache belongs to a single generated `DataAccess` instance. Use a shared factory to reuse entries between mappers. Assign separate cache namespaces to deployments that use the same client names for different databases.

Bindings and result rows containing streams or objects bypass caching. An entity cache hit must match the requested ID and the row metadata. A collection stores ordered IDs. A hit does not renew the lifetime of its target entities. If a target disappears, the mapper rebuilds the list.

### Reads and invalidation in a transaction

Query and collection reads bypass the cache while their client has an open transaction. This includes lazy loads and `cacheMode="refresh"`. The identity map still owns managed objects. When a batch loads a collection, SQL rows determine membership even if a managed object has an unsaved foreign key change.

Writes invalidate query regions after the outer commit. Rolling back a savepoint cancels invalidations requested within that scope. A custom executor must implement `TransactionHookExecutor` for transactional writes that invalidate queries. In autocommit mode, a failed `bulkParam` operation can leave earlier items committed. Archetype invalidates affected query regions on partial success. Use a transaction on one connection when the entire batch must succeed or roll back together.

### Loading collections

To cache a collection, use `cacheUsage` on a `collection` with a secondary `select`. The single and batch selects must use the same result map and cannot stream or lock rows. See the [L2 reference](../ru/reference/l2-cache.md) for configuration.

Moving a comment from post 42 to post 43 invalidates both lists. Include `postId` in the comment's `resultMap` so the mapper can recover the previous owner from a complete snapshot without another query. A property declared only in a `writeMap` may still hold its PHP default after a read.

For an incomplete snapshot, the generator looks for a separate previous key in the `WHERE` clause, such as `post_id = #{comment.oldPostId}`. If the clause cannot supply the entire key, a lookup by ID can supply it before the write. Without a reliable source, compilation rejects an unconditional move. The same error appears in `diagnostics --no-sql` and `codegen`. A dynamic `<set>` can still allow a text edit while rejecting an unsafe move before SQL runs. A snapshot with an explicit null owner allows attachment. A snapshot of the text alone cannot establish who owned the comment.

Use a simple equality in the outer `WHERE` for each previous key component. It must hold in every query variant. Two separate `<when>` branches that restrict the post and tenant respectively cannot supply a composite key. Subqueries and local `<foreach>` and `<bind>` variables cannot supply it either. In a query with a joined table, use the target table's alias. Nested block comments and ambiguous string escapes can prevent the compiler from proving that the key is unchanged. Configure a lookup by ID for complex conditions.

Use the same physical column in `WHERE` and `SET`. For a read alias such as `post_id AS post_owner_ref`, check `post_id` when moving a comment. The PHP property and the read alias may name other table columns. Supply every component of a previous composite key together. Use a lookup by ID if an `OR` also allows a mix of old and new components.

Keep each owner assignment under the corresponding field mask. For example, a check on `fields.postId` cannot guard `post_id = #{comment.postId}` inside `<if test="fields.body">`. Without another source for the previous key, compilation rejects that update.

Quoted columns and comments count just like plain assignments. For example, both `SET "post_id" = #{comment.postId}` and `SET post_id /* fk */ = #{comment.postId}` can move the comment. If generation now rejects an update, supply the previous key separately in `WHERE` or configure a lookup by ID. Regenerate mappers that cache collections. If older code moved items, evict the affected lists after all workers have switched.

Partial updates use only the selected fields to change the key. If the database holds `(tenantId: 7, postId: 42)` and the mask selects only `postId`, moving the comment to post 43 invalidates `(7, 42)` and `(7, 43)` even if the object has an unsaved change to `tenantId`.

A direct update that changes the key discards the stale snapshot. A subsequent move needs a fresh read, an explicit previous key or a lookup. When a direct delete lacks a current key and both sources are available, deleting the owner uses the `WHERE` value and deleting a member uses the lookup.

On one client with transaction hooks, collection invalidations run after the outer commit. Rolling back a savepoint restores the previous snapshot and cancels invalidations scheduled in that scope. In autocommit mode, invalidation follows the write immediately. A direct update or delete that affects zero rows leaves the lists cached.

For flat, uncached batch selects, `stream="true"` lets the mapper consume rows as they arrive. The resulting objects still occupy memory. `batchChunk` limits parent keys per query. Nested mappings combine rows across chunks before assembling the graph.

### Logging SQL and cache operations

SQL and cache loggers are diagnostic observers. Their exceptions cannot turn a completed write into a failure or hide the database exception. Monitor the log sink separately.

Leave the caller's transaction and savepoints open in a PDO query logger. If a logger changes the current scope, the client raises `LogicException` before returning a successful result or completing a fully consumed cursor. A logger may open and close its own savepoint. If the SQL itself fails, the original database exception takes precedence.

## Register a client factory

For one connection, pass a factory with no arguments to `register()`. To reuse a factory across several configurations, give it a key with `ClientFactoryProvider`. The following example uses `sqlite` as the provider key and `reports` as the client name. Save it in the [tutorial directory](getting-started.md) and run `php provider.php`. It prints `42`.

### `provider.php`

```php
<?php
declare(strict_types=1);

use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\ClientFactoryProvider;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;

require __DIR__ . '/vendor/autoload.php';

$openSqlite = static function (string $name, array $params): PdoClient {
    $config = ['connection_name' => $name, 'path' => $params['path']];
    return new PdoClient(new class($config) extends AbstractPdoDatabaseAccess {
        public function getDsn(): string
        {
            return 'sqlite:' . $this->params['path'];
        }
    });
};

$clients = new ClientRegistry();
$clients->registerProvider(new ClientFactoryProvider('sqlite', $openSqlite));
$clients->registerUsingProvider('sqlite', 'reports', ['path' => ':memory:']);
$clients->get('reports')->update('CREATE TABLE totals AS SELECT 42 AS amount');
echo $clients->get('reports')->select('SELECT amount FROM totals')[0]['amount'], PHP_EOL;
```

`registerUsingProvider()` installs the factory. The first `get('reports')` calls it with the client name and parameters. The second call reuses the connection, so it can read the in-memory table. Replacing a provider affects future registrations in that registry. Register the same client name again to replace an existing connection.

A provider that installs several factories can implement `ClientProviderInterface`. Its `register()` method takes a `ClientRegistrationInterface` which includes `registerReadWrite()`. If the implementation only needs to register a factory, it can accept the narrower set of operations in `ClientRegistrarInterface`. Built-in providers accept `BuiltInClientRegistrarInterface` for PostgreSQL, MySQL and HTTP registration. Generated code retrieves clients through `ClientRegistryInterface::get()`.

For a custom client that implements `ProviderCapabilitiesProvider`, set the `dialect` argument of `ProviderCapabilities` to an `Archetype\Sql\SqlDialect` case. For example, `SqlDialect::MariaDb` selects MySQL comment syntax and the MariaDB shared lock clause. Set feature flags according to the actual connection. When the dialect is unknown, automatic selection falls back to the primary SQL variant.

## Implement a custom mapper or transaction executor

The generated mappers and the built-in database executors already follow these contracts. This section is for applications that supply their own implementations.

### Register a mapper factory

For lazy creation, `MapperRegistry` creates a context by default. Each factory receives it when the corresponding class is first requested.

```php
use App\Weather\Station;
use App\Weather\WeatherRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;

$mappers = new MapperRegistry([
    Station::class => static fn(SessionContext $context) => WeatherRegistry::create($clients, $context),
]);
$weather = $mappers->getMapper(Station::class);
```

The registry caches the result only after checking its context. A factory that returns a mapper from another context raises `InvalidArgumentException` and can be retried. The registry reports dependency cycles. It treats an invokable object as a ready mapper. Use `$factory(...)` to register its first-class callable as a factory.

For a custom mapper that tracks objects, implement `Archetype\Mapper\ManagedMapper`. Store the supplied context in a readonly property, return it from `sessionContext(): SessionContext` and use its `identityMap` and `snapshotMap`. Objects without managed state can register directly without implementing this interface.

During automatic change detection, the registry skips unrelated classes and read-only mappers. A registered factory that throws or returns an invalid value stops the flush before the write begins. Correct the factory and repeat the flush.

Generated methods resolve default constants in the scope that declared the method. Use accessible constants or enum cases in repository and lazy class signatures. Pass objects explicitly if the default would require a `new` expression.

### Track custom graph writes

Generated graph methods record snapshots on insert and update, including direct calls outside `UnitOfWork`. Custom `WriteGraphMapper` implementations must do the same through the registry's `SharedSnapshotMap`. Call `$snapshots->put($type, $key, $snapshot, $writtenFields, $tx, $entity)` with the written instance. For a partial update, include only the fields actually written in `$writtenFields`. Regenerate all classes together when upgrading.

Custom `WriteGraphMapper` implementations must accept the owner as the first argument of `removeOrphans(object $owner, string $relation, iterable $items)` and `removeOrphansByOwner(object $owner, string $relation)`. Choose the delete operation using both the owner class and the relation name. Regenerate the mapper, data access class, object constructor and lazy proxies together.

### Keep transaction scopes distinct

Custom implementations of `TransactionExecutor` must implement `getScopeId(?int $level = null): ?int`. Return the current ID by default, or the ID at the requested one-based depth. Return `null` for inactive levels. Assign a fresh ID for every successful begin, including savepoints. Remove closed levels before running callbacks. `AbstractDbTransactionExecutor` manages these IDs. Use `getLevel()` in subclasses and route transaction boundaries through the same executor.

For each executor, the ORM synchronizes cache entries and routing before ordinary after-commit observers run. Custom implementations of `TransactionHookExecutor` must accept `addAfterCommitCallback(callable $callback, bool $synchronize = false): void`. Run the synchronization group first and preserve registration order within each group. A released savepoint transfers its groups to the parent. A rollback discards them.
