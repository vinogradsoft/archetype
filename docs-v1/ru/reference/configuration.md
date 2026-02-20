# ⚙️ Расширенная конфигурация

Настройка ClientRegistry, PDO-параметры, HTTP-клиент, транзакции по нескольким клиентам.

---

## 📋 Содержание

1. [ClientRegistry](#-clientregistry)
2. [PostgreSQL](#-postgresql)
3. [MySQL/MariaDB](#-mysqlmariadb)
4. [PDO-параметры](#-pdo-параметры)
5. [HTTP-клиент](#-http-клиент)
6. [withTransaction](#-withtransaction)
7. [Ленивая инициализация](#-ленивая-инициализация)

---

## 🏗️ ClientRegistry

Центральный реестр подключений. Все клиенты создаются лениво — соединение устанавливается при первом обращении.

```php
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();
```

### API

| Метод | Описание |
|-------|----------|
| `registerPdoPg(string $name, array $params)` | PostgreSQL через PDO |
| `registerPdoMy(string $name, array $params)` | MySQL/MariaDB через PDO |
| `registerHttp(string $name, array $httpCfg)` | HTTP-клиент |
| `register(string $name, Closure $factory)` | Произвольная фабрика |
| `get(string $name): Client` | Получить клиент (lazy создание) |
| `has(string $name): bool` | Проверить наличие |
| `names(): string[]` | Список зарегистрированных имён |
| `withTransaction(string[] $names, callable $fn)` | Транзакция по нескольким клиентам |

---

## 🐘 PostgreSQL

```php
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'port'     => 5432,
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
    'sslmode'  => 'prefer',

    // Опциональные
    'logger'               => $logger,
    'statement_cache_size'  => 256,
    'emulate_prepares'      => false,
]);
```

### Параметры подключения

| Параметр | Обязательный | Описание |
|----------|:---:|----------|
| `host` | ✅ | Хост БД |
| `dbname` | ✅ | Имя базы данных |
| `username` | ✅ | Пользователь |
| `password` | ✅ | Пароль |
| `port` | | Порт (по умолчанию 5432) |
| `sslmode` | | SSL: `disable`, `prefer`, `require` |

---

## 🐬 MySQL/MariaDB

```php
$clients->registerPdoMy('mysql', [
    'host'     => '127.0.0.1',
    'port'     => 3306,
    'dbname'   => 'myapp',
    'username' => 'root',
    'password' => 'root',
    'charset'  => 'utf8mb4',

    // Опциональные
    'logger'               => $logger,
    'statement_cache_size'  => 256,
    'emulate_prepares'      => false,
]);
```

### Параметры подключения

| Параметр | Обязательный | Описание |
|----------|:---:|----------|
| `host` | ✅ | Хост БД |
| `dbname` | ✅ | Имя базы данных |
| `username` | ✅ | Пользователь |
| `password` | ✅ | Пароль |
| `port` | | Порт (по умолчанию 3306) |
| `charset` | | Кодировка (по умолчанию `utf8mb4`) |

---

## 🔧 PDO-параметры

### Общие параметры для PDO-клиентов

| Параметр | Тип | По умолчанию | Описание |
|----------|-----|:---:|----------|
| `logger` | callable | null | SQL-логгер |
| `statement_cache_size` | int | 128 | Размер кэша prepared statement |
| `statement_cache` | bool | true | Вкл/выкл кэш |
| `emulate_prepares` | bool | false | PDO::ATTR_EMULATE_PREPARES |

### PDO-опции по умолчанию

Archetype устанавливает:

```php
PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION
PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
PDO::ATTR_EMULATE_PREPARES   => false
```

### Переопределение PDO-опций

Через ключ `db_options`:

```php
$clients->registerPdoPg('default', [
    // ...
    'db_options' => [
        PDO::ATTR_TIMEOUT => 5,
    ],
]);
```

Через ключ `db_attributes`:

```php
$clients->registerPdoPg('default', [
    // ...
    'db_attributes' => [
        PDO::ATTR_TIMEOUT => 5,
    ],
]);
```

### emulate_prepares

Управляет `PDO::ATTR_EMULATE_PREPARES`:

```php
'emulate_prepares' => false   // native prepare (по умолчанию)
'emulate_prepares' => true    // emulated prepare
```

**Когда включать emulated:**
- Некоторые драйверы/хосты не поддерживают native prepare
- Нужно выполнить несколько statement в одном вызове

**Рекомендация:** оставлять `false` (native) для безопасности и производительности.

---

## 🌐 HTTP-клиент

Для микросервисной архитектуры — маппинг на REST API:

```php
$clients->registerHttp('users-api', [
    'base_uri' => 'https://users-api.internal',
    'headers' => [
        'Accept' => 'application/json',
        'X-Service' => 'orders',
    ],
]);
```

### С OAuth2 (Client Credentials)

```php
$clients->registerHttp('users-api', [
    'base_uri' => 'https://users-api.internal',
    'oauth' => [
        'token_url'     => 'https://auth.internal/oauth/token',
        'client_id'     => 'orders-service',
        'client_secret' => 'secret',
        'extra_form'    => [
            'scope'    => 'users:read',
            'audience' => 'https://users-api.internal',
        ],
    ],
]);
```

### Параметры HTTP

| Параметр | Обязательный | Описание |
|----------|:---:|----------|
| `base_uri` | ✅ | Базовый URL API |
| `headers` | | Заголовки по умолчанию |
| `logger` | | Логгер запросов |
| `oauth` | | OAuth2 конфигурация |

### Параметры OAuth2

| Параметр | Обязательный | Описание |
|----------|:---:|----------|
| `token_url` | ✅ | URL для получения токена |
| `client_id` | ✅ | ID клиента |
| `client_secret` | ✅ | Секрет клиента |
| `extra_form` | | Доп. параметры (scope, audience) |

Токен кэшируется и обновляется автоматически при истечении.

---

## 🔗 withTransaction

Координированная транзакция по нескольким клиентам:

```php
$result = $clients->withTransaction(['default', 'analytics'], function (array $clients) {
    $pgClient = $clients['default'];
    $analyticsClient = $clients['analytics'];

    // Обе БД в транзакции
    // ...

    return $result;
});
```

### Поведение

1. `beginTransaction()` на каждом клиенте
2. Выполнение `$fn`
3. `commit()` на каждом клиенте
4. При ошибке — `rollBack()` на всех

> ⚠️ Это **best-effort**, а не настоящий 2PC. Если commit одного клиента прошёл, а второго — нет, атомарности между БД не будет. Для критичных сценариев используйте outbox pattern или Saga.

---

## 🔄 Ленивая инициализация

Все клиенты создаются **лениво** — подключение устанавливается только при первом `get()`:

```php
$clients->registerPdoPg('default', [...]);  // Подключения нет
$clients->registerPdoPg('analytics', [...]);  // Подключения нет

$client = $clients->get('default');  // Подключение установлено
// analytics — всё ещё не подключён
```

### Произвольная фабрика

```php
$clients->register('custom', function (): Client {
    // Произвольная логика создания клиента
    return new PdoClient($access, $logger, $cacheSize);
});
```

---

## 🔗 См. также

- [Установка](installation.md) — базовая настройка
- [SQL-логирование](logging.md) — настройка логгера
- [Транзакции](transactions.md) — TransactionExecutor
- [Главная](../index.md) — навигация
