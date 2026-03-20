# 🔄 Транзакции

`TransactionExecutor`, savepoints, retry и координация нескольких клиентов.

---

## 📋 Содержание

1. [TransactionExecutor и capabilities](#-transactionexecutor-и-capabilities)
2. [Когда применять](#-когда-применять)
3. [Базовый сценарий](#-базовый-сценарий)
4. [Вложенные транзакции и savepoints](#-вложенные-транзакции-и-savepoints)
5. [RetryPolicy](#-retrypolicy)
6. [ClientRegistry::withTransaction](#-clientregistrywithtransaction)
7. [Транзакции в UnitOfWork](#-транзакции-в-unitofwork)
8. [Ограничения](#-ограничения)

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

## 🧭 Когда применять

Транзакции полезны не только “для двух INSERT-ов”:

- Гарантировать атомарность нескольких изменений: “всё или ничего”.
- Защититься от гонок и частичных записей при ошибках.
- Построить корректный write-путь для агрегатов (UoW) и связанных сущностей.
- Сделать безопасный apply схемы: или применили весь набор statements, или откатили.

### Пример из жизни

Сценарий: пользователь оформляет заказ.
- Нужно создать заказ, списать лимит/баланс, записать историю изменений.
- При сбое на любой стадии нельзя оставлять “половину” данных.

Транзакция даёт базовую гарантию:
- либо все DML применились и `COMMIT`,
- либо при ошибке `ROLLBACK`, и БД не увидела промежуточного состояния.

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

Если executor не поддерживает savepoints:
- nested `beginTransaction/commit` работает как логическая вложенность (меняется только `level`);
- nested `rollBack()` откатывает внешнюю транзакцию целиком.

Заметки по безопасности:
- Не пишите код, который “надеется откатить только внутреннюю часть”, если вы не уверены, что executor поддерживает savepoints.
- Не глотайте исключения: при rollback внешней транзакции состояние может быть уже потеряно.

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

Заметки по безопасности:
- Retry безопасен только для операций, которые корректно повторять. Если внутри “транзакции” есть внешние побочные эффекты (HTTP вызовы, отправка писем, запись в сторонние системы), retry может продублировать их.
- На практике: ретраить стоит только чистые DB-операции, которые либо целиком откатываются, либо идемпотентны по контракту данных.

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

Заметки по безопасности:
- Используйте `withTransaction` только если вы понимаете риск partial commit (это не распределённая транзакция).
- Если нужна строгая атомарность между источниками данных, она достигается на уровне архитектуры (outbox/saga/идемпотентность), а не через “композитный commit”.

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
