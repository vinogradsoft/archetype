# 🔗 Маппинг отношений

Полный справочник по `<association>` и `<collection>`: JOIN, вложенные запросы, ownership, batch-select, lazy-загрузка.

---

## 📋 Содержание

1. [association — One-to-One / Many-to-One](#-association--one-to-one--many-to-one)
2. [collection — One-to-Many](#-collection--one-to-many)
3. [columnPrefix](#-columnprefix)
4. [Вложенные запросы (select)](#-вложенные-запросы-select)
5. [Batch-select и N+1](#-batch-select-и-n1)
6. [Ownership](#-ownership)
7. [orphanRemoval](#-orphanremoval)
8. [backref](#-backref)
9. [collectionClass](#-collectionclass)
10. [Lazy-загрузка](#-lazy-загрузка)
11. [Таблица атрибутов](#-таблица-атрибутов)

---

## 🔹 association — One-to-One / Many-to-One

Связь «один к одному» или «многие к одному» через JOIN:

```xml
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
    u.id, u.name,
    p.id  AS profile_id,
    p.bio AS profile_bio
  FROM users u
  LEFT JOIN profiles p ON p.user_id = u.id
  WHERE u.id = #{id}
</select>
```

**Поведение:**
- Если все колонки целевого resultMap равны `NULL` → association = `null`
- Если хотя бы одна колонка не `NULL`, но все `<id>` равны `NULL` → association = `null`
- Иначе создаётся объект

---

## 🔸 collection — One-to-Many

Связь «один ко многим» через JOIN:

```xml
<resultMap id="PostMap" type="App\Post\Post">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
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
    u.id, u.name,
    p.id    AS post_id,
    p.title AS post_title
  FROM users u
  LEFT JOIN posts p ON p.user_id = u.id
  WHERE u.id = #{id}
  ORDER BY p.id
</select>
```

**Поведение:**
- Строки группируются по `<id>` родителя
- Дедупликация детей по `<id>` целевого resultMap
- Если дочерних строк нет → пустой массив `[]`
- Для `<collection>` у целевого resultMap обязателен хотя бы один `<id>`

---

## 🏷️ columnPrefix

Префикс добавляется ко всем колонкам целевого resultMap:

```xml
<association property="author"
             resultMap="UserMap"
             columnPrefix="author_"/>
```

Если `UserMap` содержит `<id property="id" column="id"/>`,
то в SQL нужен алиас: `u.id AS author_id`.

### Вложенные префиксы

При вложенных связях префиксы конкатенируются:

```xml
<resultMap id="OrderMap" type="App\Order">
  <id property="id" column="id"/>
  <association property="customer" resultMap="CustomerMap" columnPrefix="cust_"/>
</resultMap>

<resultMap id="CustomerMap" type="App\Customer">
  <id property="id" column="id"/>
  <association property="address" resultMap="AddressMap" columnPrefix="addr_"/>
</resultMap>
```

Итоговый префикс для Address: `cust_addr_` → SQL: `a.city AS cust_addr_city`.

> ⚠️ В одном resultMap `columnPrefix` не должен повторяться у разных связей.

---

## 🔄 Вложенные запросы (select)

Загрузка связи отдельным SELECT вместо JOIN:

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <association property="profile"
               select="getProfileByUserId"
               column="id"/>
</resultMap>

<select id="getProfileByUserId" resultMap="ProfileMap">
  SELECT id, bio FROM profiles WHERE user_id = #{userId}
</select>
```

### Карта колонок

Если вложенный select принимает несколько параметров:

```xml
<association property="setting"
             select="getUserSetting"
             column="{userId=id, key=setting_key}"/>

<select id="getUserSetting" resultMap="SettingMap">
  SELECT * FROM settings WHERE user_id = #{userId} AND key = #{key}
</select>
```

### Правила вложенных запросов

| Правило | Описание |
|---------|----------|
| `resultMap` и `select` взаимоисключающие | Нельзя указать оба |
| `columnPrefix` запрещён с `select` | Префикс не применяется |
| Без карты column | select должен иметь ровно один параметр |
| С картой column | Число пар = числу параметров select |
| `NULL` значение column | association = `null`, collection = `[]` |

---

## ⚡ Batch-select и N+1

### Проблема N+1

При загрузке списка из 100 пользователей с вложенным select для профиля
выполняется 1 + 100 = 101 запрос.

### Решение: batch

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

**Как работает:**
1. Собираются все ключи (`user_id`) из родительских строк
2. Выполняется один batch-запрос (или несколько чанков)
3. Результаты распределяются по родителям

### Атрибуты batch

| Атрибут | Описание |
|---------|----------|
| `batch="true"` | Включить batch-режим |
| `selectBatchId` | ID отдельного `<select>` для batch (если отличается от основного) |
| `batchParam` | Имя параметра-коллекции в batch-select |
| `batchChunk` | Размер чанка (по умолчанию все ключи одним запросом) |

### Правила batch

- Batch-select обязан иметь ровно один параметр-коллекцию
- Batch-select должен возвращать `array`/`iterable` и иметь `resultMap`
- resultMap batch-select должен содержать колонки из `column`
- `batch="true"` несовместим с `lazy="true"`

---

## 🏠 Ownership

### ownership="reference" (по умолчанию)

Внешняя ссылка без каскадов. Archetype только читает и присваивает ключи:

```xml
<association property="author"
             resultMap="UserMap"
             columnPrefix="author_"
             ownership="reference"/>
```

### ownership="owned" — часть агрегата

Каскадные insert/update/delete:

```xml
<association property="profile"
             resultMap="ProfileMap"
             columnPrefix="profile_"
             ownership="owned"
             insertOrder="after"/>

<collection property="comments"
            resultMap="CommentMap"
            columnPrefix="comment_"
            ownership="owned"
            deleteMode="cascade"
            orphanRemoval="true"/>
```

| Атрибут | Значения | Описание |
|---------|----------|----------|
| `insertOrder` | `before\|after` | Порядок вставки относительно родителя (по умолчанию `after`) |
| `deleteMode` | `cascade\|detach` | Удалять детей или разрывать связь (по умолчанию `cascade`) |
| `detach` | ID statement | Оператор для разрыва связи при `deleteMode="detach"` |
| `orphanRemoval` | `true\|false` | Явное удаление сирот (только для collection) |

### ownership="link" — через link-таблицу

Many-to-Many через промежуточную таблицу:

```xml
<collection property="tags"
            resultMap="TagMap"
            columnPrefix="tag_"
            ownership="link"
            link="linkPostTag"
            unlink="unlinkPostTag"
            unlinkByOwner="unlinkAllPostTags"/>

<insert id="linkPostTag">
  INSERT INTO post_tags (post_id, tag_id) VALUES (#{post.id}, #{tag.id})
</insert>

<delete id="unlinkPostTag">
  DELETE FROM post_tags WHERE post_id = #{post.id} AND tag_id = #{tag.id}
</delete>

<delete id="unlinkAllPostTags">
  DELETE FROM post_tags WHERE post_id = #{post.id}
</delete>
```

| Атрибут | Описание |
|---------|----------|
| `link` | ID `<insert>` для создания связи (обязателен) |
| `unlink` | ID statement для удаления связи owner+child |
| `unlinkByOwner` | ID statement для удаления всех связей по owner |

**Поведение при updateGraph:**
- Если есть `unlinkByOwner` → вызывается один раз, затем `link` для всех
- Иначе → только `link` (additive)

**Поведение при deleteGraph:**
- Если есть `unlinkByOwner` → вызывается один раз
- Иначе → `unlink` для каждого загруженного элемента

---

## 🧹 orphanRemoval

Явное удаление элементов из owned-коллекции:

```xml
<collection property="projects"
            resultMap="ProjectMap"
            columnPrefix="project_"
            ownership="owned"
            orphanRemoval="true"
            orphanRemovalByOwner="deleteAllUserProjects"/>

<delete id="deleteAllUserProjects">
  DELETE FROM projects WHERE user_id = #{user.id}
</delete>
```

| Атрибут | Описание |
|---------|----------|
| `orphanRemoval="true"` | Включить удаление сирот |
| `orphanRemovalByOwner` | ID statement для удаления всех детей по owner |

Использование через UoW:

```php
// Удалить конкретные элементы
$uow->removeOrphans($user, 'projects', [$project1, $project2]);

// Удалить все элементы по владельцу
$uow->removeOrphansByOwner($user, 'projects');
```

---

## 🔙 backref

Обратная ссылка — запись родителя в дочерний объект после загрузки:

```xml
<collection property="comments"
            resultMap="CommentMap"
            columnPrefix="comment_"
            backref="post"/>
```

После гидрации: `$comment->post === $parentPost` (ссылка на тот же объект).

Присваивание через `assign` стратегию (`setter` → `setPost()`, `reflection` → bound closure).

---

## 📦 collectionClass

Обёртка массива в кастомный класс коллекции:

```xml
<collection property="tags"
            resultMap="TagMap"
            columnPrefix="tag_"
            collectionClass="App\Util\ArrayList"/>
```

Класс коллекции должен принимать массив в конструкторе:

```php
final class ArrayList
{
    public function __construct(private array $items = []) {}
    public function toArray(): array { return $this->items; }
    // ...
}
```

> 💡 `collectionClass` обязателен для `lazy`-коллекций.

---

## 💤 Lazy-загрузка

Отложенная загрузка через вложенный select:

```xml
<association property="profile"
             select="getProfileByUserId"
             column="id"
             lazy="true"/>

<collection property="posts"
            select="getPostsByUserId"
            column="id"
            lazy="true"
            collectionClass="App\Util\ArrayList"/>
```

**Как работает:**
- Генерируется класс `{Property}Lazy`, наследующийся от целевого класса
- Объект создаётся без вызова конструктора
- При первом обращении к методам выполняется SELECT

### Ограничения lazy

| Ограничение | Описание |
|-------------|----------|
| Требует `select` | Без вложенного запроса lazy невозможен |
| Несовместим с `batch` | `batch="true"` и `lazy="true"` нельзя вместе |
| Целевой класс расширяемый | Не `final` (нужно наследование для Lazy-обёртки) |
| Коллекция требует `collectionClass` | Массив нельзя сделать lazy |
| Целевой resultMap без связей | resultMap в select не должен содержать association/collection |

---

## 📊 Таблица атрибутов

### association

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `property` | ✅ | Имя свойства |
| `resultMap` | | ID целевого resultMap (или `select`) |
| `columnPrefix` | | Префикс колонок (только с `resultMap`) |
| `select` | | ID `<select>` для вложенного запроса |
| `column` | при select | Колонка или карта `{param=column}` |
| `batch` | | `true\|false` (только с `select`) |
| `selectBatchId` | | ID batch-select (только с `batch`) |
| `batchParam` | | Имя параметра batch-select |
| `batchChunk` | | Размер чанка |
| `ownership` | | `owned\|reference\|link` (по умолчанию `reference`) |
| `insertOrder` | | `before\|after` (только `owned`) |
| `deleteMode` | | `cascade\|detach` (только `owned`) |
| `detach` | | ID statement (только `deleteMode="detach"`) |
| `backref` | | Имя свойства для обратной ссылки |
| `lazy` | | `true\|false` (только с `select`) |
| `fetchProfile` | | Профиль выборки (compile-time) |

### collection (все атрибуты association +)

| Атрибут | Описание |
|---------|----------|
| `collectionClass` | Класс-обёртка для массива |
| `orphanRemoval` | `true\|false` (только `owned`) |
| `orphanRemovalByOwner` | ID statement для удаления всех сирот по owner |
| `insertBatch` / `insertBatchParam` | Batch-insert для owned-коллекции |
| `updateBatch` / `updateBatchParam` | Batch-update для owned-коллекции |
| `deleteBatch` / `deleteBatchParam` | Batch-delete для owned-коллекции |
| `link` | ID `<insert>` (обязателен при `ownership="link"`) |
| `unlink` | ID statement для удаления связи owner+child |
| `unlinkByOwner` | ID statement для удаления всех связей по owner |

---

## 🔗 См. также

- [Работа с отношениями (Tutorial)](../tutorials/working-with-relations.md) — пошаговое руководство
- [XML-маппинг (основы)](xml-mapping.md) — структура маппера
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md) — все атрибуты
- [Unit of Work](unit-of-work.md) — каскадные операции, removeOrphans
- [Главная](../index.md) — навигация
