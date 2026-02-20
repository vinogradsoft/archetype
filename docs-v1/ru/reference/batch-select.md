# 📦 Batch-select и N+1

Пакетная загрузка связанных сущностей: решение проблемы N+1 через `batch="true"`.

---

## 📋 Содержание

1. [Проблема N+1](#-проблема-n1)
2. [Решение: batch-select](#-решение-batch-select)
3. [XML-настройка](#-xml-настройка)
4. [batchChunk](#-batchchunk)
5. [Составные ключи](#-составные-ключи)
6. [Batch для коллекций (DML)](#-batch-для-коллекций-dml)
7. [Сравнение подходов](#-сравнение-подходов)

---

## ⚠️ Проблема N+1

При загрузке 100 постов с автором через вложенный SELECT:

```
SELECT * FROM posts                    -- 1 запрос
SELECT * FROM users WHERE id = 1       -- +1
SELECT * FROM users WHERE id = 2       -- +1
SELECT * FROM users WHERE id = 3       -- +1
...                                    -- = 101 запрос
```

Это **N+1**: 1 основной запрос + N запросов на связи.

---

## 🎯 Решение: batch-select

С `batch="true"` Archetype собирает все нужные ключи и делает **один** запрос:

```
SELECT * FROM posts                    -- 1 запрос
SELECT * FROM users WHERE id IN (1,2,3,...) -- 1 запрос
                                       -- = 2 запроса
```

---

## 📝 XML-настройка

### Основной запрос

```xml
<resultMap id="PostMap" type="App\Post">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <association property="author"
               select="findUsersByIds"
               column="user_id"
               batch="true"/>
</resultMap>

<select id="getPosts" resultMap="PostMap">
  SELECT id, title, user_id FROM posts
</select>
```

### Batch-запрос

Запрос **должен** принимать коллекцию ключей через `<foreach>`:

```xml
<select id="findUsersByIds" resultMap="UserMap">
  SELECT id, username
  FROM users
  WHERE id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</select>
```

### Атрибуты

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `batch` | | `true` — включить пакетную загрузку |
| `select` | ✅ | ID SELECT-запроса для загрузки (должен принимать коллекцию) |
| `column` | ✅ | Колонка с ключом связи |
| `batchChunk` | | Размер пакета (по умолчанию все ключи одним запросом) |
| `selectBatchId` | | ID отдельного batch-запроса (если отличается от `select`) |
| `batchParam` | | Имя параметра коллекции в batch-запросе (по умолчанию `ids`) |

### Как это работает

1. Основной SELECT загружает посты, собирает все `user_id`
2. Уникальные значения `user_id` группируются
3. Один запрос `findUsersByIds` с `WHERE id IN (...)` загружает всех авторов
4. Маппер сопоставляет авторов с постами по ключу

---

## 📏 batchChunk

Если связанных ключей очень много, можно разбить на чанки:

```xml
<association property="author"
             select="findUsersByIds"
             column="user_id"
             batch="true"
             batchChunk="200"/>
```

При 1000 уникальных user_id с `batchChunk="200"`:

```
SELECT * FROM users WHERE id IN (1..200)    -- чанк 1
SELECT * FROM users WHERE id IN (201..400)  -- чанк 2
SELECT * FROM users WHERE id IN (401..600)  -- чанк 3
SELECT * FROM users WHERE id IN (601..800)  -- чанк 4
SELECT * FROM users WHERE id IN (801..1000) -- чанк 5
```

5 запросов вместо 1000.

---

## 🔑 Составные ключи

Для связи по нескольким колонкам используется `selectBatchId` и `batchParam`:

### XML

```xml
<resultMap id="CommentMap" type="App\Comment">
  <id property="id" column="id"/>
  <result property="body" column="body"/>
  <association property="author"
               select="findUserByIdAndTenant"
               selectBatchId="findUsersByIdAndTenant"
               batch="true"
               batchParam="keys"
               column="{id=user_id, tenantId=tenant_id}"/>
</resultMap>
```

### Одиночный запрос (fallback)

```xml
<select id="findUserByIdAndTenant" resultMap="UserMap">
  SELECT id AS user_id, tenant_id, username
  FROM users
  WHERE id = #{id} AND tenant_id = #{tenantId}
</select>
```

### Batch-запрос

```xml
<select id="findUsersByIdAndTenant" resultMap="UserMap">
  SELECT id AS user_id, tenant_id, username
  FROM users
  WHERE (id, tenant_id) IN
  <foreach collection="keys" item="key" open="(" close=")" separator=",">
    (#{key.id}, #{key.tenantId})
  </foreach>
</select>
```

### Как читать

| Атрибут | Что делает |
|---------|-----------|
| `select` | Запрос для одиночной загрузки (без batch) |
| `selectBatchId` | Отдельный запрос для batch-загрузки |
| `batchParam` | Имя коллекции в batch-запросе (`keys` вместо `ids`) |
| `column="{...}"` | Маппинг составного ключа: `параметр=колонка` |

---

## 🔄 Batch для коллекций (DML)

`batchChunk` также используется для пакетных DML-операций с owned-коллекциями:

```xml
<resultMap id="UserMap" type="App\User"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <collection property="projects" resultMap="ProjectMap"
              ownership="owned"
              insertBatchId="insertProjects"
              updateBatchId="updateProjects"
              deleteBatchId="deleteProjects"
              batchChunk="1000"/>
</resultMap>
```

При `$uow->flush()` вставка 5000 проектов будет разбита на 5 пакетов по 1000.

---

## 📊 Сравнение подходов

| Подход | Запросов | N+1 | Когда |
|--------|---------|:---:|-------|
| Вложенный SELECT | N+1 | Да | Мало сущностей, простая связь |
| Batch-select | 1+ceil(N/chunk) | Нет | Много сущностей |
| JOIN | 1 | Нет | Всегда нужны связи, нет дублирования |
| Lazy | 0..N | Возможно | Связи нужны не всегда |

### Рекомендации

- **Менее 10 сущностей**: вложенный SELECT без batch — нормально
- **10–100 сущностей**: `batch="true"` без batchChunk
- **100+ сущностей**: `batch="true" batchChunk="200"` (или другой размер)
- **Всегда нужна связь**: JOIN (без select вообще)

---

## 🔗 См. также

- [Маппинг отношений](association-mapping.md) — association, collection, select, column
- [Ленивая загрузка](lazy-loading.md) — отложенная загрузка
- [Динамический SQL](dynamic-sql-reference.md) — foreach для IN-списков
- [Главная](../index.md) — навигация
