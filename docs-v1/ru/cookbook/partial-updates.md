# ✏️ Частичные обновления

Обновление только изменённых полей: writeMap, markDirty, динамический `<set>`.

---

## 📋 Содержание

1. [Зачем нужны partial-updates](#-зачем-нужны-partial-updates)
2. [XML: динамический SET](#-xml-динамический-set)
3. [markDirty с явным списком полей](#-markdirty-с-явным-списком-полей)
4. [Auto-diff через snapshot](#-auto-diff-через-snapshot)
5. [writeMap с write-режимами](#-writemap-с-write-режимами)
6. [Полный пример](#-полный-пример)

---

## 🎯 Зачем нужны partial-updates

Обычный UPDATE обновляет все поля:

```sql
UPDATE users SET email = ?, name = ?, status = ?, bio = ? WHERE id = ?
```

Partial-update обновляет только изменённые:

```sql
UPDATE users SET name = ? WHERE id = ?
```

Это полезно когда:
- Нужно уменьшить объём передаваемых данных
- Другие процессы параллельно обновляют другие поля
- Используется optimistic locking

---

## 📝 XML: динамический SET

Ключ — использование `<set>` с проверками `fields.*`:

```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
    <if test="fields.name">name = #{user.name},</if>
    <if test="fields.status">status = #{user.status},</if>
    <if test="fields.bio">bio = #{user.bio},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

Когда UoW вызывает `updateGraph($entity, $fields)`, сгенерированный маппер
передаёт `fields` как ассоциативный массив `['fieldName' => true/false]`.

`<if test="fields.email">` проверяет: нужно ли обновлять это поле.

---

## 🎯 markDirty с явным списком полей

Самый простой способ — указать какие поля обновить:

```php
$user = $userMapper->getUser(1);
$user->name = 'Alice Updated';

$uow->markDirty($user, ['name']);
$uow->flush();
// SQL: UPDATE users SET name = ? WHERE id = ?
```

Несколько полей:

```php
$user->name = 'Alice Updated';
$user->email = 'alice.new@example.com';

$uow->markDirty($user, ['name', 'email']);
$uow->flush();
// SQL: UPDATE users SET name = ?, email = ? WHERE id = ?
```

> 💡 При явном указании полей update выполняется **всегда**, даже если значения не изменились.

---

## 📸 Auto-diff через snapshot

Archetype может сам определить изменённые поля, сравнивая текущее состояние со snapshot:

```php
// 1. Загружаем и делаем snapshot
$user = $userMapper->getUser(1);
$uow->snapshot($user);

// 2. Изменяем
$user->name = 'Alice Updated';

// 3. markDirty без полей — auto-diff
$uow->markDirty($user);
$uow->flush();
// Archetype сравнивает snapshot с текущим состоянием
// Обнаруживает: name изменилось
// SQL: UPDATE users SET name = ? WHERE id = ?
```

### Поведение auto-diff

| Ситуация | Результат |
|----------|-----------|
| Есть snapshot, нет изменений | UPDATE пропускается |
| Есть snapshot, есть изменения | Partial-update изменённых полей |
| Нет snapshot | Полный update (все поля) |
| Маппер не поддерживает partial | Полный update |

---

## 📋 writeMap с write-режимами

`<writeMap>` позволяет декларативно контролировать какие поля участвуют в каких операциях:

```xml
<writeMap id="UserWrite" type="App\User\User">
  <field property="id" column="id" write="never"/>
  <field property="email" column="email" write="both"/>
  <field property="name" column="name" write="both"/>
  <field property="createdAt" column="created_at" write="insert"/>
  <field property="updatedAt" column="updated_at" write="update"/>
</writeMap>

<insert id="insertUser" writeMap="UserWrite">
  INSERT INTO users (email, name, created_at)
  VALUES (#{user.email}, #{user.name}, #{user.createdAt})
</insert>

<update id="updateUser" writeMap="UserWrite">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
    <if test="fields.name">name = #{user.name},</if>
    <if test="fields.updatedAt">updated_at = #{user.updatedAt},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

| write | INSERT | UPDATE |
|-------|:---:|:---:|
| `both` | ✅ | ✅ |
| `insert` | ✅ | |
| `update` | | ✅ |
| `never` | | |

### Allowlist

Для partial-update allowlist берётся из writeMap:
- Поля с `write="update"` или `write="both"` — разрешены
- При `markDirty($user, ['createdAt'])` → ошибка (поле `write="insert"`)

---

## 🎯 Полный пример

### Сущность

```php
final class User
{
    public int $id;
    public string $email;
    public string $name;
    public string $status;
    public int $version = 0;
}
```

### XML

```xml
<resultMap id="UserMap" type="App\User\User"
           idStrategy="generated"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="name" column="name"/>
  <result property="status" column="status"/>
  <result property="version" column="version"/>
</resultMap>

<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
    <if test="fields.name">name = #{user.name},</if>
    <if test="fields.status">status = #{user.status},</if>
    version = #{user.version} + 1,
  </set>
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

### PHP

```php
$user = $userMapper->getUser(1);
$uow->snapshot($user);

$user->name = 'Alice Updated';

$uow->markDirty($user);
$uow->flush();
// SQL: UPDATE users SET name = ?, version = ? + 1
//      WHERE id = ? AND version = ?
```

> 💡 При `optimisticLock="true"` и `versionProperty`, поле версии автоматически
> добавляется в `fields` (даже если вы его не указали).

---

## 🔗 См. также

- [Unit of Work](../reference/unit-of-work.md) — snapshot, markDirty API
- [XML-маппинг (основы)](../reference/xml-mapping.md) — update оператор
- [Динамический SQL](../reference/dynamic-sql-reference.md) — if, set
- [Главная](../index.md) — навигация
