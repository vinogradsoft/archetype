# 💾 Unit of Work

Unit of Work (UoW) отслеживает изменения сущностей и выполняет их в одной транзакции.
Все операции явные — нет неявного change-tracking.

---

## 📋 Содержание

1. [Обзор](#-обзор)
2. [Создание UoW](#-создание-uow)
3. [add / insert — новые сущности](#-add--insert--новые-сущности)
4. [persist / update — обновление](#-persist--update--обновление)
5. [remove / delete — удаление](#-remove--delete--удаление)
6. [flush — выполнение изменений](#-flush--выполнение-изменений)
7. [clear — очистка](#-clear--очистка)
8. [snapshot / markDirty — change-tracking](#-snapshot--markdirty--change-tracking)
9. [attach / merge — управление identity](#-attach--merge--управление-identity)
10. [removeOrphans — удаление сирот](#-removeorphans--удаление-сирот)
11. [Retry-политика](#-retry-политика)
12. [Порядок операций при flush](#-порядок-операций-при-flush)
13. [Полный пример](#-полный-пример)

---

## 🎯 Обзор

UoW реализует паттерн [Unit of Work](https://martinfowler.com/eaaCatalog/unitOfWork.html)
с ключевыми отличиями:

| Свойство | Описание |
|----------|----------|
| **Явная регистрация** | Нет неявного отслеживания изменений — вы явно вызываете `add()`, `persist()`, `remove()` |
| **Генерация вместо рефлексии** | Порядок операций определяется на этапе codegen, а не в рантайме |
| **Контракт WriteGraphMapper** | UoW работает с мапперами через единый интерфейс, без `method_exists` |
| **Транзакционность** | `flush()` оборачивает все операции в одну транзакцию |

---

## 🔧 Создание UoW

```php
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use App\User\User;
use App\User\UserRegistry;
use App\Order\Order;
use App\Order\OrderRegistry;

// 1. ClientRegistry — подключения к БД
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

// 2. MapperRegistry — реестр мапперов (lazy-фабрики)
$mapperRegistry = new MapperRegistry([
    User::class  => fn() => UserRegistry::create($clients),
    Order::class => fn() => OrderRegistry::create($clients),
]);

// 3. TransactionExecutor — управление транзакциями
$client = $clients->get('default');
$tx = $client->getTransactionManager();

// 4. Создаём UoW
$uow = new UnitOfWork($mapperRegistry, $tx);
```

### Конструктор UoW

```php
public function __construct(
    MapperRegistry $mapperRegistry,
    TransactionExecutor $transactionExecutor,
    ?RetryPolicy $retryPolicy = null
)
```

| Параметр | Описание |
|----------|----------|
| `$mapperRegistry` | Реестр мапперов для всех типов сущностей |
| `$transactionExecutor` | Управление транзакциями (из `$client->getTransactionManager()`) |
| `$retryPolicy` | Опциональная политика повторов при deadlock |

---

## ➕ add / insert — новые сущности

Регистрирует сущность для вставки в БД:

```php
$user = new User();
$user->email = 'alice@example.com';
$user->name = 'Alice';

$uow->add($user);       // или
$uow->insert($user);    // алиас
```

> 💡 `add()` и `insert()` — синонимы. Используйте то, что читается лучше.

**Для `idStrategy="generated"`:**
- ID может быть `null` до вставки
- После `flush()` маппер установит сгенерированный ID в сущность

**Для `idStrategy="assigned"`:**
- ID должен быть задан до `add()`

---

## ✏️ persist / update — обновление

Регистрирует сущность для обновления:

```php
$user = $userMapper->getUser(1);
$user->name = 'Alice Updated';

$uow->persist($user);   // или
$uow->update($user);    // алиас
```

> 💡 `persist()` и `update()` — синонимы.

### Поведение persist

| Ситуация | Результат |
|----------|-----------|
| Сущность с ID | Регистрируется для UPDATE |
| Сущность без ID | Ошибка |
| Сущность без ID + `persistMissingId="insert"` | Регистрируется для INSERT |

> ⚠️ **Важно:** `persist()` не делает неявный INSERT для detached-сущностей.
> Используйте `add()` явно.

### persistMissingId

Если в XML указано `persistMissingId="insert"` при `idStrategy="generated"`,
то `persist()` без ID трактуется как INSERT:

```xml
<resultMap id="UserMap" type="App\User\User"
           idStrategy="generated"
           persistMissingId="insert"
           insert="insertUser" update="updateUser">
  ...
</resultMap>
```

```php
$user = new User();
$user->email = 'bob@example.com';
$uow->persist($user);  // OK — трактуется как add()
$uow->flush();
echo $user->id;         // Сгенерированный ID
```

---

## 🗑️ remove / delete — удаление

Регистрирует сущность для удаления:

```php
$user = $userMapper->getUser(1);
$uow->remove($user);    // или
$uow->delete($user);    // алиас
```

---

## ⚡ flush — выполнение изменений

Выполняет все зарегистрированные операции в одной транзакции:

```php
$uow->flush();
```

### Что происходит при flush

1. `beginTransaction()`
2. **INSERT** — все `add()`-сущности, отсортированные по межагрегатному порядку
3. **UPDATE** — все `persist()`-сущности
4. **orphanRemoval** — удаление сирот (если зарегистрированы)
5. **DELETE** — все `remove()`-сущности, отсортированные в обратном порядке
6. `commit()`
7. `clear()` — очистка очередей

При ошибке: `rollback()` → retry (если настроена RetryPolicy) → исключение.

---

## 🧹 clear — очистка

Очищает все очереди операций без выполнения:

```php
$uow->clear();
```

> 💡 `clear()` также вызывается автоматически после успешного `flush()`.

---

## 📸 snapshot / markDirty — change-tracking

Archetype по умолчанию не отслеживает изменения. Но вы можете включить opt-in
change-tracking через `snapshot()` и `markDirty()`:

### snapshot — сохранение снимка

```php
$user = $userMapper->getUser(1);
$uow->snapshot($user);  // Сохраняем текущее состояние полей
```

### markDirty — регистрация изменений

**Без указания полей** (auto-diff со snapshot):

```php
$user->name = 'Updated';
$uow->markDirty($user);  // Сравнивает с snapshot, находит изменения
$uow->flush();            // UPDATE только если есть реальные отличия
```

**С явным списком полей** (всегда выполняет update):

```php
$uow->markDirty($user, ['email', 'name']);
$uow->flush();  // UPDATE с partial-update по указанным полям
```

### Поведение markDirty

| Ситуация | Результат |
|----------|-----------|
| Есть snapshot, нет полей | Сравнивает со snapshot; пропускает если нет изменений |
| Есть snapshot, есть поля | Выполняет partial-update по указанным полям |
| Нет snapshot, нет полей | Считается изменённой, полный update |
| Нет snapshot, есть поля | Partial-update по указанным полям |

### Partial-update в XML

Для partial-update используйте динамический `<set>` с проверками `fields`:

```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
    <if test="fields.name">name = #{user.name},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

```php
$uow->markDirty($user, ['email', 'name']);
$uow->flush();
// Сгенерированный SQL: UPDATE users SET email = ?, name = ? WHERE id = ?
```

---

## 🔗 attach / merge — управление identity

### attach — регистрация detached-сущности

Добавляет сущность в Identity Map без записи в БД:

```php
$uow->attach($user);
```

| Ситуация | Результат |
|----------|-----------|
| Ключ свободен | Сущность добавлена в Identity Map |
| По ключу уже есть другой объект | Ошибка |

### merge — объединение с managed-сущностью

Возвращает управляемый экземпляр:

```php
$managed = $uow->merge($user);
```

| Ситуация | Результат |
|----------|-----------|
| По ключу уже есть объект | Возвращается existing |
| Ключ свободен | Текущий объект регистрируется, возвращается он же |

---

## 🔄 removeOrphans — удаление сирот

Явное удаление элементов из owned-коллекции:

```php
// Удалить конкретные элементы
$uow->removeOrphans($user, 'projects', [$project1, $project2]);

// Удалить все элементы по владельцу
$uow->removeOrphansByOwner($user, 'projects');
```

> 💡 Работает только для `<collection ownership="owned" orphanRemoval="true">`.

---

## 🔁 Retry-политика

UoW может повторить `flush()` при deadlock или serialization failure:

```php
use Archetype\Database\RetryPolicy;

// Фабричный метод для типичных deadlock-сценариев
$policy = RetryPolicy::forDeadlocks(
    maxRetries: 2,
    baseDelayMs: 50,
    maxDelayMs: 1000,
    jitter: 0.2
);

$uow = new UnitOfWork($mapperRegistry, $tx, $policy);
```

### Или установить позже

```php
$uow->setRetryPolicy($policy);
```

### Кастомная политика

```php
$policy = new RetryPolicy(
    maxRetries: 3,
    baseDelayMs: 100,
    maxDelayMs: 5000,
    jitter: 0.3,
    sqlStates: ['40001', '40P01'],     // SQLSTATE коды
    driverCodes: [1205, 1213],          // MySQL deadlock/timeout
);
```

### Параметры RetryPolicy

| Параметр | По умолчанию | Описание |
|----------|-------------|----------|
| `maxRetries` | 0 | Максимум повторов |
| `baseDelayMs` | 0 | Базовая задержка (мс) |
| `maxDelayMs` | 0 | Максимальная задержка (мс) |
| `jitter` | 0.0 | Случайный разброс (0.0-1.0) |
| `sqlStates` | `['40001', '40P01']` | SQLSTATE для retry |
| `driverCodes` | `[1205, 1213]` | Коды драйвера для retry |

### Алгоритм задержки

Exponential backoff: `delay = baseDelayMs * 2^attempt + random(jitter)`

> ⚠️ **Важно:** Если `flush()` содержит внешние эффекты (HTTP-запросы),
> повторы могут привести к дубликатам. Включайте retry осознанно.

---

## 📊 Порядок операций при flush

### Внутри транзакции

```
1. INSERT (отсортированы по межагрегатному порядку: зависимости первыми)
2. UPDATE
3. orphanRemoval
4. DELETE (обратный порядок: зависимые удаляются первыми)
```

### Межагрегатный порядок

Порядок генерируется на этапе codegen (класс `AggregateOrder`):
- Если `Order` ссылается на `User` → `User` вставляется раньше
- При удалении — обратный порядок: `Order` удаляется раньше `User`

```php
// Устанавливается автоматически через сгенерированный AggregateOrder
$mapperRegistry->setAggregateOrder([
    User::class  => 0,  // Вставляется первым
    Order::class => 1,  // Вставляется вторым
]);
```

### Порядок внутри графа (owned-связи)

Для owned-связей порядок фиксирован атрибутом `insertOrder`:
- `insertOrder="before"` — child вставляется до parent
- `insertOrder="after"` — child вставляется после parent (по умолчанию)
- Delete — обратный порядок относительно insert

---

## 🎯 Полный пример

```php
<?php
use Archetype\Database\ClientRegistry;
use Archetype\Database\RetryPolicy;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use App\User\User;
use App\User\UserRegistry;
use App\Order\Order;
use App\Order\OrderRegistry;

// --- Настройка ---

$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$mapperRegistry = new MapperRegistry([
    User::class  => fn() => UserRegistry::create($clients),
    Order::class => fn() => OrderRegistry::create($clients),
]);

$client = $clients->get('default');
$tx = $client->getTransactionManager();
$policy = RetryPolicy::forDeadlocks(maxRetries: 2);

$uow = new UnitOfWork($mapperRegistry, $tx, $policy);

// --- Получаем маппер для чтения ---
$userMapper = UserRegistry::create($clients);

// --- Операции ---

// Создание
$newUser = new User();
$newUser->email = 'alice@example.com';
$newUser->name = 'Alice';
$uow->add($newUser);

// Обновление
$existingUser = $userMapper->getUser(1);
$existingUser->name = 'Bob Updated';
$uow->persist($existingUser);

// Удаление
$oldUser = $userMapper->getUser(99);
$uow->remove($oldUser);

// Выполнение в транзакции
$uow->flush();

// ID нового пользователя установлен
echo "Новый пользователь: {$newUser->id}\n";
```

---

## 🔗 См. также

- [Первое CRUD-приложение](../tutorials/first-crud.md) — базовые операции
- [Архитектура](architecture.md) — WriteGraphMapper контракт
- [Транзакции](transactions.md) — TransactionExecutor, savepoints
- [XML-маппинг](xml-mapping.md) — resultMap с insert/update/delete
- [Частичные обновления](../cookbook/partial-updates.md) — markDirty с полями
- [Главная](../index.md) — навигация по документации
