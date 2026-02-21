# 💾 Unit of Work

`UnitOfWork` отслеживает очередь изменений и применяет их в контролируемом порядке.
В Archetype нет неявного change-tracking: вы явно регистрируете операции.

---

## 📋 Содержание

1. [Создание UoW](#-создание-uow)
2. [Регистрация операций](#-регистрация-операций)
3. [Batch API: `persistAll` / `removeAll`](#-batch-api-persistall--removeall)
4. [`flush`, `flushEvery`, `flushPending`](#-flush-flushevery-flushpending)
5. [`FlushOptions` и транзакционные режимы](#-flushoptions-и-транзакционные-режимы)
6. [`transactional(...)`](#-transactional)
7. [Change-tracking: `snapshot` / `markDirty`](#-change-tracking-snapshot--markdirty)
8. [Identity-операции: `attach` / `merge`](#-identity-операции-attach--merge)
9. [Orphan removal](#-orphan-removal)
10. [Retry-политика](#-retry-политика)
11. [Порядок операций при flush](#-порядок-операций-при-flush)
12. [Контракт `WriteGraphMapper`](#-контракт-writegraphmapper)

---

## 🔧 Создание UoW

```php
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use App\User\User;
use App\User\UserRegistry;

$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$mapperRegistry = new MapperRegistry([
    User::class => fn() => UserRegistry::create($clients),
]);

$tx = $clients->get('default')->getTransactionManager();
$uow = new UnitOfWork($mapperRegistry, $tx);
```

Сигнатура конструктора:

```php
public function __construct(
    MapperRegistry $mapperRegistry,
    TransactionExecutor $transactionExecutor,
    ?RetryPolicy $retryPolicy = null,
    ?EventManager $eventManager = null
)
```

Важно по умолчанию:
- если `retryPolicy` не передан, используется `RetryPolicy::forDeadlocks(maxRetries: 1, ...)`;
- это означает один повтор при deadlock/serialization-failure.

---

## ➕ Регистрация операций

### Новые сущности

```php
$uow->add($user);
$uow->insert($user); // алиас add()
```

### Обновление

```php
$uow->persist($user);
$uow->update($user); // алиас persist()
```

`persist()/update()` требуют заполненный ID.
Исключение: если для resultMap policy `persistMissingId="insert"`, тогда объект без ID трактуется как insert.

### Удаление

```php
$uow->remove($user);
```

Для удаления в `UnitOfWork` используйте `remove(...)`.

### Служебные методы

```php
$pending = $uow->pendingCount();
$uow->clear();
```

- `pendingCount()` возвращает размер очереди (`new + dirty + removed + orphans`).
- `clear()` очищает очереди без записи в БД.

---

## 📦 Batch API: `persistAll` / `removeAll`

Сигнатуры:

```php
persistAll(
    iterable $entities,
    ?callable $bulkOperation = null,
    int $bulkThreshold = 50,
    int $flushEvery = 100,
    ?FlushOptions $flushOptions = null
): int

removeAll(
    iterable $entities,
    ?callable $bulkOperation = null,
    int $bulkThreshold = 50,
    int $flushEvery = 100,
    ?FlushOptions $flushOptions = null
): int
```

Поведение:
- без `bulkOperation`: UoW регистрирует объекты по одному, делает промежуточный flush по `flushEvery`, затем финальный flush;
- с `bulkOperation` и если `count(entities) >= bulkThreshold`: вызывается callback bulk-пути, обычная очередь UoW для этих сущностей не используется;
- оба метода возвращают количество обработанных сущностей.

Пример с bulk callback:

```php
$uow->persistAll(
    entities: $users,
    bulkOperation: function (array $items): void {
        // например, вызов custom bulk-метода репозитория
        // $userMapper->bulkUpsert($items);
    },
    bulkThreshold: 200,
    flushEvery: 100,
    flushOptions: FlushOptions::perFlush()
);
```

---

## ⚡ `flush`, `flushEvery`, `flushPending`

```php
$uow->flush();
```

Дополнительные режимы:

```php
$didFlush = $uow->flushEvery(100); // true, если pending >= 100
$didFlush = $uow->flushPending();  // true, если pending > 0
```

- `flushEvery(batchSize)` кидает `InvalidArgumentException`, если `batchSize < 1`.
- `flushPending()` удобен для финального доброса очереди.

---

## 🧾 `FlushOptions` и транзакционные режимы

Доступные фабрики:

```php
use Archetype\Mapper\FlushOptions;

FlushOptions::perFlush();            // default
FlushOptions::joinExisting();
FlushOptions::withoutTransaction();
FlushOptions::fastSingleStatement();
```

Смысл режимов:
- `perFlush`: UoW сам открывает/коммитит транзакцию.
- `joinExisting`: если внешняя транзакция уже открыта (`tx level > 0`), UoW не создаёт новую.
- `withoutTransaction`: выполнять операции без begin/commit.
- `fastSingleStatement`: оптимизация для одного DML в очереди (если mapper поддерживает fast-path).

Пример:

```php
$uow->flush(FlushOptions::joinExisting());
```

---

## 🔒 `transactional(...)`

```php
$result = $uow->transactional(function (UnitOfWork $txUow) use ($user): string {
    $txUow->persist($user);
    return 'ok';
});
```

Поведение:
- всегда открывает транзакцию;
- выполняет callback;
- вызывает `flush()` c `FlushOptions::joinExisting()` (если опции явно не переданы);
- коммитит транзакцию;
- при ошибке делает rollback и пробрасывает исключение.

---

## 📸 Change-tracking: `snapshot` / `markDirty`

```php
$uow->snapshot($user);
$user->name = 'Alice Updated';
$uow->markDirty($user);
$uow->flush();
```

Режимы `markDirty`:

```php
$uow->markDirty($user);                  // diff от snapshot (если он есть)
$uow->markDirty($user, ['email', 'name']); // явный partial-update
```

Нюансы:
- при явном списке полей UoW валидирует allowlist из маппера (`updateFieldsAllowlist`);
- если mapper не поддерживает field-update, явные поля вызовут ошибку на flush;
- без snapshot объект считается изменённым и пойдёт в update.

---

## 🔗 Identity-операции: `attach` / `merge`

```php
$uow->attach($detached);
$managed = $uow->merge($detached);
```

Требование: mapper должен реализовывать `AttachMergeMapper`, иначе будет `RuntimeException`.

---

## 🧹 Orphan removal

```php
$uow->removeOrphans($owner, 'projects', [$project1, $project2]);
$uow->removeOrphansByOwner($owner, 'projects');
```

- имя relation валидируется (идентификатор `^[a-zA-Z_][a-zA-Z0-9_]*$`);
- фактическое удаление происходит во время `flush()`.

---

## 🔁 Retry-политика

```php
use Archetype\Database\RetryPolicy;

$policy = RetryPolicy::forDeadlocks(
    maxRetries: 2,
    baseDelayMs: 50,
    maxDelayMs: 1000,
    jitter: 0.2
);

$uow->setRetryPolicy($policy);
```

Статистика повторов:

```php
$stats = $uow->retryStats();
$uow->resetRetryStats();
```

Возвращается:

```php
['lastFlushRetries' => int, 'totalRetries' => int]
```

---

## 📊 Порядок операций при flush

Внутри flush порядок фиксирован:

1. INSERT (`insertGraph`)
2. UPDATE (`updateGraph`)
3. orphan removal
4. DELETE (`deleteGraph`)

Сортировка по агрегатам берётся из `MapperRegistry::sortForInsert/sortForDelete`.

---

## 🧩 Контракт `WriteGraphMapper`

`UnitOfWork` работает только через контракт `WriteGraphMapper`.
Минимально используются методы:

- `insertGraph`, `updateGraph`, `deleteGraph`
- `removeOrphans`, `removeOrphansByOwner`
- `extractId`, `identityType`, `persistMissingIdPolicy`
- `snapshotEntity`, `supportsFieldUpdate`, `updateFieldsAllowlist`

Это позволяет UoW не опираться на `method_exists` и работать через единый API генерации.

---

## 🔗 См. также

- [Транзакции](transactions.md)
- [Identity Map](identity-map.md)
- [Частичные обновления](../cookbook/partial-updates.md)
- [XML-маппинг](xml-mapping.md)
- [Главная](../index.md)
