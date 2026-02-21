# 🎓 Быстрый старт

Установка Archetype и создание первого маппера за 5 минут.

---

## 📋 Содержание

1. [Требования](#-требования)
2. [Установка](#-установка)
3. [Подготовка структуры](#-подготовка-структуры)
4. [Создание сущности и интерфейса](#-создание-сущности-и-интерфейса)
5. [Создание XML-маппера](#-создание-xml-маппера)
6. [Генерация кода](#-генерация-кода)
7. [Автозагрузка generated-классов](#-автозагрузка-generated-классов)
8. [Подключение к базе данных](#-подключение-к-базе-данных)
9. [Проверка: первый запрос](#-проверка-первый-запрос)
10. [Что дальше](#-что-дальше)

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

Обычно будут сгенерированы классы вида:

```text
var/generated/
  App/
    User/
      UserMapper.php
      UserDataAccess.php
      UserObjectConstructor.php
      UserRegistry.php
      UserRepository.php
```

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
```

Пример использования generated mapper:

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

$user = $userMapper->getUser(1);
echo $user->name;
echo $user->email;

$users = $userMapper->getAllUsers();
foreach ($users as $item) {
    echo "{$item->id}: {$item->name}\n";
}
```

Это минимальный рабочий цикл: сущность -> XML -> codegen -> запрос.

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
