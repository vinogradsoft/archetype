# ⚙️ Расширенная конфигурация

Настройка `ClientRegistry`: PDO, HTTP, read/write split и multi-client transaction.

---

## 📋 Содержание

1. [ClientRegistry](#-clientregistry)
2. [Read/Write split (`registerReadWrite`)](#-readwrite-split-registerreadwrite)
3. [PostgreSQL](#-postgresql)
4. [MySQL/MariaDB](#-mysqlmariadb)
5. [PDO-параметры](#-pdo-параметры)
6. [HTTP-клиент](#-http-клиент)
7. [withTransaction](#-withtransaction)
8. [Ленивая инициализация](#-ленивая-инициализация)

---

## 🏗️ ClientRegistry

```php
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();
```

### API

| Метод | Описание |
|-------|----------|
| `register(string $name, callable $factory)` | Произвольная lazy-фабрика |
| `registerPdoPg(string $name, array $params)` | PostgreSQL PDO |
| `registerPdoMy(string $name, array $params)` | MySQL/MariaDB PDO |
| `registerHttp(string $name, array $httpCfg)` | HTTP-клиент |
| `registerReadWrite(string $name, string $primaryName, ?string $replicaName = null, float $stickySeconds = 1.0)` | Read/write split клиент |
| `registerProvider(ClientProviderInterface $provider)` | Подключить custom provider |
| `registerUsingProvider(string $providerKey, string $name, array $params)` | Регистрировать клиент через provider |
| `providerNames(): string[]` | Список ключей provider-ов |
| `get(string $name): Client` | Получить клиент |
| `has(string $name): bool` | Проверить наличие |
| `names(): string[]` | Все зарегистрированные имена |
| `withTransaction(string[] $names, callable $fn)` | Координированная транзакция по нескольким клиентам |

---

## 🔀 Read/Write split (`registerReadWrite`)

`registerReadWrite` создаёт логический клиент, который маршрутизирует операции:
- `select`/`selectStream` → replica (если доступна);
- `insert`/`update`/`delete` → primary.

```php
$clients->registerPdoPg('default_primary', [
    'host' => 'db-primary.example.com',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$clients->registerPdoPg('default_replica', [
    'host' => 'db-replica.example.com',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$clients->registerReadWrite(
    name: 'default',
    primaryName: 'default_primary',
    replicaName: 'default_replica',
    stickySeconds: 1.5
);
```

### Поведение sticky-after-write

- После любого write (`insert/update/delete`) чтения временно идут в primary.
- Окно sticky задаётся `stickySeconds` (по умолчанию `1.0`).
- `stickySeconds <= 0` отключает sticky.
- Если `replicaName` не задан, чтения всегда идут в primary.
- Внутри транзакции (`getLevel() > 0`) чтения всегда идут в primary.

---

## 🐘 PostgreSQL

```php
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'port' => 5432,
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
    'sslmode' => 'prefer',
]);
```

| Параметр | Обязательный | Описание |
|----------|:---:|----------|
| `host` | ✅ | Хост |
| `dbname` | ✅ | База |
| `username` | ✅ | Пользователь |
| `password` | ✅ | Пароль |
| `port` | | Порт |
| `sslmode` | | `disable`/`prefer`/`require` |

---

## 🐬 MySQL/MariaDB

```php
$clients->registerPdoMy('mysql', [
    'host' => '127.0.0.1',
    'port' => 3306,
    'dbname' => 'myapp',
    'username' => 'root',
    'password' => 'root',
    'charset' => 'utf8mb4',
]);
```

| Параметр | Обязательный | Описание |
|----------|:---:|----------|
| `host` или `unix_socket` | ✅ | TCP host или Unix socket |
| `dbname` | ✅ | База |
| `username` | ✅ | Пользователь |
| `password` | ✅ | Пароль |
| `port` | | Порт (для host) |
| `charset` | | Кодировка |

---

## 🔧 PDO-параметры

| Параметр | Тип | По умолчанию | Описание |
|----------|-----|:---:|----------|
| `logger` | `callable` | `null` | SQL-логгер |
| `statement_cache_size` | `int` | `128` | Размер statement cache (`>= 0`) |
| `statement_cache` | `bool` | `true` | Быстрое включение/выключение cache |
| `emulate_prepares` | `bool\|string` | `false` | Управляет `PDO::ATTR_EMULATE_PREPARES` |
| `returning_mode` / `returningMode` | `off\|auto\|on` | `auto` | Политика `RETURNING` capability |
| `strict_capabilities` / `strictCapabilities` | `bool` | `true` | Строгая проверка возможностей драйвера |
| `db_options` | `array` | `[]` | PDO options |
| `db_attributes` | `array` | `[]` | Доп. PDO attributes |

PDO options по умолчанию:

```php
PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
PDO::ATTR_EMULATE_PREPARES => false
```

Пример override:

```php
$clients->registerPdoPg('default', [
    // ...
    'db_options' => [
        PDO::ATTR_TIMEOUT => 5,
    ],
]);
```

---

## 🌐 HTTP-клиент

```php
$clients->registerHttp('users-api', [
    'base_uri' => 'https://users-api.example.com',
    'headers' => [
        'Accept' => 'application/json',
    ],
]);
```

С OAuth2 client credentials:

```php
$clients->registerHttp('users-api', [
    'base_uri' => 'https://users-api.example.com',
    'oauth' => [
        'token_url' => 'https://auth.example.com/oauth/token',
        'client_id' => 'orders-service',
        'client_secret' => 'secret',
        'extra_form' => ['scope' => 'users:read'],
    ],
]);
```

Ключевые параметры:

| Параметр | Описание |
|----------|----------|
| `base_uri` | Базовый URL (обязательно) |
| `headers` | Заголовки по умолчанию |
| `logger` | Логгер HTTP-вызовов |
| `transport` / `http_client` | Кастомный транспорт |
| `oauth` | OAuth2-конфигурация |
| `allow_private_network` | Явно разрешить private IP / loopback |
| `strict_dns_resolution` / `strictDnsResolution` | Падать, если DNS не резолвится |
| `host_allowlist` | Разрешённые host-ы (array или CSV-строка) |

---

## 🔗 withTransaction

```php
$result = $clients->withTransaction(['default', 'analytics'], function (array $txClients) {
    // ...
    return true;
});
```

Поведение:
1. `beginTransaction()` для каждого клиента;
2. вызов callback;
3. `commit()` для каждого клиента;
4. при ошибке — `rollBack()` на всех.

> ⚠️ Это best-effort coordination, не 2PC.

---

## 🔄 Ленивая инициализация

Клиенты создаются при первом `get()`:

```php
$clients->registerPdoPg('default', [...]);   // соединения ещё нет
$client = $clients->get('default');          // соединение создано
```

Кастомная фабрика:

```php
$clients->register('custom', function (): \Archetype\Database\Client {
    // custom client factory
    throw new \RuntimeException('not implemented');
});
```

---

## 🔗 См. также

- [Чтение с реплик](../cookbook/read-replicas.md)
- [Транзакции](transactions.md)
- [SQL-логирование](logging.md)
- [Главная](../index.md)
