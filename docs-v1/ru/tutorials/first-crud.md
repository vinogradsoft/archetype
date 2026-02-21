# 🛠️ Первое CRUD-приложение

Полный рабочий цикл: создать запись, прочитать, обновить и удалить через generated mapper.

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
9. [Что дальше](#-что-дальше)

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

```php
<?php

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
