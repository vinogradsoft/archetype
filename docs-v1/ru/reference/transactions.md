# 🔄 Транзакции

TransactionExecutor, savepoints, retry-политика и координация нескольких подключений.

---

## 📋 Содержание

1. [TransactionExecutor](#-transactionexecutor)
2. [Базовое использование](#-базовое-использование)
3. [Вложенные транзакции (savepoints)](#-вложенные-транзакции-savepoints)
4. [RetryPolicy](#-retrypolicy)
5. [ClientRegistry.withTransaction](#-clientregistrywithtransaction)
6. [Транзакции и UoW](#-транзакции-и-uow)

---

## 🎯 TransactionExecutor

Интерфейс для управления транзакциями:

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

Получение экземпляра:

```php
$client = $clients->get('default');
$tx = $client->getTransactionManager();
```

---

## 🔧 Базовое использование

```php
$tx = $clients->get('default')->getTransactionManager();

$tx->beginTransaction();
try {
    $userMapper->insertUser($user);
    $orderMapper->insertOrder($order);
    $tx->commit();
} catch (\Throwable $e) {
    $tx->rollBack();
    throw $e;
}
```

---

## 🔗 Вложенные транзакции (savepoints)

`PdoTransactionExecutor` поддерживает вложенные транзакции через savepoints:

```php
$tx->beginTransaction();       // BEGIN
    $tx->beginTransaction();   // SAVEPOINT sp_1
    try {
        // опасная операция
        $tx->commit();         // RELEASE SAVEPOINT sp_1
    } catch (\Throwable $e) {
        $tx->rollBack();       // ROLLBACK TO SAVEPOINT sp_1
    }
$tx->commit();                 // COMMIT
```

### Уровень вложенности

```php
echo $tx->getLevel(); // 0 — нет транзакции
$tx->beginTransaction();
echo $tx->getLevel(); // 1
$tx->beginTransaction();
echo $tx->getLevel(); // 2
```

---

## 🔁 RetryPolicy

Автоматический повтор при deadlock / serialization failure:

```php
use Archetype\Database\RetryPolicy;

// Фабричный метод для типичных сценариев
$policy = RetryPolicy::forDeadlocks(
    maxRetries: 2,
    baseDelayMs: 50,
    maxDelayMs: 1000,
    jitter: 0.2
);
```

### Кастомная политика

```php
$policy = new RetryPolicy(
    maxRetries: 3,
    baseDelayMs: 100,
    maxDelayMs: 5000,
    jitter: 0.3,
    sqlStates: ['40001', '40P01'],    // serialization failure, deadlock (PG)
    driverCodes: [1205, 1213],         // lock wait timeout, deadlock (MySQL)
);
```

### Параметры

| Параметр | По умолчанию | Описание |
|----------|-------------|----------|
| `maxRetries` | 0 | Максимальное число повторов |
| `baseDelayMs` | 0 | Базовая задержка между повторами (мс) |
| `maxDelayMs` | 0 | Максимальная задержка (мс) |
| `jitter` | 0.0 | Случайный разброс (0.0–1.0) |
| `sqlStates` | `['40001', '40P01']` | SQLSTATE коды для retry |
| `driverCodes` | `[1205, 1213]` | Коды драйвера для retry |

### Алгоритм задержки

Exponential backoff: `delay = min(baseDelayMs * 2^attempt, maxDelayMs) ± jitter`

### Методы

```php
$policy->shouldRetry($exception, $attempt);  // Нужен ли повтор?
$policy->isRetriable($exception);            // Подходит ли ошибка?
$policy->delayMs($attempt);                  // Задержка для попытки
```

---

## 🌐 ClientRegistry.withTransaction

Координация транзакций нескольких клиентов:

```php
$clients->withTransaction(['default', 'analytics'], function ($clients) {
    // Оба клиента в транзакции
    $default = $clients->get('default');
    $analytics = $clients->get('analytics');
    // ...
});
// commit обоих при успехе, rollback при ошибке
```

> ⚠️ **Важно:** Это не распределённая транзакция (2PC). При ошибке commit
> одного клиента другой уже может быть зафиксирован.

---

## 💾 Транзакции и UoW

UoW автоматически управляет транзакциями при `flush()`:

```php
$uow = new UnitOfWork($mapperRegistry, $tx);

$uow->add($user);
$uow->persist($order);
$uow->flush();
// beginTransaction → INSERT → UPDATE → commit
// При ошибке: rollback → retry (если есть policy)
```

### С RetryPolicy

```php
$uow = new UnitOfWork($mapperRegistry, $tx, $policy);
// или
$uow->setRetryPolicy($policy);

$uow->add($user);
$uow->flush(); // При deadlock — автоматический повтор
```

---

## 🔗 См. также

- [Unit of Work](unit-of-work.md) — flush, порядок операций
- [Архитектура](architecture.md) — компоненты системы
- [Установка](installation.md) — настройка ClientRegistry
- [Главная](../index.md) — навигация
