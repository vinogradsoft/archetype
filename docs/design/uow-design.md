# Unit of Work Design

This document describes the minimal-runtime Unit of Work (UoW) for the XML-based
Data Mapper. Most logic is pushed to code generation; runtime stays simple.

## Goals
- Minimal runtime branching and no runtime graph sorting.
- Explicit operations; no implicit change tracking by default.
- Deterministic insert/update/delete order.
- Support both assigned and generated identifiers.

## Non-goals (v1)
- Implicit change tracking or dirty checking.
- Runtime graph analysis or cycle resolution.
- Automatic insert for detached entities (unless explicitly enabled).

## Terms
- Managed: entity is in the IdentityMap (shared via MapperRegistry).
- Detached: entity has an id but is not in the IdentityMap.
- ownership="owned": part of aggregate; lifecycle follows the parent.
- ownership="reference": external link without cascades.

## XML Inputs
- resultMap@idStrategy: assigned | generated
- resultMap@persistMissingId: error | insert
- association/collection@ownership: owned | reference
- association/collection@deleteMode: cascade | detach (owned only)
- collection@orphanRemoval: true | false (owned only)
- association/collection@insertOrder: before | after (owned only)
- collection@insertBatch: id of batch <insert> (owned only, resultMap only)
- collection@insertBatchParam: name of collection param for insertBatch
- collection@deleteBatch: id of batch <delete> (owned only, resultMap only)
- collection@deleteBatchParam: name of collection param for deleteBatch
- collection@updateBatch: id of batch <update> (owned only, resultMap only)
- collection@updateBatchParam: name of collection param for updateBatch

## Runtime components
- IdentityMap: shared cache of managed entities (via MapperRegistry).
- UnitOfWork: queues for new/dirty/removed entities.
- MapperRegistry: resolves mappers by entity class and sorts by aggregate order.

## UoW API semantics
- add/insert: register entity for insert.
- persist/update: register entity for update (detached is allowed).
- remove/delete: register entity for delete.
- attach(entity): put a detached entity into IdentityMap; conflict => error.
- merge(entity): return managed instance by id, or register the current one.
- snapshot(entity): capture entity state for opt-in change tracking.
- markDirty(entity, fields|null):
  - with fields: always register update (partial update)
  - without fields: compare to snapshot, skip if unchanged
  - if snapshot exists and mapper supports partial update, compute field diff and use fields-update (auto-diff)
  - if allowlist exists, explicit fields are validated and auto-diff is intersected
- removeOrphans(owner, relation, items): explicitly delete orphans.
- flush(): execute insert -> update -> orphanRemoval -> delete in a transaction.
- clear(): clear all queues and snapshots.

## WriteGraphMapper contract

UoW talks to mappers only via the `WriteGraphMapper` interface. No runtime discovery
(`method_exists`, naming conventions, `instanceof` cascades) is used in CRUD paths.
All dispatch logic is generated at codegen time.

```php
interface WriteGraphMapper
{
    public function insertGraph(object $entity): void;
    public function updateGraph(object $entity, ?array $fields = null): void;
    public function deleteGraph(object $entity): void;
    public function removeOrphans(string $relation, iterable $items): void;
    public function extractId(object $entity): mixed;
    public function persistMissingIdPolicy(object $entity): string;
    public function snapshotEntity(object $entity): array;
    public function supportsFieldUpdate(object $entity): bool;
    public function updateFieldsAllowlist(object $entity): ?array;
}
```

Each generated mapper implements it and dispatches by `instanceof` to entity‑specific methods:
- insertGraph → `insert{Entity}Graph`
- updateGraph → `update{Entity}Graph` / `update{Entity}GraphFields` / `update{Entity}Self` / `update{Entity}Fields`
- deleteGraph → `delete{Entity}Graph`
- removeOrphans → `delete{Owner}{Relation}Orphans`
- extractId → reads PK from entity (getter/reflection per XML)
- persistMissingIdPolicy → `persist{Entity}MissingId`
- snapshotEntity → `snapshot{Entity}`
- supportsFieldUpdate → `supportsUpdate{Entity}Fields`
- updateFieldsAllowlist → `update{Entity}FieldsAllowlist`

Attach/merge require the `AttachMergeMapper` interface and are dispatched via
`attach(object)` / `merge(object)`.

### How UoW calls mappers (CRUD)

```php
// insert
foreach ($registry->sortForInsert($newObjects) as $entity) {
    $mapper->insertGraph($entity);
}

// update
$mapper->updateGraph($entity, $fields);

// delete
foreach ($registry->sortForDelete($removedObjects) as $entity) {
    $mapper->deleteGraph($entity);
}

// orphan removal
$mapper->removeOrphans($relation, $items);
```

## Persist/update policy
- If getId() exists and id is empty -> error, unless:
  idStrategy=generated + persistMissingId=insert.
- No implicit insert for detached entities unless persistMissingId=insert.
- If getId() does not exist, mapper decides key access.

## Change tracking (opt-in)
- snapshot() stores current values (id + result fields).
- markDirty() without fields compares to snapshot; no changes => skip update.
- markDirty() with fields always registers update (fields validated).
- allowlist defaults to writeMap (write=update/both) when update uses writeMap; otherwise resultMap fields without id.

## Partial update (patch-like)
- UoW calls `updateGraph(entity, fields)` when fields were provided.
- Inside the mapper, `update{Entity}GraphFields` (owned relations) or `update{Entity}Fields` is used.
- Full update uses `update{Entity}Self()` when markDirty() had no fields.
- SQL uses dynamic `<set>` with tests like `fields.name`.

Example:
```php
$uow->markDirty($user, ['email', 'name']);
$uow->flush();
```

## Cross-aggregate order

Before insert/delete, UoW sorts objects by type using `MapperRegistry`.

`AggregateOrderGenerator` builds the order map at codegen time:
1. Loads all `MapperIr` from XML.
2. Detects cross‑aggregate references (`ownership="reference"` to a type from another mapper).
3. Builds a dependency graph and performs a topological sort.
4. Produces a `[Class => priority]` map (lower = insert earlier).

The map is passed to `MapperRegistry::setAggregateOrder(...)`.
`bin/archetype codegen` also generates `{Root}\\Generated\\AggregateOrder` with a `MAP`
constant and an `apply(...)` helper.
If no map is provided, objects are processed in insertion order (stable).
Cycles across aggregates are a codegen error.

## Identifier strategy
assigned:
- id must be present before insert.

generated:
- id may be null before insert.
- UoW uses a temporary key (spl_object_id) until insert completes.
- Mapper assigns id (lastInsertId/selectKey/returning) and updates IdentityMap.

persistMissingId:
- default: persist() requires id.
- persistMissingId="insert" allows persist() without id (generated only).
- UoW reads policy via persist{Entity}MissingId() or persistMissingId().

Generated ids require exactly one <id> in resultMap.

## Graph order (no runtime sorting)
Generator emits direct graph operations:
- insertGraph(root) in dependency order.
- updateGraph(root) with fixed owned relation order (if generated).
- deleteGraph(root) in reverse dependency order.

Rules:
- insertOrder="before|after" controls owned insert order.
- updateGraph uses the same order: before -> updateSelf -> after.
- deleteGraph uses reverse order; detach runs before parent delete.
- Ownership cycles are forbidden; generator must error on cycles.

## deleteMode
owned only:
- cascade: delete children.
- detach: break relation without deleting children.
  - if detach statement has child params, call per child
  - otherwise call once with owner params

## orphanRemoval
owned collections only:
- no implicit detection; use explicit removeOrphans() list
- UoW calls mapper->removeOrphans(relation, items)
- generated helper deletes provided items (typically deleteGraph)

## Transactions
- UoW wraps flush in a transaction; commits on success, rollbacks on error.
- Composite transaction executor may coordinate DB + HTTP.

## Performance notes
- Graph decisions happen at codegen time.
- Runtime avoids adjacency lists and graph sorting.
- IdentityMap avoids repeated hydration for reads.
