# 🛠️ Первое CRUD-приложение

Полный рабочий цикл: создать запись, прочитать, обновить и удалить через generated mapper.

**Задача:** собрать CRUD end-to-end на минимальном mapper'е и понять, как устроены DML statement'ы.

**Минимальный рецепт:** `resultMap` с `idStrategy="assigned"` + `insert/update/delete` statements + bootstrap `ClientRegistry` и `*Registry::create($clients)`.

**Границы:** `select`, который возвращает объект, бросает `RuntimeException`, если запрос вернул 0 строк.

**Ожидаемый результат:** после выполнения у вас:
- работает полный цикл `insert -> select -> update -> select -> list -> delete`;
- есть понятный шаблон XML для DML (`insert/update/delete`) и bind'ов `#{...}`;
- вы можете запустить пример как скрипт и увидеть ожидаемый вывод.

---

## 📋 Содержание

1. [Подготовка таблицы](#-подготовка-таблицы)
2. [Сущность](#-сущность)
3. [Интерфейс репозитория](#-интерфейс-репозитория)
4. [XML-маппер](#-xml-маппер)
5. [Генерация кода](#-генерация-кода)
6. [Bootstrap БД и маппера](#-bootstrap-бд-и-маппера)
7. [CRUD-операции](#-crud-операции)
8. [Полный пример](#-полный-пример)
9. [Типичные ошибки](#-типичные-ошибки)
10. [Что дальше](#-что-дальше)

---

## 🗄️ Подготовка таблицы

Для первого примера используем `assigned` ID (задаём в коде сами):

```sql
CREATE TABLE users (
    id INT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    name VARCHAR(255) NOT NULL
);
```

---

## 🏗️ Сущность

```php
// src/User/User.php
namespace App\User;

final class User
{
    public int $id;
    public string $email;
    public string $name;
}
```

---

## 📐 Интерфейс репозитория

```php
// src/User/Repository.php
namespace App\User;

interface Repository
{
    public function getUser(int $id): User;

    /** @return User[] */
    public function listUsers(): array;

    public function insertUser(User $user): void;

    public function updateUser(User $user): void;

    public function deleteUser(int $id): void;
}
```

`id` у statement в XML должен совпадать с именем метода в интерфейсе.

---

## 📝 XML-маппер

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\User" interface="App\User\Repository">

  <resultMap id="UserMap" type="App\User\User" idStrategy="assigned"
             insert="insertUser" update="updateUser" delete="deleteUser">
    <id property="id" column="id" cast="int"/>
    <result property="email" column="email"/>
    <result property="name" column="name"/>
  </resultMap>

  <select id="getUser" resultMap="UserMap">
    SELECT id, email, name
    FROM users
    WHERE id = #{id}
  </select>

  <select id="listUsers" resultMap="UserMap">
    SELECT id, email, name
    FROM users
    ORDER BY id
  </select>

  <insert id="insertUser">
    INSERT INTO users (id, email, name)
    VALUES (#{user.id}, #{user.email}, #{user.name})
  </insert>

  <update id="updateUser">
    UPDATE users
    SET email = #{user.email},
        name = #{user.name}
    WHERE id = #{user.id}
  </update>

  <delete id="deleteUser">
    DELETE FROM users WHERE id = #{id}
  </delete>

</mapper>
```

---

## ⚙️ Генерация кода

```bash
php vendor/bin/archetype codegen --in mappers/user.xml --out var/generated
```

Проверка списка generated-файлов:

```bash
php vendor/bin/archetype codegen --in mappers/user.xml --out var/generated --list
```

Если вы запускаете пример как отдельный скрипт, убедитесь, что `var/generated/` добавлен в autoload (см. [Быстрый старт → Автозагрузка generated-классов](getting-started.md#-автозагрузка-generated-классов)).

Практика: перед релизом/в CI гоняйте `diagnostics`: `php vendor/bin/archetype diagnostics --in mappers/ --strict`.

---

## 🔌 Bootstrap БД и маппера

```php
use Archetype\Database\ClientRegistry;
use App\User\UserRegistry;

$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$userMapper = UserRegistry::create($clients);
```

Для MySQL/MariaDB используйте `registerPdoMy(...)`.

---

## 🔄 CRUD-операции

### CREATE

```php
$user = new \App\User\User();
$user->id = 1;
$user->email = 'alice@example.com';
$user->name = 'Alice';

$userMapper->insertUser($user);
```

### READ

```php
$found = $userMapper->getUser(1);
echo $found->name;

$all = $userMapper->listUsers();
foreach ($all as $item) {
    echo "{$item->id}: {$item->email}\n";
}
```

Нюанс: если `getUser(1)` не нашёл запись, будет `RuntimeException('No rows returned for getUser')`.

### UPDATE

```php
$found->email = 'alice.new@example.com';
$found->name = 'Alice Updated';

$userMapper->updateUser($found);
```

### DELETE

```php
$userMapper->deleteUser(1);
```

---

## 🎯 Полный пример

Создайте `crud.php`:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Archetype\Database\ClientRegistry;
use App\User\User;
use App\User\UserRegistry;

$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$userMapper = UserRegistry::create($clients);

// CREATE
$user = new User();
$user->id = 1;
$user->email = 'alice@example.com';
$user->name = 'Alice';
$userMapper->insertUser($user);

// READ
$found = $userMapper->getUser(1);
echo "READ: {$found->name} {$found->email}\n";

// UPDATE
$found->name = 'Alice Updated';
$found->email = 'alice.updated@example.com';
$userMapper->updateUser($found);

$updated = $userMapper->getUser(1);
echo "UPDATED: {$updated->name} {$updated->email}\n";

// LIST
foreach ($userMapper->listUsers() as $item) {
    echo "LIST: {$item->id} {$item->name}\n";
}

// DELETE
$userMapper->deleteUser(1);
echo "DELETED: 1\n";
```

Запуск:

```bash
php crud.php
```

Ожидаемый результат (пример):

```text
READ: Alice alice@example.com
UPDATED: Alice Updated alice.updated@example.com
LIST: 1 Alice Updated
DELETED: 1
```

---

## ⚠️ Типичные ошибки

| Симптом | Обычно причина | Что сделать |
|---|---|---|
| `Class "App\\User\\UserRegistry" not found` | codegen не запускался или autoload не включает `var/generated/` | Запустите `codegen`, добавьте `var/generated/` в `composer.json` (classmap), сделайте `composer dump-autoload`. |
| `RuntimeException: No rows returned for getUser` | Запись не вставилась или уже удалена | Проверьте, что `insertUser()` был вызван, и что в таблице реально есть `id = 1`. |
| `SQLSTATE[23505]` / duplicate key на INSERT | Вы уже вставляли `id = 1` раньше | Очистите таблицу или используйте другой `id`. |
| `Statement ... not found` / `... must match interface method` | `id` у `<select/insert/update/delete>` не совпадает с именем метода | Проверьте, что `id="insertUser"` соответствует `insertUser(...)` и т.д. |
| `PDOException` / “could not find driver” | Неверные креды или нет `ext-pdo_*` | Проверьте `registerPdoPg/registerPdoMy` и расширения `ext-pdo_pgsql/ext-pdo_mysql`. |

Если ошибки на этапе маппинга/SQL — начните с `diagnostics`: `php vendor/bin/archetype diagnostics --in mappers/ --strict`.

---

## 🔜 Что дальше

| Тема | Описание |
|------|----------|
| [Работа с отношениями](working-with-relations.md) | association, collection, ownership |
| [Использование Unit of Work](using-unit-of-work.md) | Транзакции и пакетные flush-режимы |
| [XML-маппинг](../reference/xml-mapping.md) | Полная база по элементам XML |
| [CLI-команды](../reference/cli-reference.md) | `codegen`, `diagnostics`, `ci-e2e` |

---

## 🔗 См. также

- [Быстрый старт](getting-started.md)
- [Установка](../reference/installation.md)
- [Главная](../index.md)
