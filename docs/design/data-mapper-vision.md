# Data Mapper Vision (v1)

This document captures the intended direction of the ORM/data mapper so the
design does not get lost between iterations. XML spec stays in
`docs/reference/xml-spec-v1.md`; this is the higher-level intent. UoW details are in
`docs/design/uow-design.md`.

## Purpose
- Provide fast, generated Data Mapper code with minimal runtime metadata.
- Keep entities as plain PHP objects (no base classes required).
- Prefer code generation + compile-time validation over runtime reflection.

## Core principles
- Generate, do not interpret: decisions happen at codegen time.
- Explicit SQL in XML (no auto SQL in v0).
- Deterministic output and predictable behavior.
- Fail fast on invalid XML/metadata.

## Inputs
- Primary: XML mapper (MyBatis-like).
- Later: attributes/annotations as an alternative front-end.
- Optional (future): DB schema as a secondary source for generation.

## Entities and access
- Entities are plain objects; private properties are allowed.
- propertyMap defines access strategy:
  - auto: getter/is* -> public property -> reflection
  - getter/property/reflection/method overrides per property
- Value objects supported via converter or cast:
  - converter: class with `to(mixed $value): mixed`
  - cast: `int|float|string|bool`

## Parameter binding rules
- Placeholders: `#{param}`, `#{param.prop}` (depth 1), and short `#{prop}`
  when there is exactly one object param and no collisions.
- Access follows propertyMap or auto access if no map.
- Validation happens at generation time (unknown property -> error).
- `<foreach>` allows `#{item.prop}` for object items.

## Read mapping
- resultMap handles column -> property, plus association/collection.
- Local method-level cache for association/collection reuse.
- Generated mappers keep a per-mapper identity map for resultMap selects.
  If a row has all id columns, the mapper returns the cached instance.

## Write mapping
- writeMap defines property <-> column and write mode (insert/update/both/never).
- writeMap is for access/conversion only; SQL is still explicit.
- writeMap can be used as a field allowlist for partial updates (write=update/both).
- writeParam resolves ambiguity when multiple params match the writeMap type.
- ownership/orphanRemoval/detach at XML level define cascades and order.
- owned collections can use insertBatch/deleteBatch/updateBatch (single batch write without foreach).

## Insert key handling
- lastInsertId or selectKey AFTER insert.
- returning (Postgres) is explicit:
  - returning="*" supports resultMap or raw row.
  - assignToParam hydrates the passed entity and returns it unless return type is void.
 - idStrategy: assigned requires id before insert; generated allows null before insert.

## Dynamic SQL
- Supported tags: if/choose/where/set/trim/foreach/bind.
- Minimal expression language; `${}` only when textSubstitution is enabled.
- SQL text normalized (whitespace outside literals).

## Generated pieces
- DataAccess: SQL strings + bound params.
- ObjectConstructor: fast hydrators + explicit hydrate method for assignToParam.
- Mapper/Repository scaffolding.
- Registry generated for fast lookup.

## Performance constraints
- Avoid runtime reflection where possible.
- Cache access plans, reflection readers, converters.
- Generated code is simple and safe; correctness > micro-optimizations.

## Out of scope for v1
- Implicit change tracking by default.
- Runtime validation (user is responsible).
- Auto SQL generation from writeMap.

## Future ideas
- HTTP client protocol / DSL (remote execution).
- Schema-driven generation.
- Attribute-based mapper definitions.
- Multi-DB routing and composite queries.
