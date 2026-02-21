# 🔄 Транзакции

`TransactionExecutor`, savepoints, retry и координация нескольких клиентов.

---

## 📋 Содержание

1. [TransactionExecutor и capabilities](#-transactionexecutor-и-capabilities)
2. [Базовый сценарий](#-базовый-сценарий)
3. [Вложенные транзакции и savepoints](#-вложенные-транзакции-и-savepoints)
4. [RetryPolicy](#-retrypolicy)
5. [ClientRegistry::withTransaction](#-clientregistrywithtransaction)
6. [Транзакции в UnitOfWork](#-транзакции-в-unitofwork)
7. [Ограничения](#-ограничения)

---

## 🎯 TransactionExecutor и capabilities

Базовый контракт транзакций:

```php
interface TransactionExecutor
{
    public function beginTransaction(): bool;
    public function commit(): bool;
    public function rollBack(): bool;
    public function getName(): string;
    public function getLevel(): int;
}
```

Проверка поддержки реальных транзакций:

```php
use Archetype\Database\TransactionCapabilitiesProvider;

$tx = $clients->get('default')->getTransactionManager();

if ($tx instanceof TransactionCapabilitiesProvider && !$tx->supportsTransactions()) {
    throw new RuntimeException('Executor does not support real DB transactions');
}
```

Важно:
- PDO-исполнители поддерживают транзакции.
- HTTP-клиент использует `NoopTransactionExecutor('http')` и возвращает `supportsTransactions() === false`.

---

## 🔧 Базовый сценарий

```php
$tx = $clients->get('default')->getTransactionManager();

if (!$tx->beginTransaction()) {
    throw new RuntimeException('beginTransaction failed');
}

try {
    $userMapper->insertUser($user);
    $orderMapper->insertOrder($order);

    if (!$tx->commit()) {
        throw new RuntimeException('commit failed');
    }
} catch (\Throwable $e) {
    $tx->rollBack();
    throw $e;
}
```

`getLevel()` возвращает текущую глубину вложенности.

---

## 🔗 Вложенные транзакции и savepoints

Для `PdoTransactionExecutor` вложенность реализована через savepoints:

- `level = 0 -> 1`: `BEGIN`
- `level > 1`: `SAVEPOINT sp_<name>_<level>`
- nested `commit()`: `RELEASE SAVEPOINT ...`
- nested `rollBack()`: `ROLLBACK TO SAVEPOINT ...`

Пример:

```php
$tx->beginTransaction();   // BEGIN (level=1)
$tx->beginTransaction();   // SAVEPOINT ... (level=2)

$tx->rollBack();           // ROLLBACK TO SAVEPOINT ... (level=1)
$tx->commit();             // COMMIT (level=0)
```

Если executor не поддерживает savepoints, nested rollback откатывает внешнюю транзакцию целиком.

---

## 🔁 RetryPolicy

`RetryPolicy` управляет повтором при retriable-ошибках (SQLSTATE/driver code).

### Конструктор по умолчанию

| Параметр | Значение по умолчанию |
|----------|------------------------|
| `maxRetries` | `0` |
| `baseDelayMs` | `0` |
| `maxDelayMs` | `0` |
| `jitter` | `0.0` |
| `sqlStates` | `['40001', '40P01']` |
| `driverCodes` | `['1205', '1213']` |

### Фабрика для deadlock-сценариев

```php
use Archetype\Database\RetryPolicy;

$policy = RetryPolicy::forDeadlocks(
    maxRetries: 2,
    baseDelayMs: 50,
    maxDelayMs: 1000,
    jitter: 0.2,
);
```

Алгоритм задержки: экспоненциальный backoff + jitter.

---

## 🌐 ClientRegistry::withTransaction

Координированная транзакция по нескольким клиентам:

```php
$result = $clients->withTransaction(['default', 'analytics'], function (array $txClients) {
    $default = $txClients['default'];
    $analytics = $txClients['analytics'];

    // ...
    return true;
});
```

Поведение:
1. `beginTransaction()` на всех клиентах;
2. выполнение callback;
3. `commit()` на всех клиентах;
4. при исключении - `rollBack()` на всех.

`withTransaction` использует `CompositeTransactionManager` и является best-effort координацией, не 2PC.
При ошибке commit части клиентов возможен partial commit.

---

## 💾 Транзакции в UnitOfWork

По умолчанию `UnitOfWork` создаётся с безопасной retry-политикой:

```php
RetryPolicy::forDeadlocks(
    maxRetries: 1,
    baseDelayMs: 0,
    maxDelayMs: 0,
    jitter: 0.0,
)
```

Отключить retry можно так:

```php
$uow->setRetryPolicy(null);
```

Если executor явно сообщает `supportsTransactions() === false`, транзакционные сценарии (`flush` в per-flush режиме, `transactional`, bulk-операции с транзакцией) завершатся `RuntimeException`.

---

## ⚠️ Ограничения

- `withTransaction(...)` не гарантирует атомарность между разными источниками данных.
- Поведение nested rollback зависит от поддержки savepoint в конкретном executor.
- Для детальной настройки `ClientRegistry` смотрите `configuration.md`.

---

## 🔗 См. также

- [Unit of Work](unit-of-work.md)
- [Расширенная конфигурация](configuration.md)
- [Архитектура](architecture.md)
- [Главная](../index.md)
