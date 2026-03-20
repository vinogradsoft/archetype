# 🔗 Работа с отношениями

Пошагово: как описывать связи `association`/`collection`, когда выбирать `JOIN` или nested `select`, и как включать `ownership` для записи через Unit of Work.

---

## 📋 Содержание

1. [Обзор](#-обзор)
2. [Подготовка](#-подготовка)
3. [One-to-One через association](#-one-to-one-через-association)
4. [One-to-Many через collection](#-one-to-many-через-collection)
5. [Many-to-Many через ownership link](#-many-to-many-через-ownership-link)
6. [Вложенный SELECT](#-вложенный-select)
7. [Batch-select против N+1](#-batch-select-против-n1)
8. [Ownership режимы](#-ownership-режимы)
9. [Чек-лист валидной связи](#-чек-лист-валидной-связи)
10. [Что дальше](#-что-дальше)

---

## 🎯 Обзор

Есть два базовых способа загрузки relation:

| Способ | Как настраивается | Когда подходит |
| --- | --- | --- |
| `JOIN` | `resultMap` + `columnPrefix` | Нужна связь сразу в одном SQL |
| Nested `select` | `select` + `column` | Связь читается отдельно (в т.ч. batch) |

И два relation-элемента:

- `<association>`: один объект (`User -> Profile`).
- `<collection>`: список объектов (`User -> Post[]`).

---

## 🗄️ Подготовка

### Таблицы

```sql
CREATE TABLE users (
    id   SERIAL PRIMARY KEY,
    name VARCHAR(255) NOT NULL
);

CREATE TABLE profiles (
    id      SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id),
    bio     TEXT
);

CREATE TABLE posts (
    id      SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id),
    title   VARCHAR(255) NOT NULL
);

CREATE TABLE tags (
    id   SERIAL PRIMARY KEY,
    name VARCHAR(100) NOT NULL
);

CREATE TABLE post_tags (
    post_id INT NOT NULL REFERENCES posts(id),
    tag_id  INT NOT NULL REFERENCES tags(id),
    PRIMARY KEY (post_id, tag_id)
);
```

### Сущности

```php
final class User
{
    public int $id;
    public string $name;
    public ?Profile $profile = null;
    /** @var Post[] */
    public array $posts = [];
}

final class Profile
{
    public int $id;
    public int $userId;
    public string $bio;
}

final class Post
{
    public int $id;
    public int $userId;
    public string $title;
    /** @var Tag[] */
    public array $tags = [];
}

final class Tag
{
    public int $id;
    public string $name;
}
```

---

## 🔹 One-to-One через association

`JOIN`-вариант: профиль грузится вместе с пользователем.

```xml
<resultMap id="ProfileMap" type="App\Profile">
  <id property="id" column="id"/>
  <result property="userId" column="user_id"/>
  <result property="bio" column="bio"/>
</resultMap>

<resultMap id="UserMap" type="App\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <association property="profile"
               resultMap="ProfileMap"
               columnPrefix="profile_"/>
</resultMap>

<select id="getUserWithProfile" resultMap="UserMap">
  SELECT
    u.id,
    u.name,
    p.id      AS profile_id,
    p.user_id AS profile_user_id,
    p.bio     AS profile_bio
  FROM users u
  LEFT JOIN profiles p ON p.user_id = u.id
  WHERE u.id = #{id}
</select>
```

Важно:

- `columnPrefix` применяется ко всем колонкам target `resultMap`.
- Если все relation-колонки `NULL`, `association` станет `null`.

---

## 🔸 One-to-Many через collection

`JOIN`-вариант: пользователь и его посты одним SQL.

```xml
<resultMap id="PostMap" type="App\Post">
  <id property="id" column="id"/>
  <result property="userId" column="user_id"/>
  <result property="title" column="title"/>
</resultMap>

<resultMap id="UserWithPostsMap" type="App\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <collection property="posts"
              resultMap="PostMap"
              columnPrefix="post_"/>
</resultMap>

<select id="getUserWithPosts" resultMap="UserWithPostsMap">
  SELECT
    u.id,
    u.name,
    p.id      AS post_id,
    p.user_id AS post_user_id,
    p.title   AS post_title
  FROM users u
  LEFT JOIN posts p ON p.user_id = u.id
  WHERE u.id = #{id}
  ORDER BY p.id
</select>
```

---

## 🔷 Many-to-Many через ownership link

Для чтения можно сделать обычный `JOIN` через link-таблицу.  
Для записи через UoW добавьте `ownership="link"` и statement-ы для link/unlink.

```xml
<resultMap id="TagMap" type="App\Tag">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
</resultMap>

<resultMap id="PostMap" type="App\Post"
           insert="insertPost" update="updatePost" delete="deletePost">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <collection property="tags"
              resultMap="TagMap"
              columnPrefix="tag_"
              ownership="link"
              link="linkPostTag"
              unlink="unlinkPostTag"
              unlinkByOwner="unlinkPostTags"/>
</resultMap>

<insert id="linkPostTag">
  INSERT INTO post_tags (post_id, tag_id)
  VALUES (#{post.id}, #{tag.id})
</insert>

<delete id="unlinkPostTag">
  DELETE FROM post_tags
  WHERE post_id = #{post.id} AND tag_id = #{tag.id}
</delete>

<delete id="unlinkPostTags">
  DELETE FROM post_tags
  WHERE post_id = #{post.id}
</delete>
```

`ownership="link"` управляет только link-таблицей, не удаляя сами `Tag`.

---

## 🔄 Вложенный SELECT

Вместо `JOIN` relation можно читать отдельным statement-ом:

```xml
<resultMap id="UserSelectMap" type="App\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <collection property="posts"
              select="findPostsByUserId"
              column="id"/>
</resultMap>

<select id="findUsers" resultMap="UserSelectMap">
  SELECT id, name
  FROM users
  ORDER BY id
</select>

<select id="findPostsByUserId" resultMap="PostMap">
  SELECT id, user_id, title
  FROM posts
  WHERE user_id = #{userId}
</select>
```

Этот вариант прост, но на списках часто даёт N+1.

---

## 🚀 Batch-select против N+1

Чтобы не вызывать relation-select на каждую строку, включайте `batch="true"`:

```xml
<resultMap id="PostBatchMap" type="App\Post">
  <id property="id" column="id"/>
  <result property="userId" column="user_id"/>
  <result property="title" column="title"/>
</resultMap>

<resultMap id="UserBatchMap" type="App\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <collection property="posts"
              select="findPostsByUserIds"
              column="user_id"
              batch="true"
              batchParam="ids"
              batchChunk="200"/>
</resultMap>

<select id="findUsersBatch" resultMap="UserBatchMap">
  SELECT
    u.id,
    u.name,
    u.id AS user_id
  FROM users u
  WHERE u.id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</select>

<select id="findPostsByUserIds" resultMap="PostBatchMap">
  SELECT id, user_id, title
  FROM posts
  WHERE user_id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</select>
```

Важно:

- Для batch target `resultMap` должен содержать key-колонку relation (`user_id` в примере).
- `batchParam` необязателен, если в batch-select ровно один параметр.
- Если `column` задан как composite map (`column="{a=col_a,b=col_b}"`) и параметров больше одного, для batch-режима обычно нужен `selectBatchId` (отдельный statement под batch).
- `lazy="true"` нельзя сочетать с `batch="true"`.

---

## 🏠 Ownership режимы

| Режим | Что означает |
| --- | --- |
| `reference` | Только ссылка, без каскадной записи |
| `owned` | Child часть агрегата owner, доступны каскады |
| `link` | Управление link-таблицей (`link/unlink/unlinkByOwner`) |

Пример `owned`-коллекции с batch-DML:

```xml
<collection property="posts"
            resultMap="PostMap"
            columnPrefix="post_"
            ownership="owned"
            orphanRemoval="true"
            insertBatch="insertPostsBatch"
            insertBatchParam="items"
            updateBatch="updatePostsBatch"
            deleteBatch="deletePostsBatch"
            deleteBatchParam="items"
            batchChunk="500"/>
```

Если нужен `deleteMode="detach"`, вместо `deleteBatch` используйте `detach`/`detachBatch`.

---

## ✅ Чек-лист валидной связи

- Для relation указывайте что-то одно: `resultMap` или `select`.
- При `select` обязателен `column` (или `column="{...}"`), а `columnPrefix` запрещён.
- `collectionClass` допустим только у `<collection>` и обязателен для lazy-collection.
- `fetchProfile="a,b,c"` позволяет включать/выключать relation на этапе генерации (передайте `--fetch-profile` в `codegen/diagnostics`).
- `orphanRemoval` работает только для `ownership="owned"` + `<collection>`.
- Для `ownership="link"` атрибут `link` обязателен.

---

## 🔜 Что дальше

- [Маппинг отношений (Reference)](../reference/association-mapping.md)
- [Batch-select и N+1 (Reference)](../reference/batch-select.md)
- [Ленивая загрузка (Reference)](../reference/lazy-loading.md)
- [Unit of Work (Tutorial)](using-unit-of-work.md)
