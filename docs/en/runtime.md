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

Share a context only when each type and ID identify the same row across all mappers. Use separate contexts and L2 namespaces for databases or tenants whose IDs overlap.

### Upgrade to SessionContext

1. Update the library and all callers in the same build. Pass an `Archetype\Mapper\SessionContext` as the second argument of generated `Registry::create()` methods and the third argument of direct mapper constructors, before any cache arguments.
2. Replace separate map arguments to `MapperRegistry` with one context. For a [factory](#register-a-mapper-factory), accept the context provided by the registry. Migrate custom stateful mappers to `ManagedMapper::sessionContext()`. If your application already has a query named `sessionContext`, rename both its interface method and the corresponding statement.
3. Regenerate **all** mappings into a clean output directory, rebuild the autoloader and deploy the generated PHP and its callers together. Restart long-running workers. Older generated classes refer to removed interfaces and cannot run with this version.

## Set the tenant and author for graph writes

A graph write can call a scoped statement without a repository call from your code. Supply the values your application has authorized for the session. Keep one tenant per session and use a separate [cache namespace](#share-query-results-across-processes) for each independent visibility boundary.

```php
$session = new \Archetype\Mapper\SessionContext(tenant: 7, actor: 31);
$notes = NotesRegistry::create($clients, $session);
$registry = new \Archetype\Mapper\MapperRegistry([Note::class => $notes], $session);
$work = new \Archetype\Mapper\UnitOfWork($registry, $db->getTransactionManager());

$work->add($first);                   // Author 31
$session->setActor(42);
$work->markDirty($second, ['title']); // Author 42
$work->flush();
```

- The graph uses the session tenant for an active `tenantParam`. It uses the actor for `auditActorParam` on inserts and on updates with `auditUpdatedByColumn`. Deletes use only applicable policies. An audited detach can still require an actor. Give the two parameters distinct names.
- Each operation captures its actor when scheduled. Merged update masks keep the first actor. A removal that replaces an update captures its own context. Automatic changes capture the actor when `flush()` detects them. A cascade uses the root's values throughout. Clearing the current actor does not cancel a scheduled cascade. A child fully covered by it needs no second actor. An immediate graph call captures them at entry. A retry of the same queued operation keeps them.
- `persistAll()` and `removeAll()` capture each distinct item as it is received. The generated path checks the whole input before writing the first chunk. A custom bulk callback owns its SQL, scope and audit values. A graph it invokes directly uses the session at that call. [Owned batches](#save-children-in-batches) take only the collection. Use per-child statements when the write needs a tenant or actor.
- Direct repository methods still bind the caller's explicit arguments. `applyTenantScope="false"` disables the implicit tenant predicate for that statement. Review the SQL in either case. `PolicyScopeProvider` supplies read predicates and has no role in choosing an author.

A required value must be non-null and match the method argument and each mapped property or setter that receives it. Give the tenant and audit fields separate columns and properties. A mapped tenant value must agree with the session. Checks run before the first write. Correct a conflicting object before retrying. If the captured author was missing, call `clear()` to discard the pending batch, set the actor and schedule the intended operations again. Only clear a queue you are prepared to rebuild.

Map policy columns as mutable scalar properties when you want the graph to update them. Use [matching column names or a `writeMap`](mapping.md#filter-rows-for-each-organisation). Keep mapped tenant ID components assigned and stable. An ordinary protected insert or update of a keyed object must affect one row. Drivers that report zero for unchanged values can require a version increment. The graph synchronizes the tenant and written author fields with the object and snapshot. An UPSERT can leave the proposed values unconfirmed. [Reload after a conflict](#write-a-mapped-upsert).

The update chain shares one field allowlist. It excludes the active tenant and mapped author fields, including the creator when the update takes no actor argument. `markDirty()` rejects those keys. A direct `updateGraph()` drops them from the mask.

Leave [protected columns](mapping.md#protect-columns-in-graph-updates) out of the `SET` clause in full updates and in every `fields.*` branch, even under a different key. With a tenant or author policy, compilation fails if the compiler cannot determine which columns the statement writes. For example, in a masked update, write `title = #{doc.title}, code = #{doc.code}` as separate assignments in the same branch. A tuple target such as `(title, code)` cannot be checked.

Use unqualified targets such as `title` for portable mappings. With a fixed MySQL or MariaDB dialect, `UPDATE docs AS d` also permits `d.title`. Without an alias, use `docs.title`. In PostgreSQL the same notation can refer to a composite column. A dynamic `<where>` may be followed by a comment, a statement terminator or a clause supported by the database, such as `ORDER BY id LIMIT 1` on MySQL and MariaDB.

A transaction rollback restores graph-assigned fields and managed state. Entity cache eviction follows the outer commit. Without a transaction, earlier SQL and its effects can survive a later failure. Each independent `flushEvery` chunk has its own transaction unless you join an outer one.

**Upgrade** the runtime and regenerate the whole mapper set together. Pass the same session to the generated registry and `MapperRegistry`. Unscoped mappings can still use `new SessionContext()`. Update [custom graph writers](#track-custom-graph-writes) to pass the collection state through each cascade. See the [generated graph tests](../../tests/Integration/CodegenGraphWriteContextTest.php) for a complete SQLite example.

## Understand a managed object

Suppose you read `MSK-01` twice before calling `flush()`. Between the two reads, you set the temperature to `15`.

- The **identity map** remembers the instance for the station's class and key. An ordinary managed read can return that very object, including your edit. This can happen even if the mapper runs another `SELECT`.
- The **snapshot** still records `12`, the value originally read. With automatic change detection, `flush()` sees the difference and calls the update named by `StationMap`.
- The **database** holds `12` until the update runs. In the tutorial, `clearManagedState()` makes the final lookup build a fresh object from the stored row. A [scalar query](mapping.md#declare-a-query-with-php-attributes) can also show you the database value.

Each ID column used for an identity key must contain an integer, a string or `null`. The mapper checks the raw column before a lookup and throws `UnexpectedValueException` for booleans, floats, arrays, resources and objects. Normalize the column in SQL or in your database client. The integer `1` and the string `'1'` denote the same key. The string `'001'` remains distinct. In the domain model an ID converter may return a `Stringable` value object whose string form preserves the key.

The identity and snapshot maps use encoded keys. A single ID containing `:` gains one leading colon. For example, `'1:a1:b'` becomes `':1:a1:b'` while the pair `['a', 'b']` becomes `'1:a1:b'`. Pass the original ID to mapper methods and the public L2 API.

Keep the ID stable after loading or scheduling an object. A `null`, an empty string or the integer `0` in any ID component means the key is missing. The string `'0'` is valid. During automatic change detection, `flush()` checks each writable object's type and ID against its managed key. The snapshot map uses that key to compare the current values with the original ones. If the snapshot is missing, the unit of work schedules a full update.

The session records which properties each read supplied. If a join loads only `id` and `name`, leaving `address` at its PHP default does not trigger an update. A full update that would write that default throws `LogicException` before SQL runs. Load the missing fields first, for example with a wider `lookup="primaryKey"`.

If you assign a different scalar value to `address`, a wider read keeps your edit on the same object and uses the database value for change detection. You can also flush the edit directly when the writer has all the values it needs. To intentionally write the initial value, load the field first. Assigning the same value is indistinguishable from leaving it untouched.

A setter can initialize other fields. For example, `setName()` might also fill in `label`. If the query omits `label`, that side effect alone never schedules an update. A later read can still load the stored label. When completing a partial object, the mapper preserves scalar values you already loaded or edited.

A second instance with the same key cannot join a queued write. If you explicitly update a detached copy, the mapper evicts the previous managed instance. Read the object again before making further edits.

### Call an update directly

For ordinary edits, use `flush()`. Use `updateGraph()` for an immediate graph write with cascades. A direct call such as `$weather->changeTemperature($station)` runs just that statement. It leaves explicit `persist()` and `markDirty()` requests in the queue, so they can still write the object again.

Check `write.singleRowUpdate` in the [`explain` report](cli.md#explain-a-mapper-statement). The compiler includes it when it can associate the statement with specific fields of one row.

- One result map with an ID names this statement as its only update. The map has tracked reads. All of them select plain columns or `*` from the same table on the same client.
- The method accepts one entity and optionally a `fields` mask. Each column receives the matching property directly. Each branch in a flat `<set>` tests its own field. Use simple names without aliases, getters, property hooks or converters.
- The `WHERE` clause consists of equalities on every ID component joined by `AND`. Extra predicates, computed assignments, version checks, bulk SQL and arbitrary dynamic branches fall outside this subset.

The mapper checks the key and the managed instance before and after the call. When the same object still has a snapshot and the driver reports exactly one affected row, the mapper merges the **bound values** into that snapshot, even for a `void` method. It preserves the loaded fields, edits made by SQL observers and changes to other objects. A subsequent automatic `flush()` skips the saved edit. This holds with or without a primary key lookup in any mapper in the session.

If a mapper reads `name` and `address` but only assigns `name`, changing `address` alone will not trigger its update. To save the address, register a write mapper that assigns it. The original address stays in the shared snapshot until that write succeeds.

Zero affected rows leave the snapshot unchanged. The next automatic `flush()` can retry the edit. Some drivers also return zero when values already match. Use graph writes with `optimisticLock` to detect version conflicts. If the declared ID matches multiple rows, the mapper evicts the key and a graph write also throws `RuntimeException`. A normal `flush()` rolls back its transaction. An exception after SQL cannot undo an autocommitted statement. If a successful update lacks a usable identity key, the mapper clears the type. Avoid triggers or implicit conversions that change the stored value if you rely on the bound value as your snapshot.

For **other direct SQL**, finish pending edits with `flush()` or `updateGraph()` first. Outside the [mapped UPSERT case](#write-a-mapped-upsert), a direct insert, delete or unrecognised update clears objects and snapshots for types mapped by the writer with a primary key lookup registered in the same session, even on failure. Rollback clears these types again. Commit evicts their registered L2 entity regions. Without a lookup, an old snapshot can cause a repeated write. Once the queue is empty, use `clearManagedState()`, evict affected caches as needed and reload.

A [managed batch](#if-a-batch-stops-partway-through) with `bulkParam` skips this type-wide cleanup when preparation fails before dispatch or all commands report zero rows. The graph knows the child IDs and can discard individual entries. An interrupted insert chunk leaves the proposed snapshots unconfirmed.

Use `TransactionHookExecutor` for direct managed writes in a transaction. A confirmed single-row update invalidates its key in registered entity regions after the outer commit. A graph update also evicts that key in neighbouring mappers. Even zero affected rows invalidate the entity key because the row may have disappeared. A direct call schedules eviction before SQL in an active transaction. If you catch an error and commit anyway, the next lookup can miss the cache. Rolling back a savepoint cancels its cache changes and restores the earlier snapshot. Your PHP object keeps its edited values.

Calling `DataAccess` itself bypasses the mapper. Treat such a write as external SQL and clear affected managed state and caches explicitly.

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
| `clearManagedState()` | Discard the queue, shared identity map and snapshots |

By default, `persist()` rejects an entity with a missing ID before changing the queue. To schedule an insert instead, map an insert statement and set both `idStrategy="generated"` and `persistMissingId="insert"` on the result map. The database assigns the ID during `flush()`.

Try calling `clear()` immediately before `flush()` in the original script. The final reading is still `15`. Although the queue is empty, change detection still sees the edit. Replace that first `clear()` with `clearManagedState()` and the final reading is `12`. In a worker, finish pending work before clearing managed state between jobs.

If you keep an object after `clearManagedState()`, `attach()` takes its current values as the new baseline. Within the same session, a retained partial object stays partial across `attach()` and `merge()`. A full update still checks for missing fields. The session uses weak references so that this protection ends when you release the object.

An unread nullable scalar without a default, such as `public ?string $label`, can still be uninitialized after `attach()`, `merge()` or `snapshot()`. Assigning `null` to it then counts as an edit. If the property already held `null`, assigning it again leaves the value unchanged.

Clearing only the snapshots preserves the checks for unloaded fields, even when a rollback restores a deleted object. If the rollback undoes a newly loaded relation, the mapper also removes its loaded flag.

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

### Retry a collection write

Suppose you queued a book with actor 10. Its first entry conflicted with an existing row. After a confirmed rollback, the book is still queued. Replace the entry in the same `ArrayObject` and call `flush()` again.

```php
$session->setActor(72);              // Applies to future operations.
$book->entries[0] = new Entry(22);
$work->flush();                      // Writes entry 22 with actor 10.
```

Each explicit `flush()` reads the current arrays and repeatable collections, including nested ones. You can add or remove children or replace the container. An automatic transaction retry **inside** that call rechecks the same children selected by policy validation. Their fields can still change. Keep IDs and tenant values stable. The explicit list passed to `removeOrphans()` is fixed when you schedule that operation.

- A `Generator`, a `NoRewindIterator` or a custom iterator implementing `Archetype\Mapper\SinglePassCollection` supplies one finite sequence. A retry of the same queued operation can reuse the completed sequence. Replace the source to change its contents or recover from an interrupted read.
- An `AppendIterator` is repeatable only if every part is repeatable, including nested parts. With two `ArrayIterator` instances, a new `flush()` sees edits to either one. If either part is a `NoRewindIterator`, the queued operation replays the entire sequence in its original order, after any outer filters. To change that sequence, replace the whole input with a fresh one.
- An `IteratorAggregate` normally supplies an iterator on each new call. Returning a fresh iterator lets the mapper see changes. Returning the same generator reuses its sequence. If the factory itself can only run once, implement `SinglePassCollection` alongside `IteratorAggregate`. Ordinary iterators must support another traversal. Read errors propagate.

The mapper buffers references to validated children and single-pass inputs. Allow memory for the whole buffered collection even with `batchChunk`. For a new operation, including after `clear()`, provide a fresh single-pass source. See the [SQLite examples](../../tests/Integration/CodegenRelationWriteContextTest.php).

### What happens to related objects

With transaction hooks, rolling back a read removes the objects first loaded within that scope from the identity map and restores their previous snapshot entries. A released savepoint passes its rollback work to the parent. A commit keeps those objects managed. Clearing managed state prevents a later rollback from bringing back discarded entries.

When a join builds a new graph, rollback detaches it while preserving the links between its new objects. A constructor, getter or setter that replaces the active transaction or savepoint during hydration prevents the new object from being registered.

When a read replaces an association, collection or back-reference, rollback restores the previous property value if it still matches the assigned value (`===`). This includes a secondary query on a separate connection. Ordinary uninitialized typed properties return to their uninitialized state. A dynamic property that previously held `null` retains that explicit value. If the property was absent, rollback removes it. Tracking does not invoke magic accessors. Restoration requires writable storage. It cannot undo setter side effects or in-place edits to a collection, or unset a hooked property.

A lazy proxy first loaded inside a rolled-back transaction or savepoint reloads on the next intercepted method call. A lazy collection must extend `ArrayObject` or have a public instance method `clear()` with no required arguments. The proxy clears partial contents before retrying a failed load. For a single association whose class depends on a discriminator, use an eager select. A lazy collection can contain multiple subtypes.

Finish consuming a managed stream within the transaction or savepoint that opened it. If another transaction replaces that scope, the mapper rejects the next row before registering it.

### More than one connection

Use `withTransaction()` with transactional clients only. The coordinator rejects clients such as HTTP that report no database transaction support. Before committing the first connection, it checks every participant's scope ID and looks for known failures such as a PostgreSQL statement error caught by application code. Commits run sequentially. A subsequent failure can still leave a partial commit.

Inside a multi-client bulk operation, map changes made by a generated mapper follow the query connection's savepoint. Rolling it back restores those entries immediately. Bulk synchronization skips changes already applied by the mapper.

When several statements write **one managed identity** and any participating connection has an active transaction, they must share one transaction executor. A single snapshot cannot follow independent commits. Separate children can still use different clients. A graph checks the executors needed by later cascade steps before sending an earlier write.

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

For a key without a backing property, the generated mapper calls the getter to save the old value in an active transaction with rollback hooks. On rollback it passes that value to the setter. Regenerate mappers when upgrading or changing these accessors.

If a generated key maps to a backed property with PHP hooks, declare a default value such as `= null` on a nullable ID. PHP cannot unset a hooked property on rollback. The generator rejects this mapping without a declared default, even if the constructor normally assigns the key.

## Write a mapped UPSERT

When a `resultMap` names an [UPSERT](mapping.md#choose-an-upsert-dialect) as its `insert`, direct mapper calls and graph inserts share the same invalidation plan. Finish unrelated edits of the same type first. A conflict can select a different row or copy only some fields. After a positive row count the mapper discards the affected identity and snapshot. If it cannot prove the key, it detaches the **whole type** in that session, including any unsaved edits. Reload to obtain a managed object. Even `returning="*"` with `assignToParam` can populate the argument without attaching it. A skipped `DO NOTHING` leaves the previous snapshot in place. Local edits to a managed object can still be pending.

No preliminary `SELECT` runs. A lookup by the proposed ID could find a different row from the one selected by a unique index. The compiler uses the actual bound key only for a single row when a compatible lookup establishes the physical columns and both outcomes preserve that key. Otherwise it evicts the corresponding registered entity regions. Use canonical keys that match database equality and do not rely on implicit conversions or triggers to rewrite them.

Use a single mapper call per child if a conflict is possible. `insertBatch` cannot confirm the outcome for each child. A per-item `bulkParam` UPSERT is supported for independent statements without mapped identities or cached collections to invalidate. A single static multi-row `VALUES` statement has one result and may require broader eviction.

## Write a graph

A graph write can save an owner together with its children. For example, changing an order might replace its links to products and update the quantities on the order lines. Decide which records the owner controls before choosing the [relation mapping](../ru/reference/association-mapping.md).

### Choose the update for each object

When using automatic change detection, register the writer for every managed class you edit, including children saved through the owner. One mapper can serve both classes, for example `[User::class => $writer, Project::class => $writer]`. A cascade that saves the detected changes covers those fields for the current flush.

If both the user and a project change, `flush()` runs the owner's cascade before the automatically detected project update, even if you loaded the project first. If only a project changes and its only update is `updateBatch` on the user, schedule the owner explicitly with `$uow->persist($user)`. This requests a full update of the user and its owned graph.

Map each concrete class that participates in a write. A relation accepts its declared type and the variants listed in its discriminator. The concrete map selects the SQL for each write. All variants share the root identity space and its entity cache. After commit, a subtype write evicts the affected key or refreshes it through the root lookup for `read_write`.

An owned update can pass through an intermediate owner that has no update of its own. Call `updateGraph($owner)` in that case. A partial update needs an update statement with a `fields` parameter on the owner.

### Replace links or detach children

For a tenant-scoped `link`, per-item `unlink` or `detach`, the mapper checks the child against the captured tenant before the first write and again at the relation call. It chooses the map by the object's exact PHP class. For example, `Asset.organisation`, `Photo.account` and `Clip.company` can all map `org`. A `Photo` uses `account` even if its inherited `organisation` is empty. A regular tenant field may be `null`. A tenant in the ID must be set. `unlinkByOwner` and other owner-only calls need no child.

**When upgrading**, map the tenant column to one readable property per class. Use the same path in the `resultMap` and any `writeMap` for that argument and type. If neither maps the column, the compiler looks for a mapped field named by `tenantParam`. When the base map requires a tenant, every case needs a path. A shared base can have a tenant-specific case. A child with its own scoped writes also needs a path on each scoped relation call. Use one map per concrete class within the relation, even when several discriminator values select it. Resolve conflicts, then regenerate the mappers.

When a link declares `unlinkByOwner`, the mapper reads and validates all replacement targets before it deletes the links. It loads a single lazy proxy before reading the ID. For a collection or iterator it holds the targets and their IDs in memory until replacement. For an object read by the mapper, load the relation before replacing its links. An unloaded default collection cannot authorize deletion. Assign `[]` to clear a loaded collection explicitly. A nullable single association can be cleared with `null`. Use a transaction for the complete write, since a database constraint can still reject a later statement.

When deleting an owner with `deleteMode="detach"`, a statement taking a child removes that child from the identity and snapshot maps. A statement taking only the owner can affect unseen rows, so the mapper evicts the entire child type. Save pending changes before calling the mapper directly. A rollback restores the previous entries.

### Save children in batches

Use `insertBatch`, `updateBatch`, `deleteBatch` or `detachBatch` on an owned collection of shared records. A book that belongs to one organisation can still write a shared catalogue in batches. With three entries and `batchChunk="2"`, a multi-row insert issues two catalogue statements plus the book insert.

The compiler checks the child map and every `discriminator` case. It rejects the whole batch if any child map has a tenant column, a mapped field named by `tenantParam` or a tenant-scoped write. This includes columns resolved through a matching `writeMap`. Setting `applyTenantScope="false"` on the batch only disables the automatic SQL scope. Keep shared and tenant-specific records in separate maps if they need different rules.

An insert or update that needs an audit actor also requires a per-child method. A delete needs no actor. With only `auditCreatedByColumn` configured, an update must leave the creator intact. For example, `updateBatch` and `detachBatch` can use `SET book = 1` or `SET book = NULL` and build the ID list in `WHERE id IN` with `<foreach>`. If the compiler cannot determine which columns the `SET` clause writes, it rejects the batch.

**To migrate**, replace the batch operation with a [scoped graph write](#set-the-tenant-and-author-for-graph-writes). Give the method the tenant and any required actor parameters.

- Replace `insertBatch="addPages"` on the collection with `insert="addPage"` on the child map. A single-row insert now runs three times for three pages.
- Replace `updateBatch` and `deleteBatch` with `update` and `delete` on the child map. The same delete handles explicit orphan lists.
- Replace `detachBatch` with `detach` on the relation, whether the method uses `UPDATE` or `DELETE`.

Remove the corresponding batch parameter attributes. Remove `batchChunk` if no batch remains. Regenerate the mappers.

An owned `insertBatch` needs assigned keys for all variants. The mapper records child identities and snapshots per chunk. For a direct `CASE id WHEN … THEN … END` update over the same IDs, it advances only the mapped fields that the statement assigns.

When the compiler cannot identify the assignments, the mapper evicts the affected children. Reload them before editing them again. If an evicted child also has an automatic update pending, the unit of work rejects that flush to protect the database result. An explicit update remains an explicit request.

For a [per-item batch](mapping.md#write-one-statement-per-item), `batchChunk` bounds the input, prepared bindings and cache keys held for each invocation. A direct call takes its entire input as one chunk. Pass smaller groups to limit memory.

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

If the bulk callback calls a graph mapper, `persistAll()` keeps that mapper's snapshot, including the mask of a partial update. A graph UPSERT leaves the proposed state unconfirmed, so `persistAll()` skips creating a snapshot from the input. Rolling back a savepoint removes the writes made within it. For custom bulk SQL, write each submitted object in full and leave its properties equal to the stored values when the callback returns. The ORM uses these properties for its snapshot.

The ORM cannot tell which commands in arbitrary callback SQL succeeded. Use one transaction and let exceptions leave the callback. On success the unit of work schedules entity region eviction on its executor for each type with a custom write. This includes regions registered by other mappers in the same session. In an active transaction the executor must support hooks before the callback starts. Arrange collection and query invalidation after commit for your own SQL.

When the graph handles every object of a type in `persistAll()`, the graph controls the cache changes for that type. For example, a skipped UPSERT leaves an existing managed object and its cached row in place. A custom write for another object of that type still triggers region eviction.

## Connect to a server database

For a server database, `registerPdoPg()` and `registerPdoMy()` create named PostgreSQL and MySQL clients. Provide connection settings from the application environment. Choose a matching client name in the mapping when using multiple connections.

### Read replicas and connection changes

With `registerReadWrite()`, SQL reads use the primary during a transaction. The `stickySeconds` interval starts after a successful autocommit write or the outer commit. Rolled-back writes do not extend it. With a replica and a positive interval, transactional writes require a primary with `TransactionHookExecutor`. The interval belongs to this client instance.

When replacing a connection to the same data source, register the new factory outside an active transaction. A subsequent `get()` rebuilds dependent clients, including read/write pairs. Existing references keep their original connection. When changing databases or tenants, start with fresh registries and a separate cache namespace.

### PDO settings and bindings

Use integer PDO attribute keys in both `db_options` and `db_attributes`, for example `['db_options' => [PDO::ATTR_TIMEOUT => 5]]`. The client passes options to the constructor and applies attributes after connecting. A non-array value other than `null` or a string key such as `'timeout'` raises `InvalidArgumentException` before the connection factory runs. Omitting a setting or passing `null` uses the defaults.

`PdoClient` requires `PDO::ERRMODE_EXCEPTION` and `PDO::FETCH_ASSOC`. It binds integers, booleans and nulls using their native PDO types. An explicit binding is a pair such as `[$id, PDO::PARAM_INT]`. A stream is read from its current position into memory once per execution. Repeated occurrences of that parameter receive the same bytes. The client clears binary bindings before returning a statement to the cache.

For named SQL parameters, `PdoClient`, `SqlPolicyScope` and embedded `BindableQuery` objects accept the same case-sensitive keys. Use an ASCII letter or underscore first, then ASCII letters, digits or underscores. One leading colon is optional. Use `['id' => 7]` or `[':id' => 7]` for `:id`, even if the marker occurs twice. Passing both keys, a blank key, `::id`, `:1` or `user.id` raises an exception. Keep property paths such as `#{user.id}` in the mapping.

Direct PDO client calls also accept a zero-based list for positional SQL, for example `$db->select('SELECT ? AS a, ? AS b', [7, null])`. Keep named and positional inputs separate. For [queries built in PHP](mapping.md#build-a-query-in-php), the builder converts positional values to named parameters before embedding.

### MySQL and MariaDB session modes

You can keep `NO_BACKSLASH_ESCAPES` and `ANSI_QUOTES` enabled, separately or together. The former disables backslash escapes in strings and the latter makes double quotes delimit identifiers. Use `#{path}` for values containing backslashes. In a provider, use `new SqlPolicyScope('label = :label', ['label' => $label])`. Binding preserves the value even when the same name occurs twice.

The [mapper check](cli.md#targeting-one-database) protects the positions of filters and parameters. The value of a handwritten SQL literal can still depend on `sql_mode`. A mode-dependent quote in a runtime fragment raises `RuntimeException` before the query reaches the result cache or the client. This works with native and emulated prepares and cached statements. Archetype issues no extra query to read or change the mode.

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

The mapper checks the identifier separately and compares tracked values strictly by property name. A changed identifier, a missing snapshot, local edits, a different discriminator type or a changed
read-only field cause a `LogicException`. Finish local changes before locking.
Keep the original transaction and savepoint open while binding arguments and
consuming results, including scalar and detached streams. Replacing a savepoint
at the same depth raises a `LogicException`. Use the transaction executor for
all boundaries.

### Recover after a failed or rolled-back refresh

Rollback with transaction hooks detaches the object and discards the refreshed snapshot if a locking read changed tracked values or could refresh fields outside the snapshot, such as `write="never"`. This also applies to a savepoint rollback. References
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

A query with `cacheTtl` caches rows by client name, region, final SQL and active bindings. This includes the predicate and values supplied by `policyScopeParam`. Two methods can share a result when all four inputs match. Binding keys, order and PHP types matter. For example, integer `7` and string `'7'` have separate entries. Without a factory, the cache belongs to a single generated `DataAccess` instance. Use a shared factory to reuse entries between mappers. Assign separate cache namespaces to deployments that use the same client names for different databases.

Archetype serializes these inputs together, with byte lengths for strings and the exact bytes of floating-point values alongside the bindings. A NUL byte in SQL or a binary parameter cannot move a field boundary. The driver still determines which SQL it accepts. Use only trusted SQL for `raw` substitutions and bind application data.

Use the same PHP `serialize_precision` setting on all workers. Different settings can cause extra misses for floating-point bindings. Prefer `-1` to preserve the precision of floats in result rows serialized for Redis and Memcached.

**Upgrading query keys.** The logical key passed to a query region and its logger now starts with `q2:` followed by a 32-digit hexadecimal digest. Treat the whole key as opaque. Update all workers and CLI processes. Older workers can still read ambiguous entries. Expect a cold cache and extra SQL on the first reads. The new runtime never looks up the old keys. Let shared entries expire and restart long-lived workers to release in-memory entries. This change alone needs no mapper regeneration, namespace change or revision file reset. See the separate [collection key upgrade](#loading-collections) if you also cache collections.

Bindings and result rows containing streams or objects bypass caching. An entity cache hit must match the requested ID and the row metadata. A collection stores ordered IDs. A hit does not renew the lifetime of its target entities. If a target disappears, the mapper rebuilds the list.

Redis and Memcached keep the same serialized `['v' => $value]` envelope. Decoding disables PHP class instantiation with `allowed_classes => false`. A missing entry, a broken envelope or a stored `null` gives `null` at the region API. `false` and `0` remain distinct values. Treat each cache as a trusted internal service. Restrict write access and use a separate namespace per application, environment and tenant. A writer can replace cached rows or membership even when objects cannot be instantiated.

Region lists and diagnostics trim names, drop blanks, merge duplicates and sort as strings. For example, `"0"`, `"10"` and `"2"` appear in that order. A blank name in a lifetime setting or a statistics event is an error. A rejected event leaves both the totals and the per-region counters unchanged.

### Share query results across processes

Pass an explicit nonblank `namespace` when constructing a Redis or Memcached factory, an `ArrayL2CacheFactory` with a supplied store, or a region directly. A private `new ArrayL2CacheFactory($config)` needs no namespace. Reuse that factory only within one visibility boundary. For example, to share a store inside a worker, use

```php
$store = new \Archetype\Cache\ArrayCacheStore();
$config = new \Archetype\Cache\RegionsConfiguration();
$east = new \Archetype\Cache\ArrayL2CacheFactory($config, namespace: 'directory:prod:east', store: $store);
$west = new \Archetype\Cache\ArrayL2CacheFactory($config, namespace: 'directory:prod:west', store: $store);
```

Choose stable names at application startup from trusted configuration for the logical database and who can see its rows. Keep the namespace across reconnections. Exclude credentials, DSNs, object IDs and arbitrary request values. A bound tenant parameter affects the query key. Connection state and permissions can also affect visibility. If changing the author changes read access, start a fresh session with the appropriate registries and factory. Custom factories must isolate all regions, locks, versions and query revisions together.

If groups can see overlapping rows, a write must invalidate every affected group. The built-in factories invalidate only their own namespace. Where you cannot coordinate this, omit shared caching for those results and keep any local cache within a single visibility boundary. Remove `cacheTtl` to disable query caching altogether.

When leaving the implicit `archetype:l2` namespace, stop old writers and readers, then start all workers and the CLI in a fresh namespace. Never allow writers in just one namespace while both groups serve cached results. Retire the old regions with their original configuration only if you own them. Allow old entries to expire or remove only known obsolete keys and revision files after the last user stops. Never flush the entire service.

For Redis or Memcached, pass the absolute path of a private writable directory as `queryRevisionDirectory` when the mapper caches query results. Create it outside the generated tree. Every reader, writer and CLI bootstrap sharing a namespace must see **the same files**. Entity and collection caching alone needs no directory.

Create a real directory with mode `0700` under a trusted parent. Run every worker and the CLI as its owner with `ext-posix` and `posix_geteuid()` available. Keep ownership, access and all parent paths stable while the cache is in use. Each `*.revision` file must be a regular file owned by that user with exactly one link. Neither the directory nor the file may allow group or other writes.

Set `umask 0077` **before starting** the processes and check any inherited ACLs. With ordinary POSIX permissions this creates files with mode `0600`. A file with `0644` is also accepted. On every open, including creation, Archetype checks the actual permissions of both the open file and its directory entry. A permissive mask such as `0002` can leave an empty `0664` file. Archetype refuses to use it and leaves the permissions unchanged. Reads go straight to SQL without filling the cache, writes requiring invalidation stop before DML and manual eviction reports an error.

Before upgrading, check existing journals as well as process settings. A permission change alone cannot establish that old revisions are valid. If anyone else could write them, stop **all** users of the namespace, provision a fresh private directory, switch every process to a new namespace and restart them together. Keep old journals and entries out of the new setup. Never replace live journals while a writer can hold a lock. This permission check alone requires no mapper regeneration.

Configure the Redis client with `Redis::SERIALIZER_NONE` and leave it unchanged while the cache is in use.

```php
$factory = new \Archetype\Cache\RedisL2CacheFactory(
    $redis,
    new \Archetype\Cache\RegionsConfiguration(defaultLifetime: 60),
    namespace: 'directory:production',
    queryRevisionDirectory: '/run/myapp/query-revisions',
);
```

For Memcached, replace `new \Memcached()` with `MemcachedMetaClient`. It speaks the [Meta text protocol](https://docs.memcached.org/protocols/meta/) over TCP and needs a server with CAS enabled. Configure a private endpoint or a trusted proxy. The built-in client has no SASL, TLS or compression options. It rejects nonzero item flags and preserves CAS tokens as decimal strings.

```php
$cache = new \Archetype\Cache\MemcachedMetaClient(timeoutMs: 1000, maxItemBytes: 1_048_576);
$cache->addServer('memcached', 11211);
$factory = new \Archetype\Cache\MemcachedL2CacheFactory(
    $cache,
    new \Archetype\Cache\RegionsConfiguration(defaultLifetime: 60),
    namespace: 'directory:production:meta',
    queryRevisionDirectory: '/run/myapp/query-revisions',
);
```

Call `addServer()` once per endpoint before the first operation. Every worker and CLI process must use the same list in the same order. The client distributes keys by hash across this list and reconnects on the next operation after an I/O error. During migration stop the old writers and use a fresh namespace, especially if keys were compressed, prefixed or distributed by `libmemcached`. Change namespaces when changing the server list.

On a single host a shared `tmpfs` keeps this check in memory. Across hosts, require coherent file contents, atomic append, `flock` across processes and working data synchronization. Separate container filesystems break this guarantee. Keep the directory mounted for the lifetime of the workers. Never restore older revision files alongside live cache entries.

A cache hit reads one revision file and requires no SQL. Before a write, the mapper records invalidation for each affected region with a live revision. Synchronizing the record on disk can add write latency. While the writer holds the region, other readers use SQL and skip cache publication. After commit the first reader establishes a fresh revision. A late query result keeps the revision captured before its `SELECT`. A normal rollback can restore the previous revision. Overlapping writes may cause an extra miss.

If Redis or Memcached is unavailable, reads fall back to SQL and writes can still commit. The first connected reader ignores old entries even if the writer exits immediately after commit. An unavailable revision directory also sends reads to SQL, but a write requiring invalidation fails **before SQL** if it cannot record the change. Fix the directory before retrying.

A connection lost while the database is still executing a write is a separate failure. If the server commits after the writer has exited, a reader may have cached an earlier result in the meantime. Suspend cached reads for those regions, wait for the server to finish, check the outcome and evict the regions before resuming. Do not retry a confirmed write. Use a database connection that can see the commit when refilling the cache.

The guarantee covers writes with automatic invalidation enabled and the configured regions. For external SQL, evict the affected regions after commit, for example with `$registry->evictQueryRegions(['users.list'])`. Query region eviction changes the logical revision. Old entries may remain in the backend until expiry. `regionEvictions` records completed invalidations, including a successful fallback clear.

Custom transaction executors must implement `TransactionHookExecutor` and return a fresh outer scope ID from `getScopeId(1)` for each new transaction. A write inside a transaction that requires invalidation fails before SQL if either is missing.

**When migrating from timestamp regions to shared query revisions**, upgrade all workers together. Regenerate the mappers, configure the shared directory and start with a new cache namespace. Custom `L2CacheFactory` implementations must return `QueryRevisions` from `getQueryRevisions()`. Its `current()` returns an opaque string or `null` to bypass caching. `beginInvalidation()` must protect readers before SQL and return a completion callback accepting `true` for invalidation or `false` for confirmed rollback. Shared implementations must remain safe if the callback never runs.

### Reads and invalidation in a transaction

Query and collection reads bypass the cache while their client has an open transaction. This includes lazy loads and `cacheMode="refresh"`. The identity map still owns managed objects. When a batch loads a collection, SQL rows determine membership even if a managed object has an unsaved foreign key change.

Before issuing a write, the mapper reserves each query region it will invalidate. In memory, this applies to every factory using the same `ArrayCacheStore` and namespace. Until the last writer finishes, reads in that region go to SQL without filling the cache. For example, if a SQL logger looks up a user while handling an autocommit `UPDATE`, that lookup runs a `SELECT`. The next ordinary read after the write can cache the new result.

The outer commit invalidates the old revision and clears the in-memory rows. Releasing a savepoint transfers its reservations to the parent. Rolling back a savepoint cancels only the reservations made within it. After a confirmed rollback, an unexpired in-memory entry can still serve a hit unless another write or eviction invalidated it. If the executor discards both completion callbacks because it cannot confirm the rollback, the in-memory cache invalidates the old revision.

**Restart long-lived workers with the updated runtime.** This in-memory fix alone requires no mapper regeneration or key migration.

A custom executor must implement `TransactionHookExecutor` for transactional writes that invalidate queries. In autocommit mode, a failed `bulkParam` operation can leave earlier items committed. The mapper also invalidates after an exception from a single write because a client can lose the reply after commit. Use a transaction on one connection when the entire batch must succeed or roll back together.

For both direct and graph writes, the **writing client's executor** needs `TransactionHookExecutor` in an active transaction when managed state or cache synchronization depends on completion. The mapper throws `LogicException` before the first change if hooks are missing. Preparatory reads can still run. `FlushOptions::withoutTransaction()` leaves any existing transaction in effect. Autocommit and statements without managed state or cache invalidation can still use a plain `TransactionExecutor`.

After commit, a `read_write` graph refresh uses a designated lookup on the client that wrote the row, including the actual `insertBatch` client. If no such lookup exists or an earlier synchronization callback has already started a new transaction, the mapper evicts the key. It also evicts the key in neighbouring entity caches registered in the same session.

### Declare a row lookup for L2

Each entity entry records its source projection. The mapper checks the source, result map and required column names before using the row. A mismatch or an older entry without this information causes a cache miss. Different projections in the same region share one slot per ID, so a write can evict that ID for all readers. Separate frequently alternating projections into different regions only if your application invalidates each region on writes.

Mark one select per result map in each active SQL profile. A method name or a parameter named `id` never selects a lookup.

```xml
<select id="findCommentById" resultMap="CommentMap" lookup="cache">
  SELECT c.id, c.post_id, c.body FROM comments c WHERE c.id = #{wanted}
</select>
```

In a hybrid mapper, keep the result map in XML and declare the method once with attributes.

```php
#[Select('SELECT id, post_id, body FROM comments WHERE id = #{wanted}', lookup: 'cache')]
#[ResultMap('CommentMap')]
public function findCommentById(int $wanted): ?Comment;
```

- `lookup="cache"` lets the mapper rebuild collection members, recover an old owner and refresh a `read_write` entity after a graph write. Calling the method directly still runs SQL. Hydration can reuse a managed instance.
- `lookup="primaryKey"` also allows a public call to reuse an object before SQL. Use a single root lookup per identity type, the `default` client throughout the mapper and a result map without relations.
- Without either marker the mapper can still use a cached entity, a complete snapshot or a previous key supplied in `WHERE` when applicable.

Return one entity, optionally nullable. Bind each ID column to its own non-nullable `int` or `string` in simple equalities joined by `AND`. The interface determines argument order. Use static SQL on one table with unquoted columns or `*`. Column aliases require `AS`. Use the table qualifier for a column with a name such as `x.current_user`. A SQL value such as `NULL AS body` cannot supply a mapped column. An aliased ID must match its physical write column or, without one, the mapped ID column or property. Select every mapped column, including discriminator variants and the inputs for secondary selects. Only `cache` allows secondary relations. Joins, additional predicates, filters, locks and query caching are incompatible with either marker. The application must ensure the declared key is unique.

The loader uses a lookup on the collection query's client. Old-owner recovery checks the write client and table for each side of the relation. Include every physical owner column, even if only the write map declares it. For example, `post_id AS previousOwner` is valid. Run `explain --statement updateComment --json` with the mapper input to see `lookup`, `lookupClient` and `oldKeyColumns`. A missing or ambiguous row, a different ID or an absent owner column stops the write before the mutation. An explicit SQL `NULL` means there was no owner. An unusable row during a cache read can trigger a reload of the whole collection.

For an internal lookup with an `int` argument, a string such as `"10"` must survive conversion to an integer and back without any change. For example, `"010"` or a value outside the PHP integer range cannot identify that row. Use a `string` ID throughout the mapping if leading zeros matter. A failed conversion prevents the write when the previous owner depends on that lookup.

**Upgrade existing mappers.** Mark any previously inferred lookup explicitly. Check each profile with `diagnostics --strict --no-sql` and regenerate the classes together. Stop old writers, switch all workers to the new build and clear affected collection regions before resuming traffic. Old entries can retain members moved by an earlier build.

### Loading collections

To cache a collection, use `cacheUsage` on a `collection` with a secondary `select`. The single and batch selects must use the same result map and cannot stream or lock rows. See the [L2 reference](../ru/reference/l2-cache.md) for configuration.

Pass the loader's parameter names to `containsCollection()` and `evictCollection()`. The mapper puts them in signature order. With an untyped `comments($postId)`, `['postId' => 2]` and `['postId' => '2']` address separate lists. With `comments(int $postId)` both select the integer key, while `'02'` cannot identify that key. Use a `string` parameter to preserve leading zeroes. The same rules apply to each component of a composite key. Floating-point keys preserve the exact double even when workers use different `serialize_precision` settings.

A stream, an object or an excessively nested argument bypasses both the collection lookup and the cache fill. The mapper passes the binding to the client without reading the stream. Client binding errors still propagate. For such arguments `containsCollection()` returns `false` and `evictCollection()` does nothing.

A declared `float` widens integer inputs before a direct call, lazy initialization, batch binding or API lookup. Thus `1` and `1.0` share this typed address. Untyped values stay distinct. So do positive and negative floating-point zero. A declared `string` uses PHP string conversion for scalar arguments. Use consistent PHP `precision` settings for text bindings across workers.

[Batch collection reads](mapping.md#batch-a-collection-select) use a SQL position per match or a checked exact integer key. Each miss with an opaque argument or an explicit PDO `[value, type]` pair uses a one-element batch. Other misses stay grouped. Lists are published after all chunks, hydration and assignments for the load succeed. A flat map preserves duplicates. A nested map coalesces rows by ID within each list. The cache stores ordered IDs, including an empty list for a successful query without matches.

**Upgrade collection keys.** Regenerate every mapper with the matching runtime. Drain old readers, writers, queue workers and CLI jobs before resuming on the new build. Clear affected collection and entity regions or choose a fresh namespace. All processes must switch together. New readers and writers use only `c3:` and ignore `c2:` lists, so an old writer could leave a new list stale. Expect extra queries while the new regions warm up.

A collection can share rows with its ID lookup when the compiler verifies the same client, profile, table and physical source for every required column. Otherwise only rows from the collection's own query can populate it. If a cached member has a different projection or lacks a required field, the mapper reloads the collection in one query.

In `column="{postId=id}"`, `id` belongs to the post. For a loader with `WHERE post_id = #{postId}`, the mapper invalidates lists using the comment's `post_id`. A more complex loader, for example one with additional filters, may leave the column ambiguous when both maps use `id`. If compilation rejects the write, select `id AS post_id` on posts, map `<id property="id" column="post_id"/>` on the post and use `column="{postId=post_id}"` on the collection.

For a cached collection, pass objects with initialized keys to batch methods. A move checks all old rows before capturing the new owner keys. For an exact equality a null owner on one side of the move skips just that side. When the current key is the only evidence of an existing owner, a missing or null component stops the batch before SQL changes any row. A commit evicts each affected list once per batch when the writer can identify the keys.

For precise member invalidation, declare `keyComparison="exactInteger"` on the collection, including a single-owner or lazy select. The compiler also requires a known integer signature, direct column comparisons, and evidence for every affected address. An owner's own edit may invalidate just its old and new arguments when both are known exactly. An unproven join, `ABS`, collation aliases, float, boolean or unknown representation can affect additional lists, including previously empty lists. The mapper then clears the affected region. This also covers changes to order or membership with an unchanged key. Eviction follows a confirmed write in autocommit or the outer commit in a transaction. A rollback or confirmed zero affected rows leaves the lists intact. Use `evictCollection()` for one address or `evictCollectionRegion()` for external changes of uncertain scope.

Moving a comment from post 42 to post 43 invalidates both lists. Include `postId` in the comment's `resultMap` so the mapper can recover the previous owner from a complete snapshot without another query. A property declared only in a `writeMap` may still hold its PHP default after a read.

For an incomplete snapshot, the generator looks for a separate previous key in the `WHERE` clause, such as `post_id = #{comment.oldPostId}`. If the clause cannot supply the entire key, a lookup by ID can supply it before the write. Without a reliable source, compilation rejects an unconditional move. The same error appears in `diagnostics --no-sql` and `codegen`. A dynamic `<set>` can still allow a text edit while rejecting an unsafe move before SQL runs. A snapshot with an explicit null owner allows attachment. A snapshot of the text alone cannot establish who owned the comment.

For a single-row write that uses a snapshot or a lookup, bind the same ID in the outer `WHERE` on every branch. Bind each changed owner column directly to its mapped value in `SET`. For example, use `UPDATE comments SET post_id = #{comment.postId} WHERE id = #{comment.id}`. A different property or an expression such as `#{comment.postId} + 1` can invalidate the wrong list. The compiler rejects that mapping. Prepare the new owner value on the object before the call.

Use a simple equality in the outer `WHERE` for each previous key component. It must hold in every query variant. Two separate `<when>` branches that restrict the post and tenant respectively cannot supply a composite key. Subqueries and local `<foreach>` and `<bind>` variables cannot supply it either. In a query with a joined table, use the target table's alias. Nested block comments and ambiguous string escapes can prevent the compiler from proving that the key is unchanged. With additional conditions, keep a direct ID equality when using a lookup.

Use the same physical column in `WHERE` and `SET`. For a read alias such as `post_id AS post_owner_ref`, check `post_id` when moving a comment. The PHP property and the read alias may name other table columns. Supply every component of a previous composite key together. Use a lookup by ID if an `OR` also allows a mix of old and new components.

Keep each owner assignment under the corresponding field mask. For example, a check on `fields.postId` cannot guard `post_id = #{comment.postId}` inside `<if test="fields.body">`. Without another source for the previous key, compilation rejects that update.

Quoted columns and comments count just like plain assignments. For example, both `SET "post_id" = #{comment.postId}` and `SET post_id /* fk */ = #{comment.postId}` can move the comment. If generation now rejects an update, supply the previous key separately in `WHERE` or configure a lookup by ID. Regenerate mappers that cache collections. If older code moved items, evict the affected lists after all workers have switched.

Only columns assigned by `SET` contribute new values to a composite key. This also applies to a static update that sets just one column. With a field mask, use the exact names in the tests. For `fields.tenantId`, passing `tenant_id` cannot select the field. If several key columns can change independently, use a flat `<set>` with a direct `fields.*` test on each assignment. An arbitrary condition that leaves the resulting tuple ambiguous prevents compilation. If the database holds `(tenantId: 7, postId: 42)` and the mask selects only `postId`, moving the comment to post 43 invalidates `(7, 42)` and `(7, 43)` even if the object has an unsaved change to `tenantId`.

A [confirmed direct update](#call-an-update-directly) records the new owner of a managed comment. The next move can reuse it. When the mapper cannot confirm the move, it discards stale owner data. A subsequent move may need a fresh read, an explicit previous key or a lookup.

Keep IDs and owner keys stable throughout a write. A lookup for the previous owner reuses the ID used to find the snapshot. Without a snapshot, the mapper keeps the original ID before adapting it to the lookup method's parameter type.

When preparing SQL can invoke application code, the mapper checks the prepared object keys against the active bindings. This includes `oldPostId` when the mapper used the `WHERE` clause to recover the previous owner. A mismatch stops that command before dispatch. For example, a getter returning `9` at binding time after the mapper prepared a move to post `8` aborts the move. If the mask updates only the comment text, the unsaved `postId` does not participate in this check.

Both a direct delete and a graph delete use a complete member snapshot when available, even if the in-memory object already refers to a different owner. This avoids a lookup before the delete. When a direct delete lacks both a current key and a complete snapshot and both fallback sources are available, deleting the owner uses the `WHERE` value and deleting a member uses the lookup.

On one client with transaction hooks, collection invalidations run after the outer commit. Rolling back a savepoint restores the previous snapshot and cancels invalidations scheduled in that scope. In autocommit mode, invalidation follows the write immediately. A direct update or delete that affects zero rows leaves the lists cached.

### If a batch stops partway through

In the [project mapping](../../tests/fixtures/xml/examples/cache-writes.xml), `moveProjects` is both a direct method and the graph's `updateBatch`. Project 41 starts with owner 7 and project 42 with owner 8. Use the client registry `$clients` with a single `default` connection and a shared L2 factory `$cache`.

```php
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\CacheWritesRegistry;
use Archetype\Mapper\SessionContext;

$writer = CacheWritesRegistry::create($clients, new SessionContext(), $cache);
$first = $writer->project(41);
$second = $writer->project(42);
$first->userId = 8;
$second->userId = 7;

$changed = $clients->withTransaction(
    ['default'],
    static fn(): int => $writer->moveProjects([$first, $second]),
);

$reader = CacheWritesRegistry::create($clients, new SessionContext(), $cache);
echo $changed, ' ', $reader->project(41)->userId, ' ', $reader->project(42)->userId, PHP_EOL;
```

The output is `2 8 7`. The move itself issues two old-owner lookups followed by two updates. Each list is evicted once for the chunk. If the second update violates a unique constraint, let the exception leave `withTransaction()`. Rollback cancels both moves and the cache changes. Read the rows in a fresh session. The PHP objects still hold your proposed values.

In autocommit, the first move survives that error. Both its old and new lists are invalidated before the exception reaches the caller. Between statements in the same chunk a reader may still see the old lists. If your application owns the transaction and the database permits a partial commit, invalidation follows that commit.

The mapper includes changed positions and the last attempted call if the client lost its reply. Confirmed zero-row results and unsent items contribute no list keys. The query region has a separate revision and can change even when all statements report zero rows.

Before the first write, the mapper checks the IDs used to look up previous owners and the new collection keys against their corresponding SQL bindings. A graph uses the original child IDs for this check even when collection caching is off. A mismatch, for example from a getter that changes its result, stops the whole chunk. Keep the transaction and savepoint unchanged while the mapper prepares cache keys and SQL bindings. A property hook that switches scopes during these reads can also stop a single managed write before SQL.

**Upgrade** by regenerating the mapper and data access classes together. Switch all writers, then evict any entity and collection regions that may still hold earlier data.

For a [mapped UPSERT](#write-a-mapped-upsert) that moves a comment from post 1 to post 2, a fresh session must reload both lists after commit. If the prior owner is uncertain, the mapper evicts the collection region, including other lists that share it. Even a body-only edit can affect ordering in the actual owner's list.

For `keyComparison="exactInteger"` with complete integer argument types, a proven stable owner or a new row with `DO NOTHING` can use just the bound collection key. For a member write the compiler checks the collection loader's equality predicates, such as `comments.post_id = #{postId}`, against the physical columns of the lookup. Both posts and comments can have an `id` column. A matching name alone gives no evidence about membership. Positioned batches, joins and ambiguous keys use region eviction. A skipped row schedules no collection eviction. Inspect `entityEvictions` and `collectionEvictions` in `explain --json`. Regenerate the mappers and evict previously affected regions after all workers switch.

For flat, uncached batch selects, `stream="true"` lets the mapper consume rows as they arrive. The resulting objects still occupy memory. `batchChunk` limits parent keys per query. Nested mappings combine rows across chunks before assembling the graph.

### Logging SQL and cache operations

`QueryLogger::forProduction($sink, slowThresholdMs: 50.0)` passes `null` for the bindings to `sink`, `traceHook` and `slowQueryHook` by default. This covers every value, including positional inputs, generated names, repeated parameters, loop items and subqueries. The database still receives the original bindings. The N+1 detector can still count distinct sets of values.

To log a count, supply a projection. This callback receives the original bindings once per event and replaces the default. The application is responsible for the contents of the array it returns. Returning `null` omits the bindings.

```php
use Archetype\Diagnostics\QueryLogger;
use Archetype\Diagnostics\QueryLoggerPolicy;

$logger = QueryLogger::forProduction(
    $sink,
    slowThresholdMs: 50.0,
    bindRedactor: static fn(?array $bind): array => ['count' => count($bind ?? [])],
);
QueryLoggerPolicy::assertProductionSafe($logger);
$db->setLogger($logger);
```

`new QueryLogger($sink)` exposes the original bindings by default. Replace calls to the removed `QueryLogger::redactBindValues()` with the production factory or your own `bindRedactor`. The policy accepts logging disabled or a `QueryLogger` with a configured redactor. It cannot inspect the callback's output.

SQL literals, trace context and returned execution plans can contain values. Review them separately. A configured `explainProvider` receives the original bindings. With redaction enabled, its exception text is replaced by `EXPLAIN failed` in `explain_error`. The default `info` level sends slow queries to the sink when a threshold is set. For every query, set `minLevel: 'debug'` and keep `sampleRate: 1.0`.

SQL and cache loggers are diagnostic observers. Their exceptions cannot turn a completed write into a failure or hide the database exception. Monitor the log sink separately.

Leave the caller's transaction and savepoints open in a PDO query logger. If a logger changes the current scope, the client raises `LogicException` before returning a successful result or completing a fully consumed cursor. A logger may open and close its own savepoint. If the SQL itself fails, the original database exception takes precedence.

## Configure an HTTP gateway

The gateway receives SQL and bindings by POST. Check the same configuration you register. The production policy checks the settings without making a request.

```php
$config = [
    'base_uri' => 'https://api.example.org',
    'host_allowlist' => ['api.example.org'],
    'strict_dns_resolution' => true,
    'allow_private_network' => false,
    'headers' => ['X-Service' => 'orders'],
    'max_response_bytes' => 4 * 1024 * 1024,
];
\Archetype\Database\HttpClientPolicy::assertProductionSafe($config, 'orders');
$clients = new \Archetype\Database\ClientRegistry();
$clients->registerHttp('orders', $config);
```

Production requires HTTPS and a nonempty list covering both the gateway and any OAuth token endpoint. The factory also accepts an omitted or empty list, which leaves host selection unrestricted by that list. Use an array or a comma-separated string such as `api.example.org,auth.example.org`. Names are case-insensitive. Empty entries and duplicates are ignored. Spaces around a name, control characters and wildcards are rejected.

HTTP flags accept booleans, numeric 0 and 1 and the strings `0`, `1`, `false`, `true`, `no`, `yes`, `off` and `on` regardless of case. An unknown value is an error. Without an override the flags default to `false`, including when set to `null`.

The native transport requires an absolute HTTP or HTTPS URI with a host. The client and transport check header names and reject CR, LF and NUL in values. After a 401 response, the client checks the refreshed Authorization header before sending it. For `/update` and `/delete`, the client uses `rowCount`, then `affected`, then zero. A `rowCount` of zero wins.

Archetype's error messages omit user information, the query string and the fragment from the request URI. They also escape line breaks. Keep credentials out of paths. A third-party exception in the cause chain can contain its own unfiltered text.

### Limit each response body

`max_response_bytes` accepts an integer from 1 to 67,108,864. The default is 4 MiB (4,194,304 bytes). The limit includes the complete JSON envelope and applies separately to each data, OAuth and error response, even without a `Content-Length` header. A body exactly at the limit is accepted. The native transport stops before appending an overflowing chunk. `Archetype\Database\HttpResponseTooLarge` stops processing before status handling, JSON decoding, token refresh or retries. An oversized token response supplies no token and no data request follows. A write may already have reached the gateway. Check its outcome before resubmitting it.

Allow memory for both the body and the decoded PHP values. The decoded size depends on the structure of the rows. `selectStream()` still buffers a complete HTTP response. For large results, request pages with a stable order and a bounded row count, for example `WHERE id > #{lastId} ORDER BY id LIMIT 500`. Select only the columns you need.

### Address selection for API and OAuth

Use IP literals or DNS names with nonempty labels of at most 63 ASCII letters, digits or hyphens. A label must start and end with a letter or digit. For example, `api-2.example.org` is valid and `-api.example.org` is invalid. These rules apply to `base_uri`, `oauth.token_url`, `host_allowlist` and native address pinning.

`registerHttp()` stores a factory. The first `get('orders')` checks the endpoints and the selected transport. Each POST, including retries, may connect only to an IP approved for that attempt when pinning is required. The client checks the gateway before fetching or refreshing a token. It checks `oauth.token_url` separately before each token request. If either check fails, the client sends neither POST for that attempt.

| `allow_private_network` | `strict_dns_resolution` | First `get()` | Each POST |
| --- | --- | --- | --- |
| `false` | `false` (default) | Allow an empty DNS answer. Reject any private or reserved address. | Require a nonempty checked list and pin it. |
| `false` | `true` | Require a nonempty list without private or reserved addresses. | Apply the same rule and pin the result. |
| `true` | `false` | Check the URI and host only. | Delegate address selection to the transport. |
| `true` | `true` | Require an address. Private networks are allowed. | Require and pin a nonempty list, including for internal hosts. |

Every row enforces a configured nonempty `host_allowlist` for both hosts. A known numeric address bypasses DNS and still follows the address policy. A numeric host with a final dot is invalid. With private networks disabled, the client rejects `localhost` and checks each address with `FILTER_FLAG_GLOBAL_RANGE` and PHP's private and reserved range filters. The policy also excludes multicast, shared address space, translation prefixes such as NAT64 and documentation ranges. It accepts only global unicast IPv6 addresses in `2000::/3`. A single disallowed answer rejects the whole set. Production also requires `strict_dns_resolution=true`, `allow_private_network=false` and `oauth.include_error_body_in_exception=false`.

Endpoint and transport errors omit credentials, query strings and fragments. An unparseable URI, a missing authority or an ambiguous `@` in the path produces `<redacted>`.

The registry chooses the first applicable transport below. `HttpClientPolicy::assertProductionSafe()` can check an explicit transport's declared capability without resolving DNS. Only the registry knows its shared client. Treat that declaration and the implementation of external I/O as part of your application's trust boundary.

| Source in selection order | Connection guarantee |
| --- | --- |
| `transport` implementing `HttpTransportInterface` | Receives the checked IPs on each call. A pinned mode requires `supportsIpPinning()` to return `true`. |
| `new ClientRegistry(sharedHttp: $client)` | The shared client must implement `HttpTransportInterface` and follows the same pinning rule. |
| No supplied client | `NativeHttpTransport` sets [`CURLOPT_RESOLVE`](https://curl.se/libcurl/c/CURLOPT_RESOLVE.html) for the original host and port and [disables proxy selection](https://curl.se/libcurl/c/CURLOPT_PROXY.html) on pinned requests. These rules also apply to a supplied native transport. |

The transport must disable redirects, preserve error bodies within the limit, honor timeouts and verify TLS. When a mode requires pinning, the registry refuses transports without that capability during client creation.

### Upgrading HTTP integrations

- If an empty DNS answer used to fall through to the HTTP library, make the name resolvable before the first call. For a custom lookup, pass `dnsResolver: $resolver` to `ClientRegistry`. Return an array of IP strings or `[]` for no answer. A thrown exception or invalid answer, including `false`, raises a sanitized `RuntimeException` even in non-strict mode when the resolver runs.
- Remove `http_client` and `ObjectHttpTransportBridge`. A generic `post()` returning an already buffered body cannot enforce a read limit. Use the built-in transport or implement `HttpTransportInterface` and supply it as `transport` or `sharedHttp`. Review proxy requirements without relaxing the address policy.
- Implement `supportsIpPinning(): bool` and add a fifth parameter `?array $pinnedIps = null` to both `postJson()` and `postForm()`. Only `null` delegates resolution. Reject an empty or unsupported list before sending. Keep the original Host and TLS server name, prohibit redirects and never let a proxy, another lookup or a pooled connection select an address outside the list.
- Add the sixth parameter `int $maxResponseBytes = HttpTransportResponse::DEFAULT_MAX_BYTES` to both methods. Count bytes as they arrive, after any decompression. Stop before accepting a chunk that exceeds the remaining budget and throw `new HttpResponseTooLarge($maxResponseBytes)`. Preserve this exception in decorators. The client checks the returned string before processing it. Only the transport can bound its own buffering. A custom `curlPerformer` must apply the provided options, feed `CURLOPT_WRITEFUNCTION`, stop on a short write and return just the integer HTTP status.
- When constructing `HttpClient` and `OAuth2ClientCredentialsTokenProvider` directly, pass the same `maxResponseBytes` to both.
- For low-level use, replace the native `resolveProvider` and per-request callbacks with one `HttpSecurityValidator` configured at construction for both `HttpClient` and `OAuth2ClientCredentialsTokenProvider`. Use `validateHttpEndpoint($field, $uri)` at setup and `requestIps($field, $uri)` for a send. Direct calls without a validator or without pinned IPs leave the corresponding policy to the caller.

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

For a custom client that implements `ProviderCapabilitiesProvider`, set the `dialect` argument of `ProviderCapabilities` to an `Archetype\Sql\SqlDialect` case. For example, `SqlDialect::MariaDb` selects MySQL comment syntax and the MariaDB shared lock clause. Set feature flags according to the actual connection. When the dialect is unknown, automatic selection falls back to the primary SQL variant. A [scoped read](mapping.md#filter-rows-for-each-organisation) with `policyScopeParam` then requires portable SQL in both the query and the provider's predicate.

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

Register a `WriteGraphMapper` for each class you intend to change. An explicit operation such as `persist()` or `remove()` requires a writer when you schedule it. Before writing the batch, `flush()` checks queued operations and automatically detected edits. A missing or read-only mapper raises `RuntimeException` with the class name. A failing mapper factory also stops the flush. If change detection fails, the queue keeps the operations and field masks it had before the scan. The next `flush()` recalculates automatic changes from the current objects.

Unchanged objects loaded by another mapper can share the session without a writer in this registry. The automatic check compares tracked fields with the snapshot and checks edits to omitted scalar fields known to writers in the session. If you clear the snapshot of a managed object loaded by a generated mapper, the full update requires a writer. With `setAutoDetectChanges(false)`, only explicitly scheduled operations are checked.

Generated methods resolve default constants in the scope that declared the method. Use accessible constants or enum cases in repository and lazy class signatures. Pass objects explicitly if the default would require a `new` expression.

### Track custom graph writes

Use `ContextualWriteGraphMapper` for implicit policy values or cursor replay. Its `validateWriteContext()` now takes `WriteCollections $collections` as its fourth argument. Check all applicable policies before DML. Forward both optional arguments `$write` and `$collections` through graph methods and child calls. Use the same instance of `WriteCollections` for validation and writing within a flush. In the optional `$covered` map mark only objects whose entire snapshot the cascade will replace. Writers that need neither facility can implement `WriteGraphMapper`.

For a custom mapper with cascades, declare `public const array OWNED_UPDATES = [User::class => [Project::class]]`. List the concrete classes each owner can update, including nested children. The default is an empty array. The unit of work uses this information only to order pending updates. It still checks which fields the cascade actually wrote on each instance.

Generated graph methods record snapshots on insert and update, including direct calls outside `UnitOfWork`. Custom `WriteGraphMapper` implementations must do the same through the registry's `SharedSnapshotMap`. Call `$snapshots->put($type, $key, $snapshot, $writtenFields, $tx, $entity)` with the written instance. For a partial update, include only the fields actually written in `$writtenFields`. Regenerate all classes together when upgrading.

Custom `WriteGraphMapper` implementations must accept the owner as the first argument of `removeOrphans(object $owner, string $relation, iterable $items)` and `removeOrphansByOwner(object $owner, string $relation)`. Choose the delete operation using both the owner class and the relation name. Regenerate the mapper, data access class, object constructor and lazy proxies together.

### Keep transaction scopes distinct

Custom implementations of `TransactionExecutor` must implement `getScopeId(?int $level = null): ?int`. Return the current ID by default, or the ID at the requested one-based depth. Return `null` for inactive levels. Assign a fresh ID for every successful begin, including savepoints. Remove closed levels before running callbacks. `AbstractDbTransactionExecutor` manages these IDs. Use `getLevel()` in subclasses and route transaction boundaries through the same executor.

For each executor, the ORM synchronizes cache entries and routing before ordinary after-commit observers run. Custom implementations of `TransactionHookExecutor` must accept `addAfterCommitCallback(callable $callback, bool $synchronize = false): void`. Run the synchronization group first and preserve registration order within each group. A released savepoint transfers its groups to the parent. A rollback discards them.
