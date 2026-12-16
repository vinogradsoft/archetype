# Ограничения

Перед внедрением проверьте ограничения на загрузку связей, запись и транзакции. Условия зависят от маппинга и клиента базы данных.

## TL;DR: где вы упёрлись

- Ошибка вида `Database client does not support feature '...'`: это capability-guard. Смотрите: [Транзакции и capability-границы](#транзакции-и-capability-границы).
- `cacheTtl` не работает как ожидается или конфликтует: ограничения есть у `stream` и `lock`. Смотрите: [Ограничения select/...](#ограничения-selectcriteriaprojectionpagination).
- Relations “не поддерживаются” в select: проверьте `stream/readOnly/noIdentity`. Смотрите: [Ограничения select/...](#ограничения-selectcriteriaprojectionpagination).
- Bulk/upsert/returning не компилируются: проверьте ограничения statement-атрибутов и capability конкретного клиента. Смотрите: [Ограничения DML](#ограничения-dml-bulkupsertreturning).
- “Странное” поведение кэша/statement cache: это in-process механизмы, не distributed. Смотрите: [Операционные ограничения](#операционные-ограничения).

Если не уверены, начните с проверки мапперов:
- [Диагностика и валидация](diagnostics.md)

## Область поддержки

- Mapping задаётся через XML или [PHP-атрибуты](attribute-mapping.md). Атрибуты покрывают простые CRUD-сценарии; для `resultMap`, relations, policies и расширенных фич используется XML.
- После изменения XML нужен повторный `codegen`.
- Встроенные SQL-клиенты: `registerPdoPg` и `registerPdoMy`; для HTTP - `registerHttp`.
- Для других источников/драйверов нужен собственный provider/client через `ClientRegistry::registerProvider(...)`.

## Жёсткие ограничения XML parser

### Безопасность и формат

- `DOCTYPE` в mapper XML запрещён.
- XML грузится с `LIBXML_NONET`.
- Корневой тег обязан быть `<mapper>`.
- Есть лимит размера XML: `ARCHETYPE_MAPPER_MAX_XML_BYTES` (по умолчанию `10 MiB`).

### Политики и поля

- `globalFilter` не может быть пустым.
- `globalFilter` не может содержать `;`.
- `globalFilter` не поддерживает `${...}`.
- `globalFilter` не принимает `:param`-стиль (используйте `#{param}`).
- `secret="true"` требует `converter` на поле или mapper-level `secretConverter`.
- `converter` и `cast` взаимоисключающие.
- В `embeddableMap` нельзя одновременно `nullIfAll="true"` и `nullIfAny="true"`.

## Ограничения select/criteria/projection/pagination

### SELECT-совместимость

- `resultType` нельзя комбинировать с `resultMap`.
- `select` без `resultMap` и без `resultType` невалиден.
- Для `stream="true"` `resultType="array"` запрещён.
- Для `stream="true"` return type метода должен быть `iterable` (или `mixed`).
- `cacheTtl` нельзя совмещать со `stream` и с `lock`.
- `lockWait` разрешён только при `lock="update|share"`.
- [Блокировка строк](pessimistic-locking.md) требует активной транзакции на том же клиенте. Она несовместима с `lookup="primaryKey"` и кешированием коллекции, которую загружает этот запрос.

### Relation + select-режимы

- `stream` select не поддерживает relations в `resultMap`.
- `readOnly/noIdentity` select также не поддерживает relations в `resultMap`.

### Criteria/Projection/Pagination

- `criteria` разрешён только для `<select>` с `resultMap`.
- `projection` требует `/*projection*/` placeholder в SQL.
- Для keyset pagination `page()` и `offset()` не поддерживаются (runtime exception).
- Для keyset укажите все поля курсора без `null`. `after([])` сбрасывает курсор.
- Внешнюю сортировку и размер страницы задаёт keyset. Вынесите `ORDER BY`, `LIMIT`, `OFFSET`, `FETCH` и операции над множествами в подзапрос или уберите из базового SQL.

### Policy + SQL shape

Когда включены добавляемые WHERE-политики (`tenantScope`, `softDelete`, `policyScopeParam`, `globalFilter`), верхнеуровневые `UNION/INTERSECT/EXCEPT` в SELECT не поддерживаются.
Фильтры нужно задавать в каждой ветке запроса.

## Ограничения DML: bulk/upsert/returning

### Bulk

- `bulkParam` поддерживается только для `insert/update/delete`.
- Для `bulkParam="rows"` укажите поля элемента как `#{rows.id}`. Для всей коллекции нужен хотя бы один такой плейсхолдер.
- `bulkParam` несовместим с dynamic SQL.
- `bulkParam` несовместим с `${...}` text substitution.
- В bulk insert нельзя использовать `returning`.
- В bulk insert нельзя использовать `selectKey/keyProperty/keyFromParam`.
- В bulk insert нельзя использовать `assignToParam`.

### Upsert

- `upsertConflict/upsertUpdate` требуют `upsert`.
- `upsertConflict` должен содержать хотя бы одну колонку.
- `upsert` несовместим с `selectKey/keyProperty/keyFromParam`.
- `returning` с `upsert` поддержан только для `upsert="pg"`.
- Для получения ключа после `ON CONFLICT DO UPDATE` требуется явный источник ключа, например `returning="id"`.

### Returning/writeMap/optimistic

- Если свойство для записи сгенерированного ключа хранит значение и использует хуки PHP, задайте значение по умолчанию в объявлении, например `= null` для `?int`. Одной инициализации в конструкторе недостаточно. PHP запрещает `unset()` для таких свойств, поэтому генератор заранее отклоняет маппинг без значения по умолчанию.
- PostgreSQL не поддерживает получение ключа через `lastInsertId` в Archetype. Используйте `returning="id"` для сгенерированного ключа.
- Автоматическое добавление колонок арендатора или аудита требует `INSERT INTO ... (колонки) VALUES (...)`. Для `INSERT ... SELECT` используйте отдельный маппинг с явными колонками, значениями политик и фильтрами источника.
- `returning` нельзя комбинировать с `keyFromParam`.
- `writeParam` требует `writeMap`.
- `versionProperty` требует `optimisticLock="true"`.

## Ограничения relation mapping

### Базовые правила relation-узлов

- Для `association/collection` обязателен ровно один вариант: `resultMap` или `select`.
- `batch`/`selectBatchId`/`batchParam` разрешены только для relation с `select`.
- `column` mapping и `lazy` разрешены только для relation с `select`.
- `lazy` нельзя сочетать с `batch="true"`.
- Для `lazy`-коллекции нужен `collectionClass`, который расширяет `ArrayObject` или предоставляет публичный метод `clear()` без обязательных аргументов.
- Для batch с composite column map обязателен `selectBatchId`.

### Ownership-ограничения

- `deleteMode/detach/detachBatch/orphanRemoval*` допустимы только для `ownership="owned"` (и где применимо - только для `<collection>`).
- Для `ownership="link"` обязателен `link`; `unlink/unlinkByOwner` допустимы только в этом режиме.
- `orphanRemovalByOwner` требует `orphanRemoval="true"`.

### Ограничения target map

- `resultMap` с relations обязан иметь хотя бы один `<id>`.
- `collection` target `resultMap` обязан иметь `<id>`.
- Целевой `resultMap` для `lazy` должен быть без связей. Для одиночной связи у него также не должно быть дискриминатора. См. [требования к классам](lazy-loading.md#требования-к-классам).
- При пересечении колонок parent/child без `columnPrefix` parser завершится ошибкой.

## Транзакции и capability-границы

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

## Операционные ограничения

- [Кеш запросов](caching.md) без фабрики изолирован в экземпляре `DataAccess`. Для нескольких процессов настройте одно хранилище L2 с общим пространством имён.
- В транзакции кеш запросов и коллекций обходится. Автоматический сброс регионов запросов требует `TransactionHookExecutor` у клиента с открытой транзакцией.
- Statement cache живёт на уровне PDO client instance и ограничен `statement_cache_size`.
- Для `attach/merge` нужен mapper с `AttachMergeMapper`; нельзя держать разные object instance с одним identity key в одном контексте.

## См. также

- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [Query API](query-api.md)
- [Batch-select и N+1](batch-select.md)
- [Unit of Work](unit-of-work.md)
- [Транзакции](transactions.md)
- [Безопасность](security.md)
- [Журнал изменений](../../../CHANGELOG.md)
