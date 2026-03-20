# 📦 Batch-select и N+1

`batch="true"` для relation с `select` уменьшает количество запросов при загрузке связей.

Страница синхронизирована с `MapperXmlParser` и `RelationCodeRenderer`.

---

## 📋 Содержание

1. [Что решает batch-select](#-что-решает-batch-select)
2. [Когда применять](#-когда-применять)
3. [Базовая настройка](#-базовая-настройка)
4. [Требования parser](#-требования-parser)
5. [Составные ключи](#-составные-ключи)
6. [batchChunk](#-batchchunk)
7. [Как работает runtime](#-как-работает-runtime)
8. [Заметки по безопасности](#-заметки-по-безопасности)
9. [Batch-операции для owned-коллекций (write-graph)](#-batch-операции-для-owned-коллекций-write-graph)
10. [Сравнение подходов](#-сравнение-подходов)

---

## ⚠️ Что решает batch-select

Проблема при relation с обычным `select`:

- 1 запрос на основной список;
- + отдельные relation-запросы по каждому ключу.

С `batch="true"` mapper:

- собирает ключи relation;
- делает один batch-select (или несколько по `batchChunk`);
- распределяет результат по owner-объектам.

---

## 🧭 Когда применять

`batch="true"` имеет смысл, когда relation грузится через `select`, и вы читаете список owner-объектов:

- Любые списки “100+ строк”, где у каждой строки есть связь (автор, счетчик, статус, справочник по id).
- Экран “таблица + колонка из связанной сущности”, где `JOIN` делать тяжело или неудобно.
- Сценарии, где `JOIN` размножает строки (один ко многим), и вы не хотите таскать дубликаты данных по сети.

Когда лучше не использовать:
- Когда связь почти всегда нужна и данных мало: проще и быстрее `JOIN`.
- Когда связь нужна редко: лучше `fetchProfile` или отдельный query-метод, чем “ленивые” догрузки в произвольном месте.

---

## 📝 Базовая настройка

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="username" column="username"/>
</resultMap>

<resultMap id="PostMap" type="App\Post\Post">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <association property="author"
               select="findUsersByIds"
               column="user_id"
               batch="true"/>
</resultMap>

<select id="findUsersByIds" resultMap="UserMap">
  SELECT id, username
  FROM users
  WHERE id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</select>
```

`batch` работает и для `<association>`, и для `<collection>` (если relation задан через `select`).

---

## ✅ Требования parser

### Для relation c `batch="true"`

- `batch` допустим только для relation с `select`.
- `column` обязателен (`column="user_id"` или map `column="{...}"`).
- `lazy="true"` вместе с `batch="true"` запрещён.

### Для batch-select statement

- `selectBatchId` (если указан) должен указывать на `<select>`.
- return type batch-select: `array|iterable` (или `mixed`).
- batch-select обязан иметь `resultMap`.
- batch-select должен использовать ровно один параметр коллекции.
- если задан `batchParam`, batch-select должен использовать только этот параметр.
- если `batchParam` не задан, parser берёт единственный параметр batch-select автоматически.
- при наличии `interface` параметр batch-select должен быть `array|iterable`.

### Для ключевых колонок

- колонки из relation `column` / `column-map` должны существовать в `resultMap` batch-select.

---

## 🔑 Составные ключи

Для composite-ключа используйте `column-map` и отдельный `selectBatchId`:

```xml
<association property="author"
             select="findUserByIdAndTenant"
             selectBatchId="findUsersByIdAndTenant"
             batch="true"
             batchParam="keys"
             column="{id=user_id, tenantId=tenant_id}"/>

<select id="findUserByIdAndTenant" resultMap="UserMap">
  SELECT u.id AS user_id, u.tenant_id AS tenant_id, u.username
  FROM users u
  WHERE u.id = #{id} AND u.tenant_id = #{tenantId}
</select>

<select id="findUsersByIdAndTenant" resultMap="UserMap">
  SELECT u.id AS user_id, u.tenant_id AS tenant_id, u.username
  FROM users u
  WHERE (u.id, u.tenant_id) IN
  <foreach collection="keys" item="key" open="(" close=")" separator=",">
    (#{key.id}, #{key.tenantId})
  </foreach>
</select>
```

Важно: при `batch="true"` + `column="{...}"` (больше 1 пары) `selectBatchId` обязателен.

---

## 📏 batchChunk

`batchChunk` ограничивает размер одного batch-вызова:

```xml
<association property="author"
             select="findUsersByIds"
             column="user_id"
             batch="true"
             batchChunk="200"/>
```

Правила:

- значение должно быть положительным целым;
- для select-batch работает и на `<association>`, и на `<collection>`;
- `batchChunk` без batch-операции (ни `batch="true"`, ни write-batch атрибутов) -> parse error.

---

## ⚙️ Как работает runtime

Общая схема для relation batch:

1. Во время гидрации owner-объектов mapper накапливает ключи relation.
2. Выполняет batch-select (с учётом `batchChunk`, если задан).
3. Группирует полученные child-объекты по relation key.
4. Назначает:
   - для `<association>` — первый элемент группы (или `null`);
   - для `<collection>` — всю группу (или пустую коллекцию).

Нюансы:

- для composite-ключей группировка идёт по сериализованному tuple;
- для `collectionClass` результат коллекции оборачивается через `CollectionHelper::build(...)`;
- при `backref` mapper проставляет обратную ссылку на owner.

---

## 🔒 Заметки по безопасности

### N+1 и нагрузка

Batch-select решает N+1 по запросам, но не отменяет контроль объёма.
Если ключей очень много, один гигантский `IN (...)` может стать проблемой по:
- времени выполнения запроса;
- лимитам драйвера/БД;
- размеру SQL и плану выполнения.

Практика: почти всегда задавайте `batchChunk` (например `100..1000`) и измеряйте.

### Мульти-тенантность и scoping

Если данные разделены по tenant/scope, не используйте batch “только по id”.
Для этого и существует composite `column="{...}"` + `selectBatchId`: вы явно добавляете tenantId в ключ.

---

## 🔄 Batch-операции для owned-коллекций (write-graph)

`batchChunk` и batch-атрибуты используются не только в relation-select, но и в write-graph для `ownership="owned"` + `<collection>`.

Доступные атрибуты:

- `insertBatch` / `insertBatchParam`
- `updateBatch` / `updateBatchParam`
- `deleteBatch` / `deleteBatchParam`
- `detachBatch` / `detachBatchParam`
- `batchChunk`

Пример:

```xml
<collection property="projects"
            resultMap="ProjectMap"
            columnPrefix="project_"
            ownership="owned"
            insertBatch="insertProjectsBatch"
            updateBatch="updateProjectsBatch"
            deleteBatch="deleteProjectsBatch"
            batchChunk="1000"/>
```

Ключевые ограничения:

- batch DML-атрибуты разрешены только для `ownership="owned"` + `<collection>`;
- для relation с `select` эти DML-batch атрибуты запрещены;
- `detachBatch` используется только с `deleteMode="detach"`.

---

## 📊 Сравнение подходов

| Подход | Запросов на связи | Риск N+1 | Когда лучше |
|--------|-------------------|:--------:|-------------|
| `select` без batch | до N | Да | маленькие выборки |
| `select` + `batch="true"` | 1..ceil(N/chunk) | Нет | списки со связями |
| JOIN (`resultMap`) | 0 дополнительных | Нет | когда связь нужна всегда |
| `lazy="true"` | 0..N (по факту доступа) | Возможен | когда связь читается редко |

---

## 🔗 См. также

- [Маппинг отношений](association-mapping.md)
- [Ленивая загрузка](lazy-loading.md)
- [Unit of Work](unit-of-work.md)
- [Главная](../index.md)
