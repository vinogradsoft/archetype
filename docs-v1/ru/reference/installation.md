# 📦 Установка и настройка

Подробное руководство по установке Archetype, настройке подключений и организации проекта.

---

## 📋 Содержание

1. [Требования](#-требования)
2. [Установка через Composer](#-установка-через-composer)
3. [Настройка ClientRegistry](#-настройка-clientregistry)
4. [PostgreSQL](#-postgresql)
5. [MySQL / MariaDB](#-mysql--mariadb)
6. [HTTP-клиент](#-http-клиент)
7. [Настройка автозагрузки](#-настройка-автозагрузки)
8. [Структура проекта](#-структура-проекта)
9. [OPcache](#-opcache)

---

## 📋 Требования

| Компонент | Минимальная версия | Примечание |
|-----------|-------------------|------------|
| PHP | >= 8.4 | Обязательно |
| ext-pdo | - | Для работы с БД |
| ext-pdo_pgsql | - | Для PostgreSQL |
| ext-pdo_mysql | - | Для MySQL/MariaDB |
| ext-zend-opcache | - | Рекомендуется для производительности |
| Composer | >= 2.0 | Для установки |

---

## 📥 Установка через Composer

```bash
composer require vinogradsoft/archetype
```

Проверьте установку:

```bash
php bin/archetype --help
```

---

## 🔌 Настройка ClientRegistry

`ClientRegistry` — центральный реестр подключений. Все клиенты создаются лениво
(при первом вызове `get()`).

```php
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();
```

### Основные методы

| Метод | Описание |
|-------|----------|
| `registerPdoPg(name, params)` | Регистрация PostgreSQL |
| `registerPdoMy(name, params)` | Регистрация MySQL/MariaDB |
| `registerHttp(name, config)` | Регистрация HTTP-клиента |
| `register(name, factory)` | Регистрация произвольного клиента |
| `get(name)` | Получение клиента по имени |
| `has(name)` | Проверка существования |
| `names()` | Список зарегистрированных имён |

---

## 🐘 PostgreSQL

### Минимальная конфигурация

```php
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);
```

### Полная конфигурация

```php
$clients->registerPdoPg('default', [
    'host'                 => '127.0.0.1',
    'port'                 => 5432,
    'dbname'               => 'myapp',
    'username'             => 'postgres',
    'password'             => 'secret',
    'connection_name'      => 'primary',       // имя для логирования
    'sslmode'              => 'require',       // SSL-режим
    'logger'               => $loggerCallable, // callable для SQL-логирования
    'statement_cache'      => true,            // кэш prepared statements
    'statement_cache_size' => 128,             // размер LRU-кэша
    'emulate_prepares'     => false,           // PDO::ATTR_EMULATE_PREPARES
]);
```

### Параметры PostgreSQL

| Параметр | Тип | По умолчанию | Описание |
|----------|-----|--------------|----------|
| `host` | string | - | Хост сервера |
| `port` | int | 5432 | Порт |
| `dbname` | string | - | Имя базы данных |
| `username` | string | - | Имя пользователя |
| `password` | string | - | Пароль |
| `connection_name` | string | - | Имя для логирования |
| `sslmode` | string | - | SSL-режим (disable/allow/prefer/require) |
| `logger` | callable | null | Функция логирования |
| `statement_cache` | bool | false | Включить кэш statements |
| `statement_cache_size` | int | 128 | Размер LRU-кэша statements |
| `emulate_prepares` | bool | false | Эмуляция prepared statements |

---

## 🐬 MySQL / MariaDB

### Минимальная конфигурация

```php
$clients->registerPdoMy('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'root',
    'password' => 'secret',
]);
```

### Через UNIX-сокет

```php
$clients->registerPdoMy('default', [
    'unix_socket' => '/var/run/mysqld/mysqld.sock',
    'dbname'      => 'myapp',
    'username'    => 'root',
    'password'    => 'secret',
]);
```

### Полная конфигурация

```php
$clients->registerPdoMy('default', [
    'host'                 => '127.0.0.1',
    'port'                 => 3306,
    'dbname'               => 'myapp',
    'username'             => 'root',
    'password'             => 'secret',
    'connection_name'      => 'primary',
    'charset'              => 'utf8mb4',
    'logger'               => $loggerCallable,
    'statement_cache'      => true,
    'statement_cache_size' => 128,
    'emulate_prepares'     => false,
]);
```

### Параметры MySQL

| Параметр | Тип | По умолчанию | Описание |
|----------|-----|--------------|----------|
| `host` | string | - | Хост (или unix_socket) |
| `unix_socket` | string | - | Путь к UNIX-сокету |
| `port` | int | 3306 | Порт |
| `dbname` | string | - | Имя базы данных |
| `username` | string | - | Имя пользователя |
| `password` | string | - | Пароль |
| `connection_name` | string | - | Имя для логирования |
| `charset` | string | - | Кодировка (utf8mb4) |
| `logger` | callable | null | Функция логирования |
| `statement_cache` | bool | false | Включить кэш statements |
| `statement_cache_size` | int | 128 | Размер LRU-кэша statements |
| `emulate_prepares` | bool | false | Эмуляция prepared statements |

---

## 🌐 HTTP-клиент

Для работы с REST API и микросервисами:

```php
$clients->registerHttp('api', [
    'base_uri' => 'https://api.example.com',
    'headers'  => [
        'Accept' => 'application/json',
    ],
]);
```

### С OAuth2-авторизацией

```php
$clients->registerHttp('api', [
    'base_uri' => 'https://api.example.com',
    'oauth'    => [
        'token_url'     => 'https://auth.example.com/token',
        'client_id'     => 'my-client',
        'client_secret' => 'secret',
    ],
]);
```

---

## 🔧 Настройка автозагрузки

Сгенерированные классы нужно подключить к автозагрузке. Добавьте в `composer.json`:

```json
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "App\\": "var/generated/App/"
        }
    }
}
```

> 💡 **Совет:** Если сгенерированные классы используются в production, поместите их
> в основной `autoload` секцию, а не в `autoload-dev`.

Обновите автозагрузку:

```bash
composer dump-autoload
```

---

## 📁 Структура проекта

### Рекомендуемая структура

```
project/
├── bin/
│   └── archetype               # CLI (symlink или копия)
├── mappers/                     # XML-маппинг файлы
│   ├── user.xml
│   ├── order.xml
│   └── product.xml
├── src/                         # Исходный код
│   ├── User/
│   │   ├── User.php             # Сущность
│   │   └── Repository.php       # Интерфейс
│   ├── Order/
│   │   ├── Order.php
│   │   └── Repository.php
│   └── Product/
│       ├── Product.php
│       └── Repository.php
├── var/
│   └── generated/               # Сгенерированные классы (.gitignore)
│       └── App/
│           ├── User/
│           │   ├── UserMapper.php
│           │   ├── UserDataAccess.php
│           │   ├── UserObjectConstructor.php
│           │   ├── UserRepository.php
│           │   └── UserRegistry.php
│           └── ...
├── tests/
├── composer.json
└── .gitignore
```

### Что добавить в .gitignore

```
var/generated/
```

> 💡 **Совет:** Генерация кода должна выполняться при каждом деплое.
> Включите `php bin/archetype codegen` в CI/CD pipeline.

---

## ⚡ OPcache

Archetype активно использует OPcache для сгенерированного кода. Рекомендуемые настройки:

```ini
; php.ini
opcache.enable=1
opcache.enable_cli=1
opcache.memory_consumption=256
opcache.max_accelerated_files=10000
opcache.validate_timestamps=0       ; В production
opcache.preload=/path/to/preload.php ; Опционально
```

> ⚠️ **Важно:** `validate_timestamps=0` требует перезапуска PHP-FPM при каждом деплое.
> В development используйте `validate_timestamps=1`.

---

## 🔧 SQL-логирование

Передайте callable в параметры подключения:

```php
$logger = function (
    string $kind,          // 'select', 'insert', 'update', 'delete'
    string $query,         // SQL-запрос
    ?array $bindValues,    // Привязанные значения
    string $connectionName, // Имя подключения
    ?float $durationMs     // Время выполнения (мс)
): void {
    echo "[{$kind}] {$query} ({$durationMs}ms)\n";
};

$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
    'logger'   => $logger,
]);
```

---

## 🔗 См. также

- [Быстрый старт](../tutorials/getting-started.md) — первые шаги
- [Архитектура](architecture.md) — как устроен Archetype
- [CLI-команды](cli-reference.md) — все флаги codegen
- [Главная](../index.md) — навигация по документации
