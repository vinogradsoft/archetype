# 🗑️ Мягкое удаление

В Archetype есть встроенная policy для soft-delete: фильтр `IS NULL` добавляется автоматически для `select`.

---

## 📋 Содержание

1. [Подход](#-подход)
2. [Встроенная policy (`deleted_at`)](#-встроенная-policy-deleted_at)
3. [Вариант с `is_deleted`](#-вариант-с-is_deleted)
4. [Восстановление и hard-delete](#-восстановление-и-hard-delete)
5. [Ограничения](#-ограничения)

---

## 🎯 Подход

Soft-delete делится на две части:

1. Политика чтения: скрывать удалённые записи по умолчанию.
2. DML-операции: помечать запись удалённой и уметь восстановить.

Для чтения используйте встроенные атрибуты:
- `softDeleteColumn` на уровне `<mapper>`
- `softDelete="true|false"` и `withDeletedParam` на уровне `<select>`

---

## 📅 Встроенная policy (`deleted_at`)

### Таблица

```sql
CREATE TABLE users (
    id         SERIAL PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    email      VARCHAR(200) NOT NULL,
    deleted_at TIMESTAMP DEFAULT NULL
);
```

### XML

```xml
<mapper namespace="App\User"
        softDeleteColumn="deleted_at">

  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="name" column="name"/>
    <result property="email" column="email"/>
    <result property="deletedAt" column="deleted_at"
            converter="App\Converter\DateTimeFromString"/>
  </resultMap>

  <!-- По умолчанию soft-delete policy активна -->
  <select id="findActiveUsers" resultMap="UserMap">
    SELECT id, name, email, deleted_at FROM users
  </select>

  <!-- Переключатель "включая удалённые" -->
  <select id="findUsers" resultMap="UserMap" withDeletedParam="withDeleted">
    SELECT id, name, email, deleted_at FROM users
  </select>

  <!-- Можно отключить policy для конкретного select -->
  <select id="findAllUsersRaw" resultMap="UserMap" softDelete="false">
    SELECT id, name, email, deleted_at FROM users
  </select>

  <update id="softDeleteUser">
    UPDATE users SET deleted_at = NOW() WHERE id = #{id}
  </update>

  <update id="restoreUser">
    UPDATE users SET deleted_at = NULL WHERE id = #{id}
  </update>
</mapper>
```

### Использование

```php
$active = $mapper->findActiveUsers();                // deleted_at IS NULL
$all = $mapper->findUsers(withDeleted: true);        // фильтр не добавляется
$raw = $mapper->findAllUsersRaw();                   // фильтр отключён в XML
```

---

## ✅ Вариант с `is_deleted`

Для флага `is_deleted` используйте `globalFilter` (а не `softDeleteColumn`):

```xml
<mapper namespace="App\User"
        globalFilter="is_deleted = FALSE">
  <select id="findActiveUsers" resultMap="UserMap">
    SELECT id, name, email, is_deleted FROM users
  </select>
</mapper>
```

Для DML логика остаётся такой же:

```xml
<update id="softDeleteUser">
  UPDATE users SET is_deleted = TRUE WHERE id = #{id}
</update>

<update id="restoreUser">
  UPDATE users SET is_deleted = FALSE WHERE id = #{id}
</update>
```

---

## 🔄 Восстановление и hard-delete

```xml
<update id="restoreUser">
  UPDATE users SET deleted_at = NULL WHERE id = #{id}
</update>

<delete id="hardDeleteUser">
  DELETE FROM users WHERE id = #{id}
</delete>
```

---

## ⚠️ Ограничения

- `withDeletedParam` требует активной soft-delete policy на select.
- `withDeletedParam` должен ссылаться на bool-параметр метода.
- `softDeleteColumn` используется как `<column> IS NULL`, поэтому обычно это `deleted_at`-колонка.
- Для top-level `UNION/INTERSECT/EXCEPT` policy-фильтры не добавляются автоматически; фильтруйте каждую ветку вручную.

---

## 🔗 См. также

- [XML-маппинг (основы)](../reference/xml-mapping.md) — атрибуты mapper/select
- [XML-маппинг — полная спецификация](../reference/xml-mapping-reference.md) — все ограничения
- [Главная](../index.md) — навигация
