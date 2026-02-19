# IdentityMap и UoW

Этот документ фиксирует текущую семантику identity map и Unit of Work
в генераторе/рантайме. Цель — предсказуемое поведение без рантайм‑магии.

## IdentityMap
**Область действия**
- Identity map хранится в `MapperRegistry` как общий кэш.
- Сгенерированные мапперы получают ссылку через `setIdentityMap(...)`.
- Один registry = один общий кэш на уровне приложения/EntityManager.

**Ключ**
- Ключ строится из всех `<id>`‑колонок resultMap.
- Генерация ключа выполняется через `MapperHelper::buildKey(...)`.
- Если хотя бы одна id‑колонка `NULL`, ключ отсутствует ⇒ сущность не кешируется.

**Когда используется**
- Только для `select` с `resultMap`, где есть `<id>`‑колонки.
- Если ключ найден и сущность уже в identity map — возвращается тот же объект.
- При join‑select с отношениями identity map применяется на корневом объекте,
  а вложенные отношения дедуплицируются в рамках текущего запроса (локальные индексы).

**Когда НЕ используется**
- Для select без resultMap (scalar/selectResultType).
- Для resultMap без `<id>` (нет ключа).
- Для update/delete без id‑ключа (ключ не вычисляется).

## Unit of Work (UoW)
**Принцип**
- UoW — это очереди insert/update/delete + explicit orphanRemoval.
- UoW не проверяет identity map и не требует managed‑сущностей.

**Семантика**
- `add/insert(entity)` → вставка (explicit).
- `persist/update(entity)` → обновление; если есть `getId()` и id пустой — ошибка.
- `attach(entity)` → регистрация объекта в identity map без записи в БД;
  если по ключу уже есть другой объект — ошибка.
- `merge(entity)` → вернуть управляемый экземпляр по id; если найден — вернуть existing,
  иначе зарегистрировать текущий.
- `remove/delete(entity)` → удаление; если сущность была `new`, она просто снимается с очереди.
- `removeOrphans(owner, relation, items)` → явное удаление сирот, без change‑tracking.
- `snapshot(entity)` → сохранить снимок полей сущности для явного change‑tracking.
- `markDirty(entity, fields|null)` → если snapshot есть и изменений нет — update пропускается;
  с fields обновление выполняется всегда.
- При `markDirty(..., fields)` UoW вызывает `updateGraph(entity, fields)`; внутри маппера
  используется `update{Entity}Fields`/`update{Entity}GraphFields` (если поддерживается).
- Если явные `fields` переданы, но маппер не поддерживает fields‑update —
  выбрасывается ошибка.
- Allowlist полей берётся из `update{Entity}FieldsAllowlist()`; явные поля валидируются,
  auto‑diff пересекается с allowlist (если он есть).
- Snapshot формируется по update‑оператору:
  - если update использует `writeMap`, берутся поля `write="update|both"`;
  - иначе поля resultMap без `<id>`.
- `flush()` выполняет `insert -> update -> orphanRemoval -> delete` в транзакции.

**Optimistic lock**
- Для `<update optimisticLock="true">` маппер проверяет `rowCount` и кидает
  `OptimisticLockException`, если update не затронул ни одной строки.
- SQL должен включать проверку версии в `WHERE`.
- Для partial‑update поле версии автоматически добавляется в `fields`,
  если оно не передано явно.

**Пример: partial‑update через markDirty**
```php
$uow->snapshot($user);
$user->setEmail('new@example.com');
$uow->markDirty($user, ['email']);
$uow->flush();
```

XML (динамический update):
```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

**Id strategy**
- `assigned`: id должен быть задан до insert (контроль в генерируемом коде).
- `generated`: id может отсутствовать до insert, но после insert должен появиться
  (если insert возвращает scalar id — присваивается через `MapperHelper::assignKey`).
  `persistMissingId="insert"` позволяет `persist()` трактовать отсутствие id как insert (per resultMap).

**Регистрация/снятие в identity map**
- После успешного `insertGraph` сущность регистрируется, если вычисляется ключ.
- После `deleteGraph` сущность снимается из identity map, если вычисляется ключ.

## Ограничения текущей версии
- IdentityMap общий только в пределах одного `MapperRegistry`; между разными registry не шарится.
- Прямые `insert/update/delete` (statement‑методы) не трогают identity map;
  регистрация/снятие — только через `insertGraph/deleteGraph` или `attach/merge`.
- Нет автоматического change‑tracking: изменения фиксируются только через явные `snapshot/markDirty`.
  Auto‑diff доступен только если был вызван `snapshot()`.

**Attach/Merge dispatch**
- Сгенерированные мапперы реализуют `AttachMergeMapper` и принимают `attach(object)` / `merge(object)`.
- UoW вызывает attach/merge только через `AttachMergeMapper` (fallback отсутствует).

## Возможные улучшения (будущее)
- Опциональный change‑tracking (без скрытой магии) с доп. политиками сравнения.
- Явная политика обновления identity map после update (если потребуется).

## Ownership/orphanRemoval (кратко)
- `ownership="owned"` — часть агрегата; каскады управляются граф‑методами маппера.
- `ownership="reference"` — внешняя ссылка без каскадов.
- `deleteMode="cascade|detach"` действует только для owned; detach выполняет явный разрыв связи.
- `orphanRemoval=true` работает только для owned‑коллекций и вызывается через `removeOrphans(...)`.
- Helper для orphan‑remove: `delete{Owner}{Relation}Orphans(items)`.

Подробности — в `docs/design/uow-design_RU.md`.
