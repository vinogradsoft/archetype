# 🔐 Оптимистичные блокировки

Версионирование записей для обнаружения конфликтов при параллельном обновлении.

---

## 📋 Содержание

1. [Принцип работы](#-принцип-работы)
2. [XML-настройка](#-xml-настройка)
3. [Генерируемый код](#-генерируемый-код)
4. [Обработка конфликтов](#-обработка-конфликтов)
5. [С partial-update](#-с-partial-update)
6. [Полный пример](#-полный-пример)

---

## 🎯 Принцип работы

Оптимистичная блокировка предотвращает потерю данных при параллельных обновлениях **без** блокировки строки в БД.

Механизм:
1. Сущность содержит поле `version` (целое число)
2. При UPDATE в `WHERE` добавляется проверка текущей версии
3. Версия инкрементируется в `SET`
4. Если `rowCount() === 0` — значит строку уже обновил другой процесс → исключение

```sql
-- Было: version = 3
UPDATE users SET name = ?, version = 4 WHERE id = ? AND version = 3
-- Если rowCount = 1 → всё ок, version теперь 4
-- Если rowCount = 0 → конфликт → OptimisticLockException
```

---

## 📝 XML-настройка

### Атрибуты `<update>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `optimisticLock` | | `true` — включить проверку rowCount |
| `versionProperty` | | Имя свойства-версии в сущности |

> ⚠️ `versionProperty` требует `optimisticLock="true"`.

### Минимальная настройка

```xml
<resultMap id="UserMap" type="App\User" update="updateUser">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <result property="version" column="version"/>
</resultMap>

<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users SET name = #{user.name}, version = #{user.version} + 1
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

### Что обязательно в SQL

- `WHERE ... AND version = #{user.version}` — проверка текущей версии
- `version = #{user.version} + 1` — инкремент

---

## ⚙️ Генерируемый код

При `optimisticLock="true"` сгенерированный маппер:

1. Выполняет UPDATE
2. Проверяет `rowCount()` результата
3. Если `rowCount === 0` → бросает `OptimisticLockException`
4. Если `versionProperty` указан → обновляет свойство `version` в сущности (`$user->version += 1`)

```php
// Упрощённая логика сгенерированного кода:
$count = $this->dataAccess->updateUser($user);
if ($count === 0) {
    throw new \Archetype\Mapper\OptimisticLockException(
        "Optimistic lock failed for User #{$user->id}"
    );
}
$user->version += 1;
```

---

## ⚡ Обработка конфликтов

### OptimisticLockException

```php
use Archetype\Mapper\OptimisticLockException;

try {
    $uow->flush();
} catch (OptimisticLockException $e) {
    // Стратегии:
    // 1. Перечитать данные и повторить
    // 2. Показать пользователю конфликт
    // 3. Объединить изменения (merge)
}
```

### Типичные стратегии

**Retry (перечитать и повторить):**

```php
$retries = 3;
for ($i = 0; $i < $retries; $i++) {
    try {
        $user = $mapper->getUser($userId);
        $user->name = 'New Name';
        $uow->persist($user);
        $uow->flush();
        break;
    } catch (OptimisticLockException) {
        if ($i === $retries - 1) {
            throw new \RuntimeException('Update failed after retries');
        }
        $uow->clear();
    }
}
```

**Last-write-wins (без версии):**

Если конфликты допустимы — просто не включайте `optimisticLock`.

---

## ✏️ С partial-update

При использовании динамического `<set>` с `fields.*`, поле `version` добавляется автоматически:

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

При `markDirty($user, ['name'])` UoW автоматически добавит `version` в `fields`, потому что `versionProperty` указан. Итоговый SQL:

```sql
UPDATE users SET name = ?, version = ? + 1 WHERE id = ? AND version = ?
```

> 💡 Не нужно вручную указывать `version` в списке полей `markDirty()` — UoW добавит его автоматически.

---

## 🎯 Полный пример

### Сущность

```php
class User
{
    public int $id;
    public string $name;
    public string $email;
    public int $version = 0;
}
```

### Таблица

```sql
CREATE TABLE users (
    id      SERIAL PRIMARY KEY,
    name    VARCHAR(100) NOT NULL,
    email   VARCHAR(200) NOT NULL,
    version INT NOT NULL DEFAULT 0
);
```

### XML

```xml
<resultMap id="UserMap" type="App\User"
           idStrategy="generated" insert="insertUser" update="updateUser">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <result property="email" column="email"/>
  <result property="version" column="version"/>
</resultMap>

<insert id="insertUser" keyProperty="user.id">
  INSERT INTO users (name, email, version)
  VALUES (#{user.name}, #{user.email}, 0)
  RETURNING id
</insert>

<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  SET name = #{user.name},
      email = #{user.email},
      version = #{user.version} + 1
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

### Использование

```php
$user = $mapper->getUser(1);
// $user->version === 3

$user->name = 'Updated';
$uow->persist($user);
$uow->flush();
// SQL: UPDATE users SET name=?, email=?, version=4 WHERE id=? AND version=3
// $user->version === 4 (обновлено автоматически)
```

### Конфликт

```php
// Процесс A:
$user = $mapper->getUser(1);  // version = 3

// Процесс B (параллельно):
$user2 = $mapper2->getUser(1); // version = 3
$user2->name = 'By B';
$uow2->persist($user2);
$uow2->flush(); // Обновлён, version = 4

// Процесс A (продолжение):
$user->name = 'By A';
$uow->persist($user);
$uow->flush(); // OptimisticLockException! (version=3 уже не существует)
```

---

## 🔗 См. также

- [Пессимистичные блокировки](pessimistic-locking.md) — FOR UPDATE / FOR SHARE
- [Unit of Work](unit-of-work.md) — persist, flush
- [Частичные обновления](../cookbook/partial-updates.md) — markDirty с полями
- [Главная](../index.md) — навигация
