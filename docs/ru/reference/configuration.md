# Расширенная конфигурация

Настройка `ClientRegistry`: PDO, HTTP, read/write split и multi-client transaction.

## ClientRegistry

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

Фабрика должна вернуть `Client`. Реестр запоминает результат только после успешного создания. При цикле в зависимостях исключение показывает цепочку имён.

Повторная регистрация клиента сбрасывает его экземпляр и зависимые клиенты, включая `registerReadWrite`. Следующий `get()` соберёт их заново. Уже выданные ссылки останутся прежними. Во время создания зависимого клиента или открытой транзакции на затронутом соединении замена запрещена.

Используйте повторную регистрацию для замены подключения к тому же источнику данных. Для переключения на другую БД или другого арендатора создайте новые реестры клиентов и мапперов и выделите отдельное пространство имён кеша.

## Read/Write split (`registerReadWrite`)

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

- После успешного `insert`, `update` или `delete` в режиме autocommit окно начинается сразу. В транзакции отсчёт начинается после внешнего `commit`.
- Ошибка SQL и откат записи не продлевают окно. После отката к точке сохранения учитываются только записи, оставшиеся в транзакции.
- Если окно включено и задана реплика, для записи в транзакции нужен `TransactionHookExecutor` на primary. Без него клиент отклонит запись до SQL.
- Окно sticky задаётся `stickySeconds` (по умолчанию `1.0`).
- `stickySeconds <= 0` отключает sticky.
- Если `replicaName` не задан, чтения всегда идут в primary.
- Внутри транзакции (`getLevel() > 0`) чтения всегда идут в primary.

## PostgreSQL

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
| `host` | Да | Хост |
| `dbname` | Да | База |
| `username` | Да | Пользователь |
| `password` | Да | Пароль |
| `port` | | Порт |
| `sslmode` | | `disable`/`prefer`/`require` |

## MySQL/MariaDB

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
| `host` или `unix_socket` | Да | TCP host или Unix socket |
| `dbname` | Да | База |
| `username` | Да | Пользователь |
| `password` | Да | Пароль |
| `port` | | Порт (для host) |
| `charset` | | Кодировка |

## PDO-параметры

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

Режим подготовки запросов для PostgreSQL и MySQL выбирается при создании
соединения. По умолчанию запрос готовит сервер. Значение `emulate_prepares`
имеет приоритет над `db_options[PDO::ATTR_EMULATE_PREPARES]`. Допустимы
`true`, `false` и их строковые формы, в том числе `on`, `off`, `1`, `0`.
Нераспознанное значение вызывает `InvalidArgumentException` до подключения.
Атрибуты из `db_attributes` применяются последними. В `db_options` и `db_attributes` оставляйте `PDO::ERRMODE_EXCEPTION` и `PDO::FETCH_ASSOC`. Другие режимы обработки ошибок и выборки строк клиент отклоняет до подключения.

`PdoClient` привязывает целые числа, логические значения и `null` с соответствующим типом PDO. Строки и числа с плавающей точкой передаются как `PDO::PARAM_STR`. Для явного типа используйте пару `[$value, $type]`. Допустимы `int`, `bool`, `string`, `null`, `stream` и соответствующие константы PDO. Неизвестный тип или массив другой формы вызывает `InvalidArgumentException`.

Открытый поток передаётся как `PDO::PARAM_LOB`. Клиент один раз считывает остаток потока с текущей позиции в память и повторно использует эти байты для всех вхождений параметра в данном вызове. Перед повторным вызовом перемотайте поток или откройте его заново. Учитывайте размер данных при выборе лимита памяти. При закрытии курсора клиент освобождает привязки `PDO::PARAM_LOB` перед возвратом выражения в кеш. Если драйвер не позволяет освободить привязку, клиент пропускает кеширование этого выражения.

В MySQL и MariaDB одно имя можно использовать в запросе несколько раз.
Передайте значение один раз, включая тип PDO, если он задан.

```php
$rows = $client->select(
    'SELECT id FROM tasks WHERE owner_id = :user OR reviewer_id = :user',
    ['user' => [$userId, PDO::PARAM_INT]]
);
```

`PdoClient` строит план привязки при подготовке выражения. Все повторения получают
значение текущего вызова. Для запроса с повторениями клиент проверяет полноту набора
параметров до исполнения. Поддерживаются именованные ключи `user` и `:user`.
Ключ кеша включает итоговый SQL до переименования повторов. У драйвера
`pdo_mysql` он также учитывает типы привязок по параметрам. Строки и `null`
используют общую запись. Для `PDO::PARAM_INT`, `PDO::PARAM_BOOL` и других
типов клиент хранит отдельные выражения. Это защищает от числового
сравнения текстового ключа после запроса с целым числом. План вытесняется
вместе с выражением.

Для обычного запроса важен набор именованных ключей. Например, массивы
`['id' => 1, 'name' => 'A']` и `['name' => null, 'id' => 2]` используют одно
свободное выражение. Все значения и их типы задаются заново. Ключ со значением
`null` считается переданным. Если ключ убрали, добавили или заменили, клиент
готовит новое выражение, чтобы PDO не подставил значение из прошлого вызова.
Смена написания `id` на `:id` тоже меняет ключ. У позиционных параметров важен
порядок. Для плана с повторениями клиент проверяет все позиции при каждом
исполнении.

`selectStream()` берёт выражение из [общего кеша свободных запросов](performance.md#1-statement-cache-pdo-client).
При отключённом кеше параметризованный запрос готовится заново при каждом вызове.

PDO options по умолчанию:

```php
$defaults = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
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

## HTTP-клиент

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

## withTransaction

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

> **Важно.** Это best-effort coordination, не 2PC.

## Ленивая инициализация

Клиенты создаются при первом `get()`:

```php
$clients->registerPdoPg('default', $params); // регистрация фабрики
$client = $clients->get('default');          // создание клиента
```

Реестр создаёт клиент при первом вызове `get()` и повторно возвращает его для того же имени. Встроенные фабрики не удерживают реестр после освобождения последней ссылки на него. Если клиент остаётся у приложения, он продолжит работать. Отпустите также репозитории и мапперы, когда завершите работу с подключением.

Пользовательская фабрика вызывается без аргументов. Чтобы сразу освободить подключения в долгоживущем процессе, избегайте циклических ссылок на сам реестр внутри фабрики или логгера.

```php
$clients->register('custom', static function (): \Archetype\Database\Client {
    // custom client factory
    throw new \RuntimeException('not implemented');
});
```

## См. также

- [Чтение с реплик](../cookbook/read-replicas.md)
- [Транзакции](transactions.md)
- [SQL-логирование](logging.md)
- [Главная](../index.md)
