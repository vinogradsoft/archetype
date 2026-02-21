# 📌 Ограничения

Актуальные ограничения и границы поведения текущей версии Archetype.
Источник истины: `src/*` (parser/runtime), а не legacy-документация.

---

## 📋 Содержание

1. [Область поддержки](#-область-поддержки)
2. [Жёсткие ограничения XML parser](#-жёсткие-ограничения-xml-parser)
3. [Ограничения select/criteria/projection/pagination](#-ограничения-selectcriteriaprojectionpagination)
4. [Ограничения DML: bulk/upsert/returning](#-ограничения-dml-bulkupsertreturning)
5. [Ограничения relation mapping](#-ограничения-relation-mapping)
6. [Транзакции и capability-границы](#-транзакции-и-capability-границы)
7. [Операционные ограничения](#-операционные-ограничения)
8. [Совместимость и ожидания по будущему](#-совместимость-и-ожидания-по-будущему)

---

## 🧭 Область поддержки

- Mapping задаётся только через XML (runtime annotation/attribute mapping нет).
- После изменения XML нужен повторный `codegen`.
- Встроенные SQL-клиенты: `registerPdoPg` и `registerPdoMy`; для HTTP - `registerHttp`.
- Для других источников/драйверов нужен собственный provider/client через `ClientRegistry::registerProvider(...)`.

---

## 🧱 Жёсткие ограничения XML parser

### Безопасность и формат

- `DOCTYPE` в mapper XML запрещён.
- XML грузится с `LIBXML_NONET`.
- Корневой тег обязан быть `<mapper>`.
- Есть лимит размера XML: `ARCHETYPE_MAPPER_MAX_XML_BYTES` (по умолчанию `10 MiB`).

### Политики и поля

- `globalFilter`:
  - не может быть пустым,
  - не может содержать `;`,
  - не поддерживает `${...}`,
  - не принимает `:param`-стиль (используйте `#{param}`).
- `secret="true"` требует `converter` на поле или mapper-level `secretConverter`.
- `converter` и `cast` взаимоисключающие.
- В `embeddableMap` нельзя одновременно `nullIfAll="true"` и `nullIfAny="true"`.

---

## 🔎 Ограничения select/criteria/projection/pagination

### SELECT-совместимость

- `resultType` нельзя комбинировать с `resultMap`.
- `select` без `resultMap` и без `resultType` невалиден.
- Для `stream="true"`:
  - `resultType="array"` запрещён;
  - return type метода должен быть `iterable` (или `mixed`).
- `cacheTtl` нельзя совмещать со `stream` и с `lock`.
- `lockWait` разрешён только при `lock="update|share"`.

### Relation + select-режимы

- `stream` select не поддерживает relations в `resultMap`.
- `readOnly/noIdentity` select также не поддерживает relations в `resultMap`.

### Criteria/Projection/Pagination

- `criteria` разрешён только для `<select>` с `resultMap`.
- `projection` требует `/*projection*/` placeholder в SQL.
- Для keyset pagination:
  - `page()` и `offset()` не поддерживаются (runtime exception),
  - курсор обязан содержать только объявленные keyset-поля.

### Policy + SQL shape

Когда включены добавляемые WHERE-политики (`tenantScope`, `softDelete`, `policyScopeParam`, `globalFilter`), верхнеуровневые `UNION/INTERSECT/EXCEPT` в SELECT не поддерживаются.
Фильтры нужно задавать в каждой ветке запроса.

---

## ✏️ Ограничения DML: bulk/upsert/returning

### Bulk

- `bulkChunk` требует `bulkParam`.
- `bulkParam` поддерживается только для `insert/update/delete`.
- `bulkParam` несовместим с dynamic SQL.
- `bulkParam` несовместим с `${...}` text substitution.
- В bulk insert нельзя использовать:
  - `returning`,
  - `selectKey/keyProperty/keyFromParam`,
  - `assignToParam`.

### Upsert

- `upsertConflict/upsertUpdate` требуют `upsert`.
- `upsertConflict` должен содержать хотя бы одну колонку.
- `upsert` несовместим с `selectKey/keyProperty/keyFromParam`.
- `returning` с `upsert` поддержан только для `upsert="pg"`.

### Returning/writeMap/optimistic

- `returning` нельзя комбинировать с `keyFromParam`.
- `writeParam` требует `writeMap`.
- `versionProperty` требует `optimisticLock="true"`.

---

## 🔗 Ограничения relation mapping

### Базовые правила relation-узлов

- Для `association/collection` обязателен ровно один вариант: `resultMap` или `select`.
- `batch`/`selectBatchId`/`batchParam` разрешены только для relation с `select`.
- `column` mapping и `lazy` разрешены только для relation с `select`.
- `lazy` нельзя сочетать с `batch="true"`.
- `lazy`-коллекция требует `collectionClass`.
- Для batch с composite column map обязателен `selectBatchId`.

### Ownership-ограничения

- `deleteMode/detach/detachBatch/orphanRemoval*` допустимы только для `ownership="owned"` (и где применимо - только для `<collection>`).
- Для `ownership="link"` обязателен `link`; `unlink/unlinkByOwner` допустимы только в этом режиме.
- `orphanRemovalByOwner` требует `orphanRemoval="true"`.

### Ограничения target map

- `resultMap` с relations обязан иметь хотя бы один `<id>`.
- `collection` target `resultMap` обязан иметь `<id>`.
- Для lazy relation target `resultMap` (через `select`) должен быть без relations.
- При пересечении колонок parent/child без `columnPrefix` parser завершится ошибкой.

---

## 🔒 Транзакции и capability-границы

### Capability-guard

Сгенерённый DataAccess делает runtime-check фич клиента:
- `locks`,
- `upsert`,
- `returning`,
- `stream`,
- `bulk`.

Если фича не поддержана, бросается:
`Database client does not support feature '...'`.

### Транзакции

- HTTP client использует `NoopTransactionExecutor` (`supportsTransactions() === false`).
- Для executor без транзакций UoW транзакционные сценарии (`flush` per-flush, `transactional`, bulk operation) завершаются ошибкой.
- `ClientRegistry::withTransaction(...)` не 2PC: при ошибке commit возможен partial commit.

### Retry

`RetryPolicy` ретраит только по retriable SQLSTATE/driver-code.
По умолчанию - коды deadlock/serialization (`40001`, `40P01`, `1205`, `1213`).

---

## ⚙️ Операционные ограничения

- Result cache (`cacheTtl`) - in-memory cache внутри сгенерённого data-access класса.
- Любой DML statement этого mapper очищает его result cache.
- Это не распределённый cache и не межпроцессный invalidation.
- Statement cache живёт на уровне PDO client instance и ограничен `statement_cache_size`.
- Для `attach/merge` нужен mapper с `AttachMergeMapper`; нельзя держать разные object instance с одним identity key в одном контексте.

---

## 🔭 Совместимость и ожидания по будущему

- `docs-v1` описывает только текущий контракт версии.
- Для `@internal` компонентов нет BC-гарантий до `v2`.
- Ориентир по изменениям: `CHANGELOG.md` и фактическое поведение `src/*`.

---

## 🔗 См. также

- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [Query API](query-api.md)
- [Batch-select и N+1](batch-select.md)
- [Unit of Work](unit-of-work.md)
- [Транзакции](transactions.md)
- [Безопасность](security.md)
- [Release / DX](release-dx.md)
