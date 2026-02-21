# ✏️ Частичные обновления

Практика обновления только нужных полей через `markDirty`, `snapshot`, динамический `<set>` и `writeMap`.

---

## 📋 Содержание

1. [Когда partial-update действительно работает](#-когда-partial-update-действительно-работает)
2. [Минимальный XML-шаблон](#-минимальный-xml-шаблон)
3. [`markDirty` с явным списком полей](#-markdirty-с-явным-списком-полей)
4. [Auto-diff через `snapshot`](#-auto-diff-через-snapshot)
5. [`writeMap` и update-allowlist](#-writemap-и-update-allowlist)
6. [Optimistic lock и `versionProperty`](#-optimistic-lock-и-versionproperty)
7. [Embeddable-поля в `fields`](#-embeddable-поля-в-fields)
8. [Типовые ошибки и как их избежать](#-типовые-ошибки-и-как-их-избежать)

---

## 🎯 Когда partial-update действительно работает

Обычно UPDATE обновляет все разрешённые поля. Partial-update нужен, когда вы хотите точно контролировать этот набор.

Базовые условия:

- В `resultMap` есть `update="..."` statement.
- В SQL update есть динамический `<set>` с проверками `fields.*`.
- Для write-path используется `markDirty($entity, [...])` или `markDirty($entity)` + `snapshot`.
- Для explicit partial (`markDirty(..., [...])`) mapper должен поддерживать field-update (`supportsFieldUpdate=true`).

Что делает UoW:

- `markDirty($entity, ['name'])`:
  - регистрирует explicit partial-update;
  - валидирует поля по allowlist (`updateFieldsAllowlist`);
  - если mapper не поддерживает field-update, ошибка на `flush()`.
- `markDirty($entity)`:
  - при наличии snapshot делает diff и обновляет только изменённые поля;
  - если diff пустой, UPDATE пропускается;
  - без snapshot делает обычный update-path (`fields = null`).

---

## 📝 Минимальный XML-шаблон

На базе рабочего fixture (`tests/fixtures/xml/examples/partial-update.xml`):

```xml
<resultMap id="UserMap" type="App\User\User" update="updateUser">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="name" column="name"/>
</resultMap>

<update id="updateUser">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
    <if test="fields.name">name = #{user.name},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

`fields.*` здесь ключевая часть: без неё partial-путь не будет работать как ожидается.

---

## 🎯 `markDirty` с явным списком полей

```php
$user = $userMapper->getUser(1);
$user->name = 'Alice Updated';

$uow->markDirty($user, ['name']);
$uow->flush();
// UPDATE users SET name = ? WHERE id = ?
```

Допустимые форматы:

- список: `['name', 'email']`
- map: `['name' => true, 'email' => true]`

Нюанс:

- explicit-режим не сравнивает со snapshot, update будет выполнен, даже если значение фактически не изменилось.

---

## 📸 Auto-diff через `snapshot`

```php
$user = $userMapper->getUser(1);
$uow->snapshot($user);

$user->name = 'Alice Updated';

$uow->markDirty($user);
$uow->flush();
```

Поведение:

- Есть snapshot + изменения: уйдёт partial-update по diff.
- Есть snapshot + нет изменений: update не будет.
- Нет snapshot: `markDirty($entity)` пойдёт в обычный update-path (без вычисленного полями diff).
- Если mapper не поддерживает field-update, `markDirty($entity)` всё равно может пройти, но update вызовется без `fields` (обычный update-path).

---

## 📋 `writeMap` и update-allowlist

`writeMap` задаёт, какие поля вообще допустимы для update.

```xml
<writeMap id="UserWrite" type="App\User\User">
  <field property="id" column="id" write="never"/>
  <field property="name" column="name" write="update"/>
  <field property="status" column="status" write="insert"/>
  <field property="email" column="email" write="both"/>
</writeMap>

<update id="updateUser" writeMap="UserWrite" writeParam="user">
  UPDATE users
  <set>
    <if test="fields.name">name = #{user.name},</if>
    <if test="fields.email">email = #{user.email},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

Для `markDirty($user, [...])` allowlist строится из `write="update|both"` (или из non-id полей `resultMap`, если `writeMap` нет).

Пример ошибки:

- `markDirty($user, ['status'])` при `write="insert"` -> `RuntimeException` (unknown update field).

---

## 🔒 Optimistic lock и `versionProperty`

```xml
<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  <set>
    <if test="fields.name">name = #{user.name},</if>
    <if test="fields.version">version = #{user.version} + 1,</if>
  </set>
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

В partial-path поле версии автоматически добавляется в `fields`, если вы не передали его явно.

---

## 🧱 Embeddable-поля в `fields`

Для `embeddable` в partial-update ключи `fields` соответствуют колонкам (с `columnPrefix`), а не dot-path свойств.

Пример:

- `<embeddable property="price" ... columnPrefix="price_">`
- поля в `<if test="...">`: `fields.price_amount`, `fields.price_currency`

---

## ⚠️ Типовые ошибки и как их избежать

1. В update SQL нет `fields.*`-условий, но используется `markDirty(..., [...])`.
2. В `markDirty` передано поле вне allowlist (`writeMap` / `resultMap`).
3. Используется explicit fields, но mapper не поддерживает field-update (`supportsFieldUpdate=false`) — ошибка на `flush()`.
4. Некорректное имя поля в `markDirty` (невалидный идентификатор) — `RuntimeException`.
5. В update-chain несколько optimistic statements — генерация завершится ошибкой.

---

## 🔗 См. также

- [Unit of Work](../reference/unit-of-work.md) — snapshot, markDirty API
- [ResultMap и гидрация](../reference/result-mapping.md) — `resultMap` / write graph
- [XML-маппинг (основы)](../reference/xml-mapping.md) — update оператор
- [Динамический SQL](../reference/dynamic-sql-reference.md) — if, set
- [Главная](../index.md) — навигация
