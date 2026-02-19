# Дизайн модуля Unit of Work

Данный документ фиксирует минимальный‑по‑времени‑выполнения Unit of Work (UoW)
для XML‑ориентированного data mapper. Логика переносится в кодогенерацию,
а рантайм остаётся максимально простым.

## Цели
- Минимальное количество ветвлений времени выполнения и отсутствие сортировки графа на этапе выполнения.
- Явная регистрация изменений, без неявного отслеживания изменений.
- Определенный порядок вставки, обновления, удаления.
- Поддержка как назначенных, так и сгенерированных идентификаторов.
- Сохранение предсказуемости поведения и легкости анализа.

## Нецели (v1)
- Автоматическое (неявное) отслеживание изменений или проверка "грязного" состояния.
- Неявные семантики сохранения/обновления для открепленных сущностей.
- Анализ графа на этапе выполнения или разрешение циклов.

## Термины
- Управляемый: сущность находится в IdentityMap (общей для одного MapperRegistry).
- Открепленный: сущность имеет идентификатор, но не находится в IdentityMap.
- Связь `ownership="owned"`: часть агрегата, жизненный цикл связан с родителем.
- Связь `ownership="reference"`: внешняя ссылка без каскадов.

## XML-Входы
- resultMap@idStrategy: `assigned | generated`
- resultMap@persistMissingId: `error | insert`
- association/collection@ownership: `owned | reference`
- association/collection@deleteMode: `cascade | detach` (только при `ownership="owned"`)
- collection@orphanRemoval: `true | false` (только при `ownership="owned"`)
- association/collection@insertOrder: `before | after` (только при `ownership="owned"`)
- collection@insertBatch: id batch‑`<insert>` (только для owned‑collection с resultMap)
- collection@insertBatchParam: имя параметра‑коллекции для insertBatch
- collection@deleteBatch: id batch‑`<delete>` (только для owned‑collection с resultMap)
- collection@deleteBatchParam: имя параметра‑коллекции для deleteBatch
- collection@updateBatch: id batch‑`<update>` (только для owned‑collection с resultMap)
- collection@updateBatchParam: имя параметра‑коллекции для updateBatch

## Компоненты времени выполнения
- IdentityMap: общий кэш управляемых сущностей (шарится через MapperRegistry).
- UnitOfWork: списки новых, измененных и удаленных сущностей для этапа выполнения.
- MapperRegistry: разрешает маппер по классу сущности; выполняет сортировку
  объектов по межагрегатному порядку (см. «Межагрегатный порядок»).

## API UoW и семантика
- add(entity) / insert(entity): регистрирует новую сущность для вставки.
- persist(entity) / update(entity): регистрирует сущность для обновления (detached допускается).
- remove(entity) / delete(entity): регистрирует сущность для удаления.
- attach(entity): регистрирует detached‑сущность в identity map без записи в БД.
  Если по ключу уже есть другой объект — ошибка.
- merge(entity): возвращает управляемый экземпляр по id; если найден — возвращается existing,
  иначе текущий объект регистрируется в identity map и возвращается.
- snapshot(entity): сохраняет снимок полей сущности для явного change‑tracking.
- markDirty(entity, fields|null): регистрирует update только если есть изменения
  относительно snapshot; если передан список fields — обновление выполняется всегда.
  Если snapshot отсутствует, сущность считается измененной.
- removeOrphans(owner, relation, items): явное удаление сирот у owned‑коллекций.
  relation — имя отношения (например `projects`); некорректные имена отвергаются.
- flush(): выполняет `insert -> update -> orphanRemoval -> delete` в транзакции.
  Перед insert и delete объекты сортируются по межагрегатному порядку (MapperRegistry).
- clear(): очищает все очереди.

Важно: UoW не смотрит в IdentityMap и не требует managed‑сущностей.
Attach/merge — явные операции.

### Контракт WriteGraphMapper

UoW работает с мапперами исключительно через интерфейс `WriteGraphMapper`.
Никакого runtime‑discovery (`method_exists`, naming‑convention, `instanceof`‑каскадов)
в CRUD‑методах UoW нет. Весь dispatch внутри маппера сгенерирован на этапе кодогенерации.

Интерфейс `WriteGraphMapper`:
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

Каждый сгенерированный маппер реализует этот интерфейс. Методы‑диспетчеры
проверяют тип сущности через `instanceof` и делегируют в entity‑specific методы:

- `insertGraph` → `insert{Entity}Graph`
- `updateGraph` → `update{Entity}Graph` / `update{Entity}GraphFields` / `update{Entity}Self` / `update{Entity}Fields`
- `deleteGraph` → `delete{Entity}Graph`
- `removeOrphans` → `delete{Entity}{Relation}Orphans`
- `extractId` → чтение PK из сущности (getter/reflection, зависит от XML)
- `persistMissingIdPolicy` → `persist{Entity}MissingId`
- `snapshotEntity` → `snapshot{Entity}`
- `supportsFieldUpdate` → `supportsUpdate{Entity}Fields`
- `updateFieldsAllowlist` → `update{Entity}FieldsAllowlist`

Для attach/merge UoW требует интерфейс `AttachMergeMapper`
и вызывает `attach(object)` / `merge(object)` напрямую.

### Как UoW вызывает маппер (CRUD)

```php
// insert
$sorted = $registry->sortForInsert($newObjects);
foreach ($sorted as $entity) {
    $mapper->insertGraph($entity);
}

// update
$mapper->updateGraph($entity, $fields);

// delete
$sorted = $registry->sortForDelete($removedObjects);
foreach ($sorted as $entity) {
    $mapper->deleteGraph($entity);
}

// orphan removal
$mapper->removeOrphans($relation, $items);
```

Внутри сгенерированного `updateGraph`:
- Если `$fields !== null` — вызывает `update{Entity}GraphFields` (partial‑update с owned‑порядком).
- Иначе — вызывает `update{Entity}Graph` (полное обновление с owned‑порядком).
- Если у entity нет owned‑relations — `update{Entity}Self` или `update{Entity}Fields` напрямую.

Для owned‑relations порядок фиксирован: `insertOrder="before"` → self → `insertOrder="after"`.
Для owned‑коллекций можно указать `insertBatch`/`deleteBatch`/`updateBatch`: один batch без foreach.

Persist/Update строгий:
- Если `extractId()` возвращает пустое значение (null/''/0), persist ДОЛЖЕН вызвать ошибку,
  кроме случая `persistMissingIdPolicy() === 'insert'`.
- Нет неявного insert для detached; используйте add/insert явно (если не включен `persistMissingId="insert"`).

Change‑tracking (opt‑in):
- `snapshot()` вызывает `mapper->snapshotEntity()` для сохранения значений полей.
- `markDirty()` без fields вызывает `snapshotEntity()` и сравнивает с предыдущим snapshot.
- `markDirty()` с fields всегда регистрирует update; поля валидируются через `updateFieldsAllowlist()`.
- Если `supportsFieldUpdate()` вернёт true — используется partial‑update.
- `clear()` очищает snapshots, так что change‑tracking применяется только в рамках текущего цикла.
- Состав snapshot зависит от update‑оператора:
  - если update использует `writeMap`, берутся только поля `write="update|both"`;
  - иначе берутся поля resultMap без `<id>`.

Partial‑update (patch‑like):
- UoW передаёт `$fields` в `updateGraph($entity, $fields)`.
- Внутри маппера вызывается `update{Entity}GraphFields` или `update{Entity}Fields`.
- Для SQL используйте динамический `<set>` с проверками вида `fields.name`.

Optimistic lock (opt‑in):
- Если `<update optimisticLock="true">`, то `update{Entity}Self/Fields`
  проверяют `rowCount` и бросают `OptimisticLockException` при `0`.
- SQL должен сам включать проверку версии (`WHERE id = ? AND version = ?`).
- При partial‑update поле версии автоматически добавляется в `fields`
  (если его не передали), чтобы bump работал корректно.

Пример (явный список полей):
```php
$uow->markDirty($user, ['email', 'name']);
$uow->flush();
```

## Межагрегатный порядок

При flush UoW сортирует объекты по типу перед insert и delete:
- Insert: типы‑зависимости вставляются первыми (User до Order, если Order ссылается на User).
- Delete: обратный порядок (Order до User).

Карта порядка генерируется `AggregateOrderGenerator` на этапе кодогенерации:
1. Загружает все `MapperIr` из всех XML.
2. Находит cross‑aggregate ссылки: `ownership="reference"` к типу из другого маппера.
3. Строит граф зависимостей и выполняет топологическую сортировку.
4. Выдаёт карту `[Class => priority]` (меньше = вставлять раньше).

Карта передаётся в `MapperRegistry::setAggregateOrder(...)`.
CLI `bin/archetype codegen` дополнительно генерирует класс
`{Root}\\Generated\\AggregateOrder` с константой `MAP` и методом `apply(...)`.
Если карта не задана — объекты обрабатываются в порядке добавления (стабильная сортировка).

Циклические зависимости между агрегатами — ошибка генерации.

## Стратегия идентификаторов
### назначен
- Идентификатор должен быть указан перед вставкой.
- UoW не анализирует idStrategy. Прямой insert может упасть на уровне БД,
  если id не задан.

### сгенерирован
- Идентификатор может быть null перед вставкой.
- UoW использует временный ключ (`spl_object_id`) до завершения вставки.
- Маппер устанавливает идентификатор после вставки (lastInsertId, selectKey, returning).
- Маппер добавляет сущность в IdentityMap после присвоения идентификатора.
Примечание для Postgres: в транзакции `lastInsertId()` может прерывать транзакцию, поэтому для
генерируемых id используйте `RETURNING` или `selectKey`.

persistMissingId (policy per mapper):
- По умолчанию `persist()` требует id.
- `persistMissingId="insert"` (в resultMap) разрешает `persist()` без id и трактует это как insert.
  Допустимо только при `idStrategy="generated"`.
- UoW читает политику через `mapper->persistMissingIdPolicy($entity)`.

Сгенерированные идентификаторы требуют ровно одного `<id>` в resultMap.

## Порядок графа (без сортировки времени выполнения)
Генератор должен выдавать прямые операции графа:
- insertGraph(root) в порядке зависимости.
- updateGraph(root, fields) с фиксированным порядком owned‑связей (если сгенерирован).
- deleteGraph(root) в обратном порядке зависимости.

Дополнительно:
- `insertOrder="before|after"` задаёт, вставлять ли owned‑детей до или после родителя.
- `updateGraph` использует тот же порядок: `before` → self‑update → `after`;
  связи без `update` у дочернего resultMap пропускаются.
- Для deleteGraph используется обратный порядок относительно insertOrder.
- Detach‑операции выполняются перед удалением родителя.

Связи "владения":
- Каскадная вставка и удаление с использованием фиксированного порядка.
- Циклы не допускаются; генератор должен завершиться с ошибкой, если существует цикл владения.
- Если нужны циклы, требуется отдельный двухфазный режим (не в v1).

Ссылочные связи:
- Нет операций каскадирования.
- Только назначение ключей или записи в таблицы ссылок.

## deleteMode
Применяется только к связям "владения":
- cascade: удалить детей.
- detach: разорвать связь, не удалять детей.
  Пример: установить FK в null или удалить строку соединения.
  Если detach‑statement не требует child‑параметров — вызывается один раз.
  Если требует child‑параметры — вызывается в цикле по детям.

## orphanRemoval
Применяется только к собственным коллекциям.
Без отслеживания изменений, удаление-сирот явно:
- Генератор предоставляет `delete{Owner}{Relation}Orphans(items)`.
- Маппер реализует `removeOrphans(relation, items)` — dispatch по имени relation.
- Нет неявного обнаружения в стандартном потоке.
- UoW вызывает `mapper->removeOrphans(relation, items)` во время flush.

## Транзакции
- UoW начинает транзакцию для flush, подтверждает на успех, откатывает при ошибке.
- Композитный TransactionExecutor может координировать DB и HTTP транзакции.

### Retry policy (конфликты/дедлоки)
UoW может повторить `flush()` при deadlock/serialization failure.
По умолчанию включён безопасный профиль:
- `maxRetries=1`
- `baseDelayMs=0`
- `maxDelayMs=0`
- `jitter=0.0`

Применяется только вокруг `flush()`. При необходимости профиль можно переопределить:

```php
use Archetype\Database\RetryPolicy;
use Archetype\Mapper\UnitOfWork;

$policy = RetryPolicy::forDeadlocks(
    maxRetries: 2,
    baseDelayMs: 50,
    maxDelayMs: 1000,
    jitter: 0.2
);

$uow = new UnitOfWork($registry, $tx, $policy);
// или позже:
$uow->setRetryPolicy($policy);
```

Отключение retry:
```php
$uow->setRetryPolicy(null);
```

Ретрай срабатывает по SQLSTATE `40001/40P01` и драйвер‑кодам `1213/1205`
(MySQL deadlock/timeout). Если `flush()` содержит внешние эффекты (HTTP),
повторы могут привести к дубликатам — включайте осознанно.

Правила для режимов flush:
- `per_flush` и `join_existing` при `tx level=0`: envelope + retry.
- `join_existing` при `tx level>0`: без envelope/retry (внешний tx-контекст управляет ретраями).
- `no_transaction`: без envelope/retry.
- `fastSingleStatement`: без envelope/retry только при прохождении guard; иначе fallback в `per_flush`.

## Примечания по производительности
- Все решения графа делаются в момент генерации кода.
- Время выполнения не должно создавать списки смежности или вычислять порядок.
- IdentityMap избегает повторной гидрации для чтений.
- UoW не использует `method_exists` и naming‑convention для CRUD — только контракт `WriteGraphMapper`.
- Межагрегатная сортировка использует заранее сгенерированную карту приоритетов.

## Возможные расширения
- Перенос attach/merge в контракт WriteGraphMapper.
- Генерация MapperRegistry (сейчас ручная конфигурация).
- Политика обновления identity map при updateGraph (если нужно).
