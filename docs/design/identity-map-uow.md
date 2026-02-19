# IdentityMap and UoW (Draft)

This document captures the current IdentityMap and Unit of Work behavior.
The goal is predictable runtime with minimal implicit behavior.

## IdentityMap
**Scope**
- A shared identity map lives in `MapperRegistry`.
- Generated mappers receive it via `setIdentityMap(...)`.
- One registry = one shared cache across mappers.

**Key**
- Keys are built from all `<id>` columns of the resultMap.
- Key generation uses `MapperHelper::buildKey(...)`.
- If any id column is `NULL`, the key is absent → no caching.

**When used**
- Only for `select` with `resultMap` that has `<id>` columns.
- If the key exists and the entity is already cached, the same instance is returned.
- For join selects with relations, identity map is applied to the root object;
  nested relations are deduplicated via local in-method indices.

**When not used**
- Selects without resultMap (scalar/selectResultType).
- ResultMaps without `<id>` columns.
- Update/delete without a computable key.

**Registration/removal**
- After `insertGraph`, the entity is stored if a key can be computed.
- After `deleteGraph`, the entity is removed if a key can be computed.

## Unit of Work (UoW)
**Principle**
- UoW is a set of explicit queues: insert/update/delete + explicit orphanRemoval.
- UoW does not require managed entities and does not consult identity map.

**Semantics**
- `add/insert(entity)` → insert (explicit).
- `persist/update(entity)` → update; if `getId()` exists and id is empty → error.
- `attach(entity)` → register entity in identity map without DB write.
- `merge(entity)` → return managed instance by id or register the given instance.
- `remove/delete(entity)` → delete; if entity was `new`, it is just removed from the queue.
- `removeOrphans(owner, relation, items)` → explicit orphan removal (no change tracking).
- `snapshot(entity)` → store a field snapshot for explicit change-tracking.
- `markDirty(entity, fields|null)` → if snapshot exists and no changes → skip update;
  with `fields` update is always queued.
- With explicit `fields`, UoW calls `updateGraph(entity, fields)`; inside the mapper
  this resolves to `update{Entity}Fields` / `update{Entity}GraphFields` when supported.
- If explicit `fields` are provided but the mapper does not support fields update,
  an error is thrown.
- Allowlist comes from `update{Entity}FieldsAllowlist()`; explicit fields are validated
  and auto-diff is intersected with the allowlist (if present).
- `flush()` runs `insert -> update -> orphanRemoval -> delete` inside a transaction.

**Id strategy**
- `assigned`: id must be set before insert (checked by generated mapper).
- `generated`: id may be absent before insert; after insert it must appear
  (if insert returns scalar id, it is assigned via `MapperHelper::assignKey`).
  `persistMissingId="insert"` lets `persist()` treat missing id as insert (per resultMap).

## Example: partial update via markDirty
```php
$uow->snapshot($user);
$user->setEmail('new@example.com');
$uow->markDirty($user, ['email']); // patch: only email
$uow->flush();
```

XML (dynamic update):
```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

## Current limitations
- IdentityMap is shared only within a single `MapperRegistry`.
- Direct statement calls (`insert/update/delete`) do not touch identity map;
  registration/removal happens only via `insertGraph/deleteGraph` or `attach/merge`.
- No automatic change-tracking: updates run only when explicitly queued in UoW.
  Auto-diff requires an explicit `snapshot()` call.

## Future ideas
- Optional change-tracking (explicit, no hidden magic) with additional diff policies.
- Explicit policy for identity map updates on `updateSelf` (if needed).
