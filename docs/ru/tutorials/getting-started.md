# 🎓 Быстрый старт

Установка Archetype и создание первого маппера за 5 минут.

**Задача:** получить минимальный рабочий путь “XML -> codegen -> первый SELECT”.

**Минимальный рецепт:** описать интерфейс + `resultMap` + `select` в XML, затем выполнить `codegen` и вызвать generated mapper.

**Границы:** `select`, который возвращает объект (не `array/iterable`), бросает `RuntimeException`, если запрос вернул 0 строк.

**Ожидаемый результат:** после выполнения у вас:
- успешно выполняется `codegen` и появляются классы в `var/generated/`;
- выполняется `getUser(1)` и печатает данные из БД;
- понятно, где менять XML и когда перезапускать `codegen`.

---

## 📋 Содержание

1. [Требования](#-требования)
2. [Установка](#-установка)
3. [Быстрый путь: starter-шаблон](#-быстрый-путь-starter-шаблон)
4. [Подготовка структуры](#-подготовка-структуры)
5. [Создание сущности и интерфейса](#-создание-сущности-и-интерфейса)
6. [Создание XML-маппера](#-создание-xml-маппера)
7. [Генерация кода](#-генерация-кода)
8. [Автозагрузка generated-классов](#-автозагрузка-generated-классов)
9. [Подключение к базе данных](#-подключение-к-базе-данных)
10. [Проверка: первый запрос](#-проверка-первый-запрос)
11. [Частые ошибки](#-частые-ошибки)
12. [Полный bootstrap: от подключения до UoW](#-полный-bootstrap-от-подключения-до-uow)
13. [Что дальше](#-что-дальше)

---

## 📦 Требования

| Компонент | Версия |
|-----------|--------|
| PHP | >= 8.4 |
| ext-curl | обязательно |
| ext-pdo | обязательно |
| ext-zend-opcache | обязательно |
| ext-pdo_pgsql | если используете PostgreSQL |
| ext-pdo_mysql | если используете MySQL/MariaDB |
| Composer | >= 2.0 |

---

## 📥 Установка

```bash
composer require vinogradsoft/archetype
```

Проверка CLI в consumer-проекте:

```bash
php vendor/bin/archetype --help
```

Если вы работаете внутри репозитория Archetype:

```bash
php bin/archetype --help
```

### Checkpoint

Вы должны увидеть список команд, среди них — `codegen` и `diagnostics`.

---

## 🚀 Быстрый путь: starter-шаблон

Если хотите начать максимально быстро — в репозитории есть готовый скелет проекта:

```text
resources/templates/starter/
├── composer.json              # зависимости и PSR-4 autoload
├── src/User/User.php          # сущность
├── src/User/UserRepository.php # интерфейс репозитория
├── mappers/user.xml           # маппер с resultMap и select
└── README.md                  # инструкция
```

Скопируйте каталог, выполните `composer install`, затем `codegen` — и у вас рабочий проект.

Примечание про имена: если ваш интерфейс называется `UserRepository`, то generated реализация обычно будет называться `UserRepositoryImpl`.
В пошаговом примере ниже интерфейс намеренно короткий (`Repository`), чтобы generated класс был `UserRepository`.

Если хотите разобраться шаг за шагом — продолжайте чтение ниже.

---

## 📁 Подготовка структуры

Минимально:

```text
project/
├── mappers/
│   └── user.xml
├── src/
│   └── User/
│       ├── User.php
│       └── Repository.php
└── var/generated/
```

---

## 🏗️ Создание сущности и интерфейса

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

```php
// src/User/Repository.php
namespace App\User;

interface Repository
{
    public function getUser(int $id): User;

    /** @return User[] */
    public function getAllUsers(): array;
}
```

---

## 📝 Создание XML-маппера

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\User" interface="App\User\Repository">

  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
    <result property="name" column="name"/>
  </resultMap>

  <select id="getUser" resultMap="UserMap">
    SELECT id, email, name
    FROM users
    WHERE id = #{id}
  </select>

  <select id="getAllUsers" resultMap="UserMap">
    SELECT id, email, name
    FROM users
    ORDER BY id
  </select>

</mapper>
```

### Что здесь происходит?

| Элемент | Назначение |
|---------|------------|
| `<mapper namespace>` | Пространство имён generated-классов |
| `<mapper interface>` | Интерфейс, для которого генерируется реализация |
| `<resultMap>` | Маппинг колонок SQL на поля сущности |
| `<id>` | Поле первичного ключа |
| `<result>` | Обычное поле |
| `<select>` | SQL-запрос с плейсхолдерами `#{...}` |

---

## ⚙️ Генерация кода

```bash
php vendor/bin/archetype codegen --in mappers/user.xml --out var/generated
```

Практика: перед codegen прогоняйте `diagnostics --strict` (как минимум в CI), чтобы ловить ошибки раньше.
Внутри репозитория Archetype используйте `php bin/archetype ...`.

Обычно будут сгенерированы классы вида:

```text
var/generated/
  App/
    User/
      UserMapper.php
      UserDataAccess.php
      UserObjectConstructor.php
      UserRegistry.php
      UserRepository.php            # или UserRepositoryImpl.php, если interface = UserRepository
```

### Checkpoint: файлы реально сгенерированы

```bash
php vendor/bin/archetype codegen --in mappers/user.xml --out var/generated --list
```

В списке должны быть, как минимум, `App/User/UserRegistry.php` и `App/User/UserMapper.php`.

---

## 🧩 Автозагрузка generated-классов

Практичный вариант для `composer.json`:

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        },
        "classmap": [
            "var/generated/"
        ]
    }
}
```

Обновите autoload:

```bash
composer dump-autoload
```

### Checkpoint: autoload “видит” generated-классы

Запустите из корня проекта:

```bash
php -r "require __DIR__ . '/vendor/autoload.php'; var_export(class_exists('App\\\\User\\\\UserRegistry')); echo PHP_EOL;"
```

Ожидаемо: `true`.

---

## 🔌 Подключение к базе данных

### PostgreSQL

```php
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);
```

### MySQL / MariaDB

```php
$clients = new ClientRegistry();
$clients->registerPdoMy('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'root',
    'password' => 'secret',
]);
```

---

## 🎉 Проверка: первый запрос

Пример таблицы:

```sql
CREATE TABLE users (
    id INT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    name VARCHAR(255) NOT NULL
);

INSERT INTO users (id, email, name)
VALUES (1, 'alice@example.com', 'Alice');
```

Создайте `example.php`:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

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

$user = $userMapper->getUser(1);
echo "USER: {$user->id} {$user->name} {$user->email}\n";

$users = $userMapper->getAllUsers();
foreach ($users as $item) {
    echo "LIST: {$item->id} {$item->name}\n";
}
```

Запуск:

```bash
php example.php
```

Ожидаемый результат (пример):

```text
USER: 1 Alice alice@example.com
LIST: 1 Alice
```

Это минимальный рабочий цикл: сущность -> XML -> codegen -> запрос.

---

## ⚠️ Частые ошибки

| Симптом | Обычно причина | Что сделать |
|---|---|---|
| `Class "App\\User\\UserRegistry" not found` | codegen не запускался или autoload не включает `var/generated/` | Запустите `codegen`, добавьте `var/generated/` в `composer.json` (classmap), сделайте `composer dump-autoload`. |
| `RuntimeException: No rows returned for getUser` | В таблице нет строки `id = 1` | Добавьте `INSERT ... VALUES (1, ...)` или используйте `getAllUsers()` для проверки. |
| `PDOException` / “could not find driver” | Не хватает расширения `ext-pdo_*` или неверные креды | Проверьте `ext-pdo`, `ext-pdo_pgsql/ext-pdo_mysql`, host/dbname/user/pass. |
| `Repository generation requires interface` | В `<mapper>` не указан `interface` | Укажите `interface="..."` в `<mapper>`. |
| diagnostics/codegen ругается на XML/SQL | Ошибка маппинга/SQL | Прогоните `diagnostics` и исправьте причину: `php vendor/bin/archetype diagnostics --in mappers/ --strict`. |

---

## 🧩 Полный bootstrap: от подключения до UoW

Выше показан путь только для чтения (SELECT). Вот полная картина bootstrap для приложения,
которое и читает, и пишет данные:

```php
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use App\User\User;
use App\User\UserRegistry;

// 1. Подключение к БД
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
    'dbname' => $_ENV['DB_NAME'] ?? 'myapp',
    'username' => $_ENV['DB_USER'] ?? 'postgres',
    'password' => $_ENV['DB_PASS'] ?? 'secret',
]);

// 2. Mapper: для чтения данных
$userMapper = UserRegistry::create($clients);

$user = $userMapper->getUser(42);

// 3. MapperRegistry + UoW: для записи данных
$mapperRegistry = new MapperRegistry([
    User::class => fn() => UserRegistry::create($clients),
]);

$tx = $clients->get('default')->getTransactionManager();
$uow = new UnitOfWork($mapperRegistry, $tx);

// Пример: создание и сохранение
$newUser = new User();
$newUser->id = 1;
$newUser->email = 'alice@example.com';
$newUser->name = 'Alice';

$uow->add($newUser);
$uow->flush();
```

Три ключевых компонента:

| Компонент | Назначение | Когда нужен |
|-----------|-----------|-------------|
| `ClientRegistry` | Подключение к БД/HTTP | Всегда |
| `{Name}Registry::create($clients)` | Mapper для запросов | Чтение и запись через mapper |
| `UnitOfWork` | Очередь изменений + транзакции | Если нужен контроль записи (add/persist/remove/flush) |

Для Laravel и Symfony есть готовые рецепты интеграции:
- [Интеграция с Laravel](../cookbook/integration-laravel.md)
- [Интеграция с Symfony](../cookbook/integration-symfony.md)

---

## 🔜 Что дальше

| Тема | Описание |
|------|----------|
| [Первое CRUD-приложение](first-crud.md) | Полный цикл SELECT/INSERT/UPDATE/DELETE |
| [Работа с отношениями](working-with-relations.md) | association, collection, ownership |
| [XML-маппинг](../reference/xml-mapping.md) | Базовые элементы XML |
| [CLI-команды](../reference/cli-reference.md) | Флаги `codegen/diagnostics/ci-e2e` |

---

## 🔗 См. также

- [Установка и настройка](../reference/installation.md) — подробности конфигурации
- [CLI-команды](../reference/cli-reference.md) — все флаги codegen
- [Главная](../index.md) — навигация по документации
