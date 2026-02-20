# 🎓 Быстрый старт

Установка Archetype и создание первого маппера за 5 минут.

---

## 📋 Содержание

1. [Требования](#-требования)
2. [Установка](#-установка)
3. [Создание сущности](#-создание-сущности)
4. [Создание XML-маппера](#-создание-xml-маппера)
5. [Генерация кода](#-генерация-кода)
6. [Подключение к базе данных](#-подключение-к-базе-данных)
7. [Первый запрос](#-первый-запрос)
8. [Что дальше?](#-что-дальше)

---

## 📦 Требования

| Компонент | Версия |
|-----------|--------|
| PHP | >= 8.4 |
| ext-pdo | PostgreSQL или MySQL |
| Composer | >= 2.0 |

> 💡 **Совет:** Для максимальной производительности включите OPcache.

---

## 📥 Установка

```bash
composer require vinogradsoft/archetype
```

После установки в `vendor/bin/` будет доступна утилита `archetype`:

```bash
php vendor/bin/archetype --help
```

Или через локальный `bin/`:

```bash
php bin/archetype --help
```

---

## 🏗️ Создание сущности

Создайте простой PHP-класс. Archetype работает с **чистыми сущностями** — никаких аннотаций, атрибутов или базовых классов:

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

> 💡 **Совет:** Сущности могут использовать публичные свойства, геттеры/сеттеры или конструктор — Archetype поддерживает все варианты доступа.

---

## 📝 Создание XML-маппера

Создайте XML-файл, описывающий маппинг между таблицей БД и сущностью:

```xml
<!-- mappers/user.xml -->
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

Создайте интерфейс репозитория — Archetype сгенерирует его реализацию:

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

### Что здесь происходит?

| Элемент | Назначение |
|---------|------------|
| `<mapper namespace>` | Пространство имён для сгенерированных классов |
| `<mapper interface>` | Интерфейс, реализацию которого сгенерирует Archetype |
| `<resultMap>` | Описывает маппинг колонок таблицы на свойства сущности |
| `<id>` | Поле первичного ключа |
| `<result>` | Обычное поле маппинга |
| `<select>` | SQL-запрос с плейсхолдерами `#{...}` |

---

## ⚙️ Генерация кода

Запустите генератор:

```bash
php bin/archetype codegen --in mappers/user.xml --out var/generated
```

Archetype создаст следующие файлы:

```
var/generated/
  App/
    User/
      UserMapper.php          # Логика маппинга
      UserDataAccess.php      # Выполнение SQL
      UserObjectConstructor.php # Создание объектов
      UserRepository.php      # Реализация интерфейса
      UserRegistry.php        # Фабрика маппера
```

> 💡 **Совет:** Добавьте `var/generated/` в `.gitignore` и генерируйте код при деплое.

Подключите сгенерированные классы через `composer.json`:

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/",
            "App\\User\\": "var/generated/App/User/"
        }
    }
}
```

Обновите автозагрузку:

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
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);
```

### MySQL / MariaDB

```php
$clients = new ClientRegistry();
$clients->registerPdoMy('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'root',
    'password' => 'secret',
]);
```

---

## 🎉 Первый запрос

```php
use Archetype\Database\ClientRegistry;
use App\User\UserRegistry;

// 1. Настраиваем подключение
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

// 2. Создаём маппер через сгенерированный Registry
$userMapper = UserRegistry::create($clients);

// 3. Выполняем запрос
$user = $userMapper->getUser(1);
echo $user->name;   // "Alice"
echo $user->email;  // "alice@example.com"

// 4. Получаем всех пользователей
$users = $userMapper->getAllUsers();
foreach ($users as $user) {
    echo "{$user->id}: {$user->name}\n";
}
```

> ✅ **Готово!** Вы создали первый маппер и выполнили запрос к базе данных.

---

## 🔍 Структура проекта

Рекомендуемая структура проекта с Archetype:

```
project/
├── bin/
│   └── archetype           # CLI-утилита
├── mappers/                 # XML-маппинг файлы
│   ├── user.xml
│   └── order.xml
├── src/                     # Исходный код приложения
│   ├── User/
│   │   ├── User.php         # Сущность
│   │   └── Repository.php   # Интерфейс репозитория
│   └── Order/
│       ├── Order.php
│       └── Repository.php
├── var/
│   └── generated/           # Сгенерированные классы (в .gitignore)
├── composer.json
└── .gitignore
```

---

## 🔜 Что дальше?

| Тема | Описание |
|------|----------|
| [Первое CRUD-приложение](first-crud.md) | INSERT, UPDATE, DELETE — полный цикл |
| [Архитектура](../reference/architecture.md) | Как устроен Archetype изнутри |
| [XML-маппинг](../reference/xml-mapping.md) | Полная документация по XML |
| [Unit of Work](../reference/unit-of-work.md) | Управление изменениями |

---

## 🔗 См. также

- [Установка и настройка](../reference/installation.md) — подробности конфигурации
- [CLI-команды](../reference/cli-reference.md) — все флаги codegen
- [Главная](../index.md) — навигация по документации
