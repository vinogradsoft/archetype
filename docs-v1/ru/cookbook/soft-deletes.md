# 🗑️ Мягкое удаление

Паттерн soft-delete через `deleted_at` / `is_deleted` с динамическим SQL.

---

## 📋 Содержание

1. [Подход](#-подход)
2. [Через deleted_at](#-через-deleted_at)
3. [Через is_deleted](#-через-is_deleted)
4. [Восстановление](#-восстановление)

---

## 🎯 Подход

Мягкое удаление — вместо `DELETE` ставим метку, что запись удалена. Archetype не имеет встроенной поддержки soft-delete, но это легко реализуется через динамический SQL.

---

## 📅 Через deleted_at

### Таблица

```sql
CREATE TABLE users (
    id         SERIAL PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    email      VARCHAR(200) NOT NULL,
    deleted_at TIMESTAMP DEFAULT NULL
);
```

### Сущность

```php
class User
{
    public int $id;
    public string $name;
    public string $email;
    public ?\DateTimeImmutable $deletedAt = null;

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }
}
```

### XML

```xml
<resultMap id="UserMap" type="App\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <result property="email" column="email"/>
  <result property="deletedAt" column="deleted_at"
          converter="App\Converter\DateTimeFromString"/>
</resultMap>

<!-- Выборка только активных -->
<select id="getActiveUsers" resultMap="UserMap">
  SELECT id, name, email, deleted_at FROM users
  WHERE deleted_at IS NULL
</select>

<!-- Выборка всех (включая удалённых) -->
<select id="getAllUsers" resultMap="UserMap">
  SELECT id, name, email, deleted_at FROM users
</select>

<!-- Мягкое удаление -->
<update id="softDeleteUser">
  UPDATE users SET deleted_at = NOW() WHERE id = #{id}
</update>

<!-- Восстановление -->
<update id="restoreUser">
  UPDATE users SET deleted_at = NULL WHERE id = #{id}
</update>

<!-- Физическое удаление (при необходимости) -->
<delete id="hardDeleteUser">
  DELETE FROM users WHERE id = #{id}
</delete>
```

### Использование

```php
// Все активные
$users = $mapper->getActiveUsers();

// Мягкое удаление
$mapper->softDeleteUser(id: $user->id);

// Восстановление
$mapper->restoreUser(id: $user->id);
```

---

## ✅ Через is_deleted

Если не нужна дата удаления:

```sql
ALTER TABLE users ADD COLUMN is_deleted BOOLEAN NOT NULL DEFAULT FALSE;
```

```xml
<select id="getActiveUsers" resultMap="UserMap">
  SELECT id, name, email FROM users
  WHERE is_deleted = FALSE
</select>

<update id="softDeleteUser">
  UPDATE users SET is_deleted = TRUE WHERE id = #{id}
</update>

<update id="restoreUser">
  UPDATE users SET is_deleted = FALSE WHERE id = #{id}
</update>
```

---

## 🔄 Восстановление

Оба подхода поддерживают восстановление — просто сбрасываем метку:

```php
// Найти удалённого
$users = $mapper->getAllUsers(); // включая удалённых
$deleted = array_filter($users, fn(User $u) => $u->isDeleted());

// Восстановить
foreach ($deleted as $user) {
    $mapper->restoreUser(id: $user->id);
}
```

---

## 🔗 См. также

- [Динамический SQL](../reference/dynamic-sql-reference.md) — if, where
- [Кастомные конвертеры](custom-converters.md) — DateTimeFromString
- [Главная](../index.md) — навигация
