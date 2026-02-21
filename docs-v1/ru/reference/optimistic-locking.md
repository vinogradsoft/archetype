# 🔐 Оптимистичные блокировки

Оптимистичный lock в Archetype настраивается через `<update optimisticLock="true">` и работает через write-graph путь (`UnitOfWork`).

---

## 📋 Содержание

1. [Что делает optimistic lock](#-что-делает-optimistic-lock)
2. [XML-атрибуты](#-xml-атрибуты)
3. [Где именно выполняется проверка](#-где-именно-выполняется-проверка)
4. [`versionProperty` и авто-инкремент в объекте](#-versionproperty-и-авто-инкремент-в-объекте)
5. [Partial update (`fields.*`)](#-partial-update-fields)
6. [Ограничения и ошибки](#-ограничения-и-ошибки)
7. [Рабочий пример](#-рабочий-пример)

---

## 🎯 Что делает optimistic lock

При update runtime проверяет `rowCount`:

- `rowCount > 0` -> update считается успешным;
- `rowCount == 0` -> бросается `\Archetype\Mapper\OptimisticLockException`.

Это обнаруживает конфликт конкурентного обновления (обычно когда версия в `WHERE` уже не совпадает).

---

## 📝 XML-атрибуты

Опции доступны только для `<update>`:

| Атрибут | Значение |
|---------|----------|
| `optimisticLock` | `true/false` |
| `versionProperty` | имя свойства версии (identifier) |

Правило parser:
- `versionProperty` допустим только вместе с `optimisticLock="true"`.

Минимальный пример:

```xml
<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  SET name = #{user.name},
      version = #{user.version} + 1
  WHERE id = #{user.id}
    AND version = #{user.version}
</update>
```

---

## ⚙️ Где именно выполняется проверка

Проверка optimistic lock генерируется в write-graph методах:
- `update*Self(...)`;
- `update*Fields(...)`.

Именно эти методы вызывает `UnitOfWork` при `persist()/markDirty()/flush()`.

Нюанс:
- обычный statement-метод `updateUser(...)` сам по себе optimistic-check не делает;
- lock-семантика ожидается через UoW/write-graph путь.

---

## 🔢 `versionProperty` и авто-инкремент в объекте

Если указан `versionProperty`:

- перед update считывается текущее значение версии из сущности;
- после успешного update в объект записывается `version + 1`.

Если `versionProperty` не указан:
- будет только проверка `rowCount`;
- авто-обновления поля версии в объекте не происходит.

---

## ✏️ Partial update (`fields.*`)

Для `update*Fields(...)` (частичные обновления):

- если задан `versionProperty`, runtime автоматически добавляет его в `$fields`, если его нет;
- это позволяет корректно включить версионную колонку в динамический `<set>` по `fields.version`.

Пример SQL-шаблона:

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

---

## ⚠️ Ограничения и ошибки

- Для одного update-chain допускается только один statement с `optimisticLock="true"` (иначе ошибка генерации).
- Parser не проверяет бизнес-смысл SQL: защиту от lost update вы обеспечиваете сами через `WHERE ... version = ...`.
- `versionProperty` должен быть валидным identifier.
- Тип конфликтного исключения: `\Archetype\Mapper\OptimisticLockException`.

---

## ✅ Рабочий пример

```xml
<resultMap id="UserMap" type="App\User" update="updateUser">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <result property="version" column="version"/>
</resultMap>

<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  SET name = #{user.name},
      version = #{user.version} + 1
  WHERE id = #{user.id}
    AND version = #{user.version}
</update>
```

```php
use Archetype\Mapper\OptimisticLockException;

try {
    $user->name = 'Alice';
    $uow->persist($user);
    $uow->flush();
} catch (OptimisticLockException $e) {
    // конфликт конкурентного обновления
}
```

---

## 🔗 См. также

- [Unit of Work](unit-of-work.md)
- [XML mapping reference](xml-mapping-reference.md)
- [Частичные обновления](../cookbook/partial-updates.md)
- [Пессимистичные блокировки](pessimistic-locking.md)
