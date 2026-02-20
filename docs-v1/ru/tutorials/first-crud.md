# 🛠️ Первое CRUD-приложение

Полный цикл работы с данными: создание, чтение, обновление и удаление записей.

---

## 📋 Содержание

1. [Подготовка таблицы](#-подготовка-таблицы)
2. [Сущность](#-сущность)
3. [Интерфейс репозитория](#-интерфейс-репозитория)
4. [XML-маппер](#-xml-маппер)
5. [Генерация кода](#-генерация-кода)
6. [SELECT — чтение данных](#-select--чтение-данных)
7. [INSERT — создание записей](#-insert--создание-записей)
8. [UPDATE — обновление записей](#-update--обновление-записей)
9. [DELETE — удаление записей](#-delete--удаление-записей)
10. [Полный пример](#-полный-пример)
11. [Что дальше?](#-что-дальше)

---

## 🗄️ Подготовка таблицы

Создайте таблицу в PostgreSQL:

```sql
CREATE TABLE users (
    id    SERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    name  VARCHAR(255) NOT NULL
);
```

Или для MySQL:

```sql
CREATE TABLE users (
    id    INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    name  VARCHAR(255) NOT NULL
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

Определите интерфейс с методами для каждой операции:

```php
// src/User/Repository.php
namespace App\User;

interface Repository
{
    public function getUser(int $id): User;

    /** @return User[] */
    public function getAllUsers(): array;

    public function insertUser(User $user): void;

    public function updateUser(User $user): void;

    public function deleteUser(int $id): void;
}
```

> 💡 **Совет:** Имена методов должны совпадать с `id` операторов в XML-маппере.

---

## 📝 XML-маппер

```xml
<!-- mappers/user.xml -->
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\User" interface="App\User\Repository">

  <!-- Маппинг колонок на свойства сущности -->
  <resultMap id="UserMap" type="App\User\User"
             idStrategy="generated"
             insert="insertUser"
             update="updateUser"
             delete="deleteUser">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
    <result property="name" column="name"/>
  </resultMap>

  <!-- SELECT: получить одного пользователя -->
  <select id="getUser" resultMap="UserMap">
    SELECT id, email, name
    FROM users
    WHERE id = #{id}
  </select>

  <!-- SELECT: получить всех пользователей -->
  <select id="getAllUsers" resultMap="UserMap">
    SELECT id, email, name
    FROM users
    ORDER BY id
  </select>

  <!-- INSERT: создать пользователя -->
  <insert id="insertUser" keyProperty="id">
    INSERT INTO users (email, name)
    VALUES (#{user.email}, #{user.name})
  </insert>

  <!-- UPDATE: обновить пользователя -->
  <update id="updateUser">
    UPDATE users
    SET email = #{user.email},
        name = #{user.name}
    WHERE id = #{user.id}
  </update>

  <!-- DELETE: удалить пользователя -->
  <delete id="deleteUser">
    DELETE FROM users WHERE id = #{id}
  </delete>

</mapper>
```

### Разбор ключевых элементов

| Элемент / Атрибут | Назначение |
|-------------------|------------|
| `idStrategy="generated"` | ID генерируется БД (SERIAL / AUTO_INCREMENT) |
| `insert="insertUser"` | Связывает resultMap с операцией вставки (для Unit of Work) |
| `update="updateUser"` | Связывает resultMap с операцией обновления |
| `delete="deleteUser"` | Связывает resultMap с операцией удаления |
| `keyProperty="id"` | После INSERT записать сгенерированный ID в свойство `id` сущности |
| `#{user.email}` | Плейсхолдер: значение свойства `email` у параметра `user` |
| `#{id}` | Плейсхолдер: значение скалярного параметра `id` |

> 💡 **Совет:** Для PostgreSQL можно использовать `RETURNING` вместо `keyProperty`:
> ```xml
> <insert id="insertUser" keyProperty="id" returning="id">
>   INSERT INTO users (email, name) VALUES (#{user.email}, #{user.name})
> </insert>
> ```

---

## ⚙️ Генерация кода

```bash
php bin/archetype codegen --in mappers/user.xml --out var/generated
```

Проверьте, что файлы сгенерированы:

```bash
php bin/archetype codegen --in mappers/user.xml --out var/generated --list
```

---

## 🔍 SELECT — чтение данных

```php
use Archetype\Database\ClientRegistry;
use App\User\UserRegistry;

$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$userMapper = UserRegistry::create($clients);

// Один пользователь по ID
$user = $userMapper->getUser(1);
echo $user->name;  // "Alice"

// Все пользователи
$users = $userMapper->getAllUsers();
foreach ($users as $user) {
    echo "{$user->id}: {$user->name} ({$user->email})\n";
}
```

---

## ➕ INSERT — создание записей

```php
$user = new \App\User\User();
$user->email = 'bob@example.com';
$user->name = 'Bob';

$userMapper->insertUser($user);

// ID присвоен автоматически (keyProperty="id")
echo $user->id;  // 2
```

> 💡 **Как работает?** После `INSERT` Archetype получает `lastInsertId` из PDO
> и записывает его в свойство, указанное в `keyProperty`.

---

## ✏️ UPDATE — обновление записей

```php
$user = $userMapper->getUser(2);
$user->email = 'bob.new@example.com';

$userMapper->updateUser($user);
```

---

## 🗑️ DELETE — удаление записей

```php
$userMapper->deleteUser(2);
```

---

## 🎯 Полный пример

```php
<?php
require_once 'vendor/autoload.php';

use Archetype\Database\ClientRegistry;
use App\User\User;
use App\User\UserRegistry;

// Подключение
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

// Маппер
$userMapper = UserRegistry::create($clients);

// CREATE
$user = new User();
$user->email = 'alice@example.com';
$user->name = 'Alice';
$userMapper->insertUser($user);
echo "Создан пользователь ID: {$user->id}\n";

// READ
$found = $userMapper->getUser($user->id);
echo "Найден: {$found->name} ({$found->email})\n";

// UPDATE
$found->name = 'Alice Updated';
$userMapper->updateUser($found);
echo "Обновлён: {$found->name}\n";

// DELETE
$userMapper->deleteUser($found->id);
echo "Удалён пользователь ID: {$found->id}\n";

// LIST
$all = $userMapper->getAllUsers();
echo "Всего пользователей: " . count($all) . "\n";
```

---

## 🔄 CRUD с Unit of Work

Для работы с несколькими сущностями в одной транзакции используйте Unit of Work:

```php
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use App\User\User;
use App\User\UserRegistry;

// Настройка MapperRegistry
$mapperRegistry = new MapperRegistry([
    User::class => fn() => UserRegistry::create($clients),
]);

// Получаем TransactionExecutor
$client = $clients->get('default');
$tx = $client->getTransactionManager();

// Создаём Unit of Work
$uow = new UnitOfWork($mapperRegistry, $tx);

// Добавляем новые сущности
$user1 = new User();
$user1->email = 'charlie@example.com';
$user1->name = 'Charlie';
$uow->add($user1);

$user2 = new User();
$user2->email = 'diana@example.com';
$user2->name = 'Diana';
$uow->add($user2);

// Все операции выполняются в одной транзакции
$uow->flush();

echo "Создано: {$user1->id}, {$user2->id}\n";
```

> 📖 Подробнее: [Unit of Work](../reference/unit-of-work.md)

---

## 🔜 Что дальше?

| Тема | Описание |
|------|----------|
| [Работа с отношениями](working-with-relations.md) | JOIN, association, collection |
| [Unit of Work](using-unit-of-work.md) | Транзакции, add/persist/remove/flush |
| [XML-маппинг](../reference/xml-mapping.md) | Динамический SQL, касты, конвертеры |
| [Архитектура](../reference/architecture.md) | Как устроен Archetype изнутри |

---

## 🔗 См. также

- [Быстрый старт](getting-started.md) — установка и первый маппер
- [Установка](../reference/installation.md) — детальная настройка
- [Главная](../index.md) — навигация по документации
