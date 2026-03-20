# 🔗 Маппинг отношений

`<association>` и `<collection>` описывают связи между сущностями: через JOIN (`resultMap`) или отдельный select (`select`).

Ниже правила сверены с parser/runtime (`MapperXmlParser`, `RelationCodeRenderer`, `WriteGraphRenderer`, `CollectionHelper`).

---

## 📋 Содержание

1. [Два режима связей](#-два-режима-связей)
2. [Когда применять](#-когда-применять)
3. [JOIN-связи (`resultMap`)](#-join-связи-resultmap)
4. [Select-связи (`select`)](#-select-связи-select)
5. [Batch-select (`batch`)](#-batch-select-batch)
6. [Ownership (`reference` / `owned` / `link`)](#-ownership-reference--owned--link)
7. [orphanRemoval](#-orphanremoval)
8. [backref](#-backref)
9. [collectionClass](#-collectionclass)
10. [Lazy-загрузка (`lazy`)](#-lazy-загрузка-lazy)
11. [fetchProfile](#-fetchprofile)
12. [Заметки по безопасности](#-заметки-по-безопасности)
13. [Что валидирует parser](#-что-валидирует-parser)
14. [Таблицы атрибутов](#-таблицы-атрибутов)

---

## 🧭 Два режима связей

У relation обязательно должен быть **один** из вариантов:

- `resultMap="..."` - связь строится из текущей SQL-строки (JOIN-модель).
- `select="..."` - связь догружается отдельным методом.

`resultMap` и `select` взаимоисключающие.

Пример с обоими типами:

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>

  <!-- JOIN-связь -->
  <collection property="posts"
              resultMap="PostMap"
              columnPrefix="post_"/>

  <!-- Select-связь -->
  <association property="profile"
               select="findProfileByUserId"
               column="id"/>
</resultMap>
```

---

## 🧭 Когда применять

Выбор между `JOIN` и `select` обычно определяется тем, как вы читаете данные:

- Нужен “экран деталей” (одна сущность и несколько связей) и важна минимальная латентность: чаще подходит `JOIN` с `columnPrefix`.
- Нужен список (100-1000 строк) и у каждой строки есть связь: чаще подходит `select` + `batch="true"`, чтобы не получить N+1.
- Связь нужна редко или условно: подходит `fetchProfile` (компиляция разных вариантов маппера) или `lazy="true"` (если вы контролируете место, где это будет вызвано).

Практическая эвристика:
- `JOIN` для коротких деревьев и маленьких коллекций.
- `select` + `batch` для больших списков и “справочников по ключам”.
- `lazy` только если вы уверены, что в runtime не появится N+1 “случайно”.

---

## 🔗 JOIN-связи (`resultMap`)

### Базовый пример

```xml
<resultMap id="PostMap" type="App\Post\Post">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
</resultMap>

<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>

  <collection property="posts"
              resultMap="PostMap"
              columnPrefix="post_"/>
</resultMap>
```

```sql
SELECT
  u.id,
  u.name,
  p.id    AS post_id,
  p.title AS post_title
FROM users u
LEFT JOIN posts p ON p.user_id = u.id
```

### Важные правила

- Если в `resultMap` есть relation-элементы, у родительского `resultMap` должен быть минимум один `<id>`.
- Для `<collection resultMap="...">` целевой `resultMap` обязан иметь минимум один `<id>`.
- `columnPrefix` для sibling relations в одном `resultMap` не должен повторяться.
- Если `columnPrefix` не задан, parser проверяет коллизии колонок между parent/target и может завершить parse ошибкой.
- Для nested JOIN префиксы конкатенируются (`order_` + `user_` -> `order_user_`).

### Поведение гидрации

- Коллекции дедуплицируются по `<id>` целевого `resultMap`.
- Для collection без дочерних строк назначается пустой список (`[]` или `collectionClass`-объект).
- Для association значение назначается, только когда из строки можно построить дочерний объект; иначе остаётся значение по умолчанию свойства.

---

## 🔎 Select-связи (`select`)

### Базовый пример

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>

  <association property="profile"
               select="findProfileByUserId"
               column="id"/>
</resultMap>

<select id="findProfileByUserId" resultMap="ProfileMap">
  SELECT id, bio FROM profiles WHERE user_id = #{id}
</select>
```

### `column` как map

Для select с несколькими параметрами:

```xml
<association property="setting"
             select="findSetting"
             column="{userId=id, key=setting_key}"/>

<select id="findSetting" resultMap="SettingMap">
  SELECT *
  FROM settings
  WHERE user_id = #{userId}
    AND key = #{key}
</select>
```

Формат map: `{param=column, ...}`.
И `param`, и `column` должны быть валидными identifier.

### Правила select-связей

- `columnPrefix` нельзя использовать вместе с `select`.
- Для `select` обязателен `column` (обычный или map-формат).
- `column` вне `select` запрещён.
- Без map `select` должен использовать ровно один параметр.
- С map число пар должно совпадать с параметрами select, и все `param` должны существовать в select.

### Return type проверки

- Для relation-`collection` select должен возвращать `array|iterable` (или `mixed`).
- Для relation-`association` select не должен возвращать `array|iterable`.

### `NULL` поведение

- Если значение `column` = `NULL`: association -> `null`, collection -> пустая коллекция.
- Для map-формата: если любой ключевой компонент `NULL`, применяется то же поведение.

---

## ⚡ Batch-select (`batch`)

`batch="true"` доступен только для relation с `select`.

```xml
<association property="author"
             select="findUserByIdAndTenant"
             selectBatchId="findUsersByIdAndTenant"
             batch="true"
             batchParam="keys"
             batchChunk="200"
             column="{id=user_id, tenantId=tenant_id}"/>
```

### Атрибуты

- `batch="true"` - включает batch-режим.
- `selectBatchId` - отдельный select для batch (опционально, иначе используется `select`).
- `batchParam` - имя collection-параметра batch-select.
- `batchChunk` - размер чанка для batch-вызовов (положительное целое).

### Ограничения

- `selectBatchId` допустим только при `batch="true"`.
- `batchParam` допустим только при `batch="true"`.
- При composite-map (`column="{...}"`) и `batch="true"` обязателен `selectBatchId`.
- Batch-select должен быть `<select>` и возвращать `array|iterable` (или `mixed`).
- Batch-select должен иметь `resultMap`.
- `resultMap` batch-select должен содержать колонки, используемые как relation key (`column`/`column-map`).
- Batch-select должен иметь ровно один collection-параметр (или ровно тот, что указан в `batchParam`).
- При наличии interface parser проверяет, что этот параметр имеет тип `array|iterable`.

---

## 🏠 Ownership (`reference` / `owned` / `link`)

### `ownership="reference"` (по умолчанию)

Связь только для чтения/привязки в объекте. Каскадных write-операций для relation нет.

### `ownership="owned"`

Relation считается частью aggregate, подключается в write-graph (`insertGraph/updateGraph/deleteGraph`).

Ключевые атрибуты:

- `insertOrder="before|after"` (default: `after`)
- `deleteMode="cascade|detach"` (default: `cascade`)
- `detach="..."` (только при `deleteMode="detach"`)
- `detachBatch="..."` / `detachBatchParam="..."` (только owned collection + `deleteMode="detach"`)
- `insertBatch` / `insertBatchParam` (owned collection)
- `updateBatch` / `updateBatchParam` (owned collection)
- `deleteBatch` / `deleteBatchParam` (owned collection, но не при `deleteMode="detach"`)

Порядок операций:

- `insertOrder="before"`: owned insert до parent insert.
- `insertOrder="after"`: owned insert после parent insert.
- Для `deleteMode="cascade"` порядок delete зеркалируется относительно `insertOrder`.
- Для `deleteMode="detach"` вызываются detach-операции вместо delete children.

### `ownership="link"`

Many-to-many через link-операторы.

```xml
<collection property="tags"
            resultMap="TagMap"
            columnPrefix="tag_"
            ownership="link"
            link="linkPostTag"
            unlink="unlinkPostTag"
            unlinkByOwner="unlinkPostTags"/>
```

Правила:

- `link` обязателен и должен ссылаться на `<insert>`.
- `unlink` и `unlinkByOwner` (если заданы) должны ссылаться на `<update>` или `<delete>`.
- `link/unlink/unlinkByOwner` запрещены для ownership, отличного от `link`.
- Relation должна иметь target `resultMap` (напрямую или через `select`).

Поведение write-graph:

- `updateGraph`: если есть `unlinkByOwner`, сначала выполняется `unlinkByOwner`, потом `link` для текущего набора.
- `deleteGraph`: если есть `unlinkByOwner`, выполняется он; иначе используется `unlink` по элементам.

---

## 🧹 orphanRemoval

Доступно только для `ownership="owned"` + `<collection>`.

```xml
<collection property="projects"
            resultMap="ProjectMap"
            columnPrefix="project_"
            ownership="owned"
            orphanRemoval="true"
            orphanRemovalByOwner="deleteProjectsByUser"/>
```

Правила:

- `orphanRemovalByOwner` можно задать только вместе с `orphanRemoval="true"`.
- `orphanRemovalByOwner` должен ссылаться на `<delete>`.
- Parser валидирует, что `orphanRemovalByOwner` работает с owner-параметрами (не с child-параметрами).

Интеграция с UoW:

```php
$uow->removeOrphans($user, 'projects', $removedItems);
$uow->removeOrphansByOwner($user, 'projects');
```

---

## 🔙 backref

`backref` записывает parent-объект в child после гидрации relation.

```xml
<collection property="comments"
            resultMap="CommentMap"
            columnPrefix="comment_"
            backref="post"/>
```

Присваивание выполняется через стратегию `assign` (`setter` или reflection-path).

---

## 📦 collectionClass

`collectionClass` доступен только для `<collection>`.

```xml
<collection property="tags"
            resultMap="TagMap"
            columnPrefix="tag_"
            collectionClass="App\Collection\ObjectList"/>
```

Runtime-поведение (`CollectionHelper`):

- Создание: `new CollectionClass()` (без аргументов).
- Наполнение: через `merge(array)` или `add(item)` или `set(key, item)` или `ArrayAccess`.
- Если класс не найден или не поддерживает один из путей наполнения -> `RuntimeException`.

`collectionClass` обязателен для lazy-collection.

---

## 💤 Lazy-загрузка (`lazy`)

`lazy` работает только для relation с `select`.

```xml
<association property="profile"
             select="findProfileByUserId"
             column="id"
             lazy="true"/>

<collection property="posts"
            select="findPostsByUserId"
            column="id"
            lazy="true"
            collectionClass="App\Collection\ObjectList"/>
```

Ограничения:

- `lazy` можно включать только с `select`.
- `lazy` несовместим с `batch="true"`.
- Для lazy-collection обязателен `collectionClass`.
- Select lazy-связи должен иметь `resultMap`.
- Target `resultMap` для lazy должен быть без relation-элементов.

---

## 🎛️ fetchProfile

Relation можно включать только для выбранных профилей codegen:

```xml
<association property="profile"
             select="getProfileByUserId"
             column="id"
             fetchProfile="detail,full"/>
```

Если активный `fetchProfile` не совпал, relation исключается на parse-этапе.

---

## 🔒 Заметки по безопасности

### Мульти-тенантность и scoping

Если данные разделены по tenant (или любому scope ключу), relation-select должен включать этот ключ явно.
Иначе легко получить cross-tenant read, когда связь догружается “только по id”.

Пример: вместо `column="user_id"` использовать composite map и select с двумя параметрами:

```xml
<association property="author"
             select="findUserByIdAndTenant"
             column="{id=user_id, tenantId=tenant_id}"/>
```

### Производительность как фактор безопасности

Неконтролируемый N+1 и “случайная” lazy-загрузка может превратиться в DoS по нагрузке.
Если relation может дернуть БД многократно на один запрос, фиксируйте это в дизайне чтения: `batch="true"`, `fetchProfile`, лимиты, отдельные query-методы.

---

## ✅ Что валидирует parser

Основные ошибки, которые ловятся заранее:

- nested property path в `property` relation (`a.b`, `a[0]`) запрещены;
- отсутствует и `resultMap`, и `select`;
- конфликт `resultMap` + `select`;
- неверные `ownership/deleteMode/insertOrder`;
- неверные комбинации batch-атрибутов;
- `batchChunk` не положительное число;
- циклы `resultMap`-relations и отдельные циклы для owned-графа;
- дублирующиеся `columnPrefix` у siblings;
- неизвестные statement id или неверный тип statement (`link` не insert, `detach` не update/delete и т.п.);
- ошибки сигнатур relation-methods (параметры/типы) при наличии `interface`.

---

## 📊 Таблицы атрибутов

### `<association>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `property` | ✅ | Имя свойства relation |
| `resultMap` | | Target resultMap (JOIN-режим) |
| `columnPrefix` | | Префикс колонок target resultMap (только с `resultMap`) |
| `select` | | ID relation-select |
| `column` | при `select` | Колонка или map `{param=column}` |
| `batch` | | `true|false` (только с `select`) |
| `selectBatchId` | | Отдельный select для batch |
| `batchParam` | | Имя collection-параметра batch-select |
| `batchChunk` | | Chunk size для batch-select / write-batch |
| `backref` | | Имя child-свойства для обратной ссылки |
| `lazy` | | Ленивая загрузка (только `select`) |
| `fetchProfile` | | CSV-список профилей codegen |
| `cacheUsage` | | `read_only|nonstrict_read_write|read_write`; metadata для relation L2 cache |
| `cacheRegion` | | Имя region; требует `cacheUsage` |
| `ownership` | | `reference|owned|link` (default `reference`) |
| `insertOrder` | | `before|after` (только `owned`) |
| `deleteMode` | | `cascade|detach` (только `owned`) |
| `detach` | | Statement id для detach при `deleteMode="detach"` |
| `link` | | Statement id `<insert>` (обязателен при `ownership="link"`) |
| `unlink` | | Statement id `<update|delete>` (только `ownership="link"`) |
| `unlinkByOwner` | | Statement id `<update|delete>` (только `ownership="link"`) |

### `<collection>` (дополнительно к `<association>`)

| Атрибут | Описание |
|---------|----------|
| `collectionClass` | Класс контейнера коллекции |
| `orphanRemoval` | `true|false` (только `ownership="owned"`) |
| `orphanRemovalByOwner` | Statement id `<delete>` для удаления children по owner |
| `insertBatch` / `insertBatchParam` | Batch insert owned-children |
| `updateBatch` / `updateBatchParam` | Batch update owned-children |
| `deleteBatch` / `deleteBatchParam` | Batch delete owned-children |
| `detachBatch` / `detachBatchParam` | Batch detach owned-children |

Для relation cache в Archetype канонический runtime/API-surface сегодня выражен через cached collection paths с `select`.
Подробности по contract, region names и ограничениям см. в [L2 cache](l2-cache.md).

---

## 🔗 См. также

- [XML-маппинг (основы)](xml-mapping.md)
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [L2 cache](l2-cache.md)
- [Batch-select и N+1](batch-select.md)
- [Ленивая загрузка](lazy-loading.md)
- [Unit of Work](unit-of-work.md)
- [Работа с отношениями (tutorial)](../tutorials/working-with-relations.md)
- [Главная](../index.md)
