# 🔗 Работа с отношениями

Как описывать связи между сущностями: One-to-One, One-to-Many и Many-to-Many.

---

## 📋 Содержание

1. [Обзор](#-обзор)
2. [Подготовка](#-подготовка)
3. [One-to-One (association)](#-one-to-one-association)
4. [One-to-Many (collection)](#-one-to-many-collection)
5. [Many-to-Many (link)](#-many-to-many-link)
6. [Вложенные запросы (select)](#-вложенные-запросы-select)
7. [Ownership — управление жизненным циклом](#-ownership--управление-жизненным-циклом)
8. [Что дальше?](#-что-дальше)

---

## 🎯 Обзор

Archetype поддерживает два основных способа загрузки связей:

| Способ | Элемент | Когда использовать |
|--------|---------|-------------------|
| **JOIN** | `resultMap` + `columnPrefix` | Данные приходят одним запросом |
| **Вложенный SELECT** | `select` + `column` | Отдельный запрос для связи |

И три типа связей:

| Тип | XML-элемент | Пример |
|-----|-------------|--------|
| One-to-One / Many-to-One | `<association>` | User → Profile |
| One-to-Many | `<collection>` | User → Posts |
| Many-to-Many | `<collection ownership="link">` | User → Tags через link-таблицу |

---

## 🗄️ Подготовка

### Таблицы

```sql
CREATE TABLE users (
    id    SERIAL PRIMARY KEY,
    name  VARCHAR(255) NOT NULL
);

CREATE TABLE profiles (
    id      SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id),
    bio     TEXT
);

CREATE TABLE posts (
    id      SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id),
    title   VARCHAR(255) NOT NULL,
    body    TEXT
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
    public array $posts = [];
}

final class Profile
{
    public int $id;
    public string $bio;
}

final class Post
{
    public int $id;
    public string $title;
    public string $body;
    public array $tags = [];
}

final class Tag
{
    public int $id;
    public string $name;
}
```

---

## 🔹 One-to-One (association)

### Через JOIN

```xml
<mapper namespace="App\User" interface="App\User\Repository">

  <resultMap id="ProfileMap" type="App\User\Profile">
    <id property="id" column="id"/>
    <result property="bio" column="bio"/>
  </resultMap>

  <resultMap id="UserMap" type="App\User\User">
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
      p.id    AS profile_id,
      p.bio   AS profile_bio
    FROM users u
    LEFT JOIN profiles p ON p.user_id = u.id
    WHERE u.id = #{id}
  </select>

</mapper>
```

**Ключевые моменты:**
- `columnPrefix="profile_"` — все колонки ProfileMap будут искаться с префиксом `profile_`
- Если все колонки Profile равны `NULL`, association будет `null`
- SQL-алиасы должны совпадать: `p.id AS profile_id` (prefix + column)

### Использование

```php
$userMapper = UserRegistry::create($clients);
$user = $userMapper->getUserWithProfile(1);

echo $user->name;           // "Alice"
echo $user->profile->bio;   // "PHP developer"
```

---

## 🔸 One-to-Many (collection)

### Через JOIN

```xml
<resultMap id="PostMap" type="App\Post\Post">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <result property="body" column="body"/>
</resultMap>

<resultMap id="UserWithPostsMap" type="App\User\User">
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
    p.id    AS post_id,
    p.title AS post_title,
    p.body  AS post_body
  FROM users u
  LEFT JOIN posts p ON p.user_id = u.id
  WHERE u.id = #{id}
  ORDER BY p.id
</select>
```

**Ключевые моменты:**
- `<collection>` группирует строки по `<id>` родителя
- Дедупликация детей происходит по `<id>` целевого resultMap
- Если дочерних строк нет, collection будет пустым массивом `[]`

### Использование

```php
$user = $userMapper->getUserWithPosts(1);

foreach ($user->posts as $post) {
    echo "{$post->title}: {$post->body}\n";
}
```

---

## 🔷 Many-to-Many (link)

### Через JOIN с link-таблицей

```xml
<resultMap id="TagMap" type="App\Post\Tag">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
</resultMap>

<resultMap id="PostWithTagsMap" type="App\Post\Post">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <collection property="tags"
              resultMap="TagMap"
              columnPrefix="tag_"/>
</resultMap>

<select id="getPostWithTags" resultMap="PostWithTagsMap">
  SELECT
    p.id,
    p.title,
    t.id   AS tag_id,
    t.name AS tag_name
  FROM posts p
  LEFT JOIN post_tags pt ON pt.post_id = p.id
  LEFT JOIN tags t ON t.id = pt.tag_id
  WHERE p.id = #{id}
</select>
```

### С ownership="link" (для записи через UoW)

```xml
<resultMap id="PostMap" type="App\Post\Post"
           insert="insertPost" update="updatePost" delete="deletePost">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <collection property="tags"
              resultMap="TagMap"
              columnPrefix="tag_"
              ownership="link"
              link="linkPostTag"
              unlinkByOwner="unlinkPostTags"/>
</resultMap>

<insert id="linkPostTag">
  INSERT INTO post_tags (post_id, tag_id) VALUES (#{post.id}, #{tag.id})
</insert>

<delete id="unlinkPostTags">
  DELETE FROM post_tags WHERE post_id = #{post.id}
</delete>
```

> 💡 `ownership="link"` — Archetype управляет link-таблицей, но не удаляет сами теги.

---

## 🔄 Вложенные запросы (select)

Вместо JOIN можно загружать связи отдельным запросом:

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <collection property="posts"
              select="getPostsByUserId"
              column="id"/>
</resultMap>

<select id="getPostsByUserId" resultMap="PostMap">
  SELECT id, title, body
  FROM posts
  WHERE user_id = #{userId}
</select>
```

### Batch-select (решение N+1)

При загрузке списка пользователей вложенный select вызывается для каждого — это N+1 проблема.
Решение — batch:

```xml
<collection property="posts"
            select="getPostsByUserIds"
            column="id"
            batch="true"
            batchChunk="200"/>

<select id="getPostsByUserIds" resultMap="PostMap">
  SELECT id, title, body, user_id
  FROM posts
  WHERE user_id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</select>
```

> 💡 `batch="true"` собирает все ключи и выполняет один запрос вместо N.
> `batchChunk="200"` разбивает на группы по 200 ключей.

### Когда использовать JOIN vs SELECT

| Критерий | JOIN | Вложенный SELECT |
|----------|------|------------------|
| Один родитель | ✅ Оптимально | Работает |
| Список родителей | Может быть много дублей | ✅ batch-select |
| Большие связи | Взрыв строк | ✅ Отдельная загрузка |
| Минимум запросов | ✅ Один запрос | N+1 без batch |

---

## 🏠 Ownership — управление жизненным циклом

### ownership="owned" — часть агрегата

Owned-связи каскадно вставляются, обновляются и удаляются:

```xml
<resultMap id="UserMap" type="App\User\User"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <association property="profile"
               resultMap="ProfileMap"
               columnPrefix="profile_"
               ownership="owned"
               insertOrder="after"/>
</resultMap>
```

| Атрибут | Описание |
|---------|----------|
| `ownership="owned"` | Дочерняя сущность — часть агрегата |
| `insertOrder="before"` | Вставлять child до parent |
| `insertOrder="after"` | Вставлять child после parent (по умолчанию) |
| `deleteMode="cascade"` | Удалять детей при удалении parent (по умолчанию) |
| `deleteMode="detach"` | Разорвать связь, не удалять детей |
| `orphanRemoval="true"` | Явное удаление сирот (только для collection) |

### ownership="reference" — внешняя ссылка

Без каскадов. Archetype только читает и присваивает ключи:

```xml
<association property="author"
             resultMap="UserMap"
             columnPrefix="author_"
             ownership="reference"/>
```

### ownership="link" — связь через таблицу

Archetype управляет link-таблицей, но не дочерними сущностями:

```xml
<collection property="tags"
            resultMap="TagMap"
            columnPrefix="tag_"
            ownership="link"
            link="linkPostTag"
            unlink="unlinkPostTag"
            unlinkByOwner="unlinkAllPostTags"/>
```

---

## 🔜 Что дальше?

| Тема | Описание |
|------|----------|
| [Unit of Work (Tutorial)](using-unit-of-work.md) | Каскадные операции с owned-связями |
| [Маппинг отношений (Reference)](../reference/association-mapping.md) | Все атрибуты association/collection |
| [Batch-select](../reference/batch-select.md) | Решение N+1 проблемы |
| [XML-маппинг](../reference/xml-mapping.md) | Основы маппинга |

---

## 🔗 См. также

- [Быстрый старт](getting-started.md) — установка и первый маппер
- [Первое CRUD-приложение](first-crud.md) — базовые операции
- [Главная](../index.md) — навигация по документации
