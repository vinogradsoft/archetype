# 🔀 Динамический SQL

Пошаговый туториал: как строить гибкие SQL-запросы с помощью условий, циклов и подстановок.

---

## 📋 Содержание

1. [Зачем нужен динамический SQL](#-зачем-нужен-динамический-sql)
2. [if — условные блоки](#-if--условные-блоки)
3. [choose/when/otherwise — ветвление](#-choosewhenotherwise--ветвление)
4. [where — автоматический WHERE](#-where--автоматический-where)
5. [set — автоматический SET](#-set--автоматический-set)
6. [foreach — циклы для IN](#-foreach--циклы-для-in)
7. [bind — промежуточные переменные](#-bind--промежуточные-переменные)
8. [Практический пример: поиск с фильтрами](#-практический-пример-поиск-с-фильтрами)

---

## 🎯 Зачем нужен динамический SQL

Статический SQL работает для простых запросов. Но на практике нужны:
- Фильтры по выбору пользователя
- Разная сортировка
- Операции с массивами (IN-списки)
- Условная логика обновления

Archetype решает это через XML-элементы динамического SQL.

---

## 🔀 if — условные блоки

Добавляет блок SQL **только если** условие истинно:

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, name, email, status FROM users
  WHERE 1 = 1
  <if test="name != null">
    AND name LIKE #{name}
  </if>
  <if test="status != null">
    AND status = #{status}
  </if>
</select>
```

Если вызвать `findUsers(name: null, status: 'active')`:
```sql
SELECT id, name, email, status FROM users WHERE 1 = 1 AND status = ?
```

Если вызвать `findUsers(name: '%Alice%', status: null)`:
```sql
SELECT id, name, email, status FROM users WHERE 1 = 1 AND name LIKE ?
```

> 💡 `WHERE 1 = 1` — распространённый приём, чтобы избежать проблем с `AND`. Но есть решение лучше — `<where>`.

---

## 🔄 choose/when/otherwise — ветвление

Аналог `switch/case` — выбирается **первый** подходящий блок:

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, name, email FROM users
  <where>
    <choose>
      <when test="id != null">
        id = #{id}
      </when>
      <when test="email != null">
        email = #{email}
      </when>
      <otherwise>
        status = 'active'
      </otherwise>
    </choose>
  </where>
</select>
```

| id | email | Результат |
|----|-------|-----------|
| `42` | любое | `WHERE id = ?` |
| `null` | `alice@x.com` | `WHERE email = ?` |
| `null` | `null` | `WHERE status = 'active'` |

---

## 📎 where — автоматический WHERE

`<where>` добавляет `WHERE` **только если** внутри есть содержимое, и убирает лишние `AND`/`OR` в начале:

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, name, email FROM users
  <where>
    <if test="name != null">
      AND name LIKE #{name}
    </if>
    <if test="status != null">
      AND status = #{status}
    </if>
  </where>
</select>
```

Если оба `null` → `SELECT id, name, email FROM users` (без WHERE).

Если `status = 'active'` → `WHERE status = ?` (без лишнего `AND`).

---

## ✏️ set — автоматический SET

`<set>` добавляет `SET` и убирает лишние запятые:

```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="name != null">name = #{name},</if>
    <if test="email != null">email = #{email},</if>
    <if test="status != null">status = #{status},</if>
  </set>
  WHERE id = #{id}
</update>
```

Если обновляем только `name`:
```sql
UPDATE users SET name = ? WHERE id = ?
```

---

## 🔁 foreach — циклы для IN

Для IN-списков и пакетных операций:

```xml
<select id="findByIds" resultMap="UserMap">
  SELECT id, name FROM users
  WHERE id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</select>
```

При `ids = [1, 2, 3]`:
```sql
SELECT id, name FROM users WHERE id IN (?, ?, ?)
```

### Атрибуты foreach

| Атрибут | Описание |
|---------|----------|
| `collection` | Имя параметра-коллекции |
| `item` | Имя переменной для элемента |
| `index` | Имя переменной для индекса (опционально) |
| `open` | Текст перед списком |
| `close` | Текст после списка |
| `separator` | Разделитель между элементами |

### Batch INSERT

```xml
<insert id="insertUsers">
  INSERT INTO users (name, email) VALUES
  <foreach collection="users" item="user" separator=",">
    (#{user.name}, #{user.email})
  </foreach>
</insert>
```

---

## 📌 bind — промежуточные переменные

`<bind>` создаёт переменную из выражения:

```xml
<select id="findByName" resultMap="UserMap">
  <bind name="pattern" value="'%' + name + '%'"/>
  SELECT id, name FROM users
  WHERE name LIKE #{pattern}
</select>
```

Входящий `name = "Alice"` → `pattern = "%Alice%"`.

---

## 🎯 Практический пример: поиск с фильтрами

### Сущность

```php
class User
{
    public int $id;
    public string $name;
    public string $email;
    public string $status;
    public \DateTimeImmutable $createdAt;
}
```

### XML-маппер

```xml
<select id="searchUsers" resultMap="UserMap">
  <bind name="namePattern" value="'%' + name + '%'"/>
  SELECT id, name, email, status, created_at FROM users
  <where>
    <if test="name != null">
      AND name LIKE #{namePattern}
    </if>
    <if test="status != null">
      AND status = #{status}
    </if>
    <if test="statuses != null">
      AND status IN
      <foreach collection="statuses" item="s" open="(" close=")" separator=",">
        #{s}
      </foreach>
    </if>
    <if test="createdAfter != null">
      AND created_at >= #{createdAfter}
    </if>
  </where>
  <choose>
    <when test="sortBy == 'name'">
      ORDER BY name
    </when>
    <when test="sortBy == 'date'">
      ORDER BY created_at DESC
    </when>
    <otherwise>
      ORDER BY id
    </otherwise>
  </choose>
</select>
```

### Интерфейс

```php
interface UserRepository
{
    /** @return User[] */
    public function searchUsers(
        ?string $name = null,
        ?string $status = null,
        ?array $statuses = null,
        ?string $createdAfter = null,
        string $sortBy = 'id',
    ): array;
}
```

### Использование

```php
// Все активные пользователи, отсортированные по имени
$users = $mapper->searchUsers(status: 'active', sortBy: 'name');

// Поиск по имени среди нескольких статусов
$users = $mapper->searchUsers(
    name: 'Alice',
    statuses: ['active', 'pending'],
    sortBy: 'date',
);

// Без фильтров
$users = $mapper->searchUsers();
// SQL: SELECT ... FROM users ORDER BY id
```

---

## 🔗 См. также

- [Динамический SQL (справочник)](../reference/dynamic-sql-reference.md) — полная спецификация
- [XML-маппинг](../reference/xml-mapping.md) — структура маппера
- [Главная](../index.md) — навигация
