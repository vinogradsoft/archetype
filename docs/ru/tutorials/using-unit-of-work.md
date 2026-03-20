# 💾 Использование Unit of Work

Пошаговое руководство по Unit of Work: как управлять изменениями нескольких сущностей в одной транзакции.

**Задача:** научиться собирать несколько `insert/update/delete` в один `flush()` и понимать границы транзакций.

**Минимальный рецепт:** `MapperRegistry` (write-graph мапперы) + `TransactionManager`, затем `add/persist/remove` и `flush()`.

**Пререквизиты:** для сущностей настроен write-graph (в `resultMap` указаны `insert/update/delete` statement'ы), и выполнен `codegen`.

**Ожидаемый результат:** вы выполняете несколько операций так, что они проходят “всё или ничего” в одной транзакции.

Если вы собираете пример в один файл-скрипт — не забудьте `require __DIR__ . '/vendor/autoload.php';`.

---

## 📋 Содержание

1. [Зачем нужен Unit of Work](#-зачем-нужен-unit-of-work)
2. [Настройка](#-настройка)
3. [Создание сущностей (add)](#-создание-сущностей-add)
4. [Обновление сущностей (persist)](#-обновление-сущностей-persist)
5. [Удаление сущностей (remove)](#-удаление-сущностей-remove)
6. [flush и транзакции](#-flush-и-транзакции)
7. [Пакетная обработка](#-пакетная-обработка)
8. [transactional(...)](#-transactional)
9. [snapshot и markDirty](#-snapshot-и-markdirty)
10. [Каскадные операции (owned)](#-каскадные-операции-owned)
11. [Типичные ошибки](#-типичные-ошибки)

---

## 🎯 Зачем нужен Unit of Work

Без UoW каждый вызов маппера — отдельная операция. Если вы создаёте пользователя
и заказ, а на втором INSERT произойдёт ошибка — первый останется в БД:

```php
// Без UoW — нет транзакции между операциями
$userMapper->insertUser($user);   // ✅ выполнен
$orderMapper->insertOrder($order); // ⚠️ ошибка — user уже в БД!
```

Unit of Work решает эту проблему:

```php
// С UoW — одна транзакция
$uow->add($user);
$uow->add($order);
$uow->flush(); // Всё в одной транзакции: или всё, или ничего
```

---

## 🔧 Настройка

```php
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use App\User\User;
use App\User\UserRegistry;
use App\Order\Order;
use App\Order\OrderRegistry;

// 1. Подключение к БД
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

// 2. Реестр мапперов — lazy-фабрики для каждого типа сущности
$mapperRegistry = new MapperRegistry([
    User::class  => fn() => UserRegistry::create($clients),
    Order::class => fn() => OrderRegistry::create($clients),
]);

// 3. Получаем менеджер транзакций
$client = $clients->get('default');
$tx = $client->getTransactionManager();

// 4. Создаём UoW
$uow = new UnitOfWork($mapperRegistry, $tx);
```

> 💡 MapperRegistry принимает массив `[ClassName => callable]`.
> Callable вызывается лениво при первом обращении к маппер.

---

## ➕ Создание сущностей (add)

```php
$user = new User();
$user->email = 'alice@example.com';
$user->name = 'Alice';

$uow->add($user);
// Эквивалентно: $uow->insert($user);
```

Вы можете добавить несколько сущностей:

```php
$user1 = new User();
$user1->email = 'alice@example.com';
$user1->name = 'Alice';

$user2 = new User();
$user2->email = 'bob@example.com';
$user2->name = 'Bob';

$uow->add($user1);
$uow->add($user2);

// Ничего ещё не записано в БД!
// Всё произойдёт при flush()
```

---

## ✏️ Обновление сущностей (persist)

```php
// Сначала читаем через маппер
$userMapper = UserRegistry::create($clients);
$user = $userMapper->getUser(1);

// Изменяем
$user->name = 'Alice Updated';

// Регистрируем для обновления
$uow->persist($user);
// Эквивалентно: $uow->update($user);
```

> ⚠️ `persist()/update()` требуют ID.  
> Исключение: если в XML `resultMap` включен `persistMissingId="insert"` (и `idStrategy="generated"`), объект без ID попадёт в insert.

### Частичное обновление (partial-update)

Если маппер поддерживает partial-update, можно обновить только нужные поля:

```php
$uow->markDirty($user, ['name', 'email']);
$uow->flush();
// SQL: UPDATE users SET name = ?, email = ? WHERE id = ?
```

---

## 🗑️ Удаление сущностей (remove)

```php
$user = $userMapper->getUser(99);
$uow->remove($user);
```

---

## ⚡ flush и транзакции

`flush()` выполняет накопленные операции в порядке:

1. INSERT
2. UPDATE
3. orphanRemoval
4. DELETE

По умолчанию `flush()` использует режим `FlushOptions::perFlush()`.

```php
$uow->add($newUser);
$uow->persist($updatedUser);
$uow->remove($deletedUser);

$uow->flush();
// 1. BEGIN TRANSACTION
// 2. INSERT INTO users ... (newUser)
// 3. UPDATE users ... (updatedUser)
// 4. DELETE FROM users ... (deletedUser)
// 5. COMMIT
```

### FlushOptions

```php
use Archetype\Mapper\FlushOptions;

$uow->flush(FlushOptions::joinExisting());      // использовать внешнюю tx, если она открыта
$uow->flush(FlushOptions::withoutTransaction()); // без begin/commit
$uow->flush(FlushOptions::fastSingleStatement()); // fast-path: один DML без явной транзакции
```

Примечания:
- `joinExisting()` открывает транзакцию только если внешней транзакции нет (уровень `0`).
- `fastSingleStatement()` сработает только если в очереди ровно одна операция (insert/update/delete), нет orphan-removal, и вы не внутри транзакции.

### При ошибке

```php
try {
    $uow->flush();
} catch (\Throwable $e) {
    // Если UoW открывал транзакцию сам (perFlush), он сделает rollback.
    // Если вы в внешней транзакции (joinExisting), rollback должен сделать внешний код.
    echo "Ошибка: " . $e->getMessage();
}
```

### После flush

После успешного `flush()` очереди автоматически очищаются.
Можно начинать новый цикл:

```php
$uow->flush(); // Первый цикл

// Новый цикл
$uow->add($anotherUser);
$uow->flush(); // Второй цикл
```

---

## 📦 Пакетная обработка

Для потоковой записи удобно комбинировать `flushEvery(...)` и `flushPending(...)`:

```php
use Archetype\Mapper\FlushOptions;

foreach ($users as $user) {
    $uow->persist($user);
    $uow->flushEvery(100, FlushOptions::joinExisting());
}
$uow->flushPending(FlushOptions::joinExisting());
```

Есть и batch-API:

```php
$uow->persistAll(
    entities: $users,
    bulkOperation: null, // или callback для bulk-пути
    bulkThreshold: 200,
    flushEvery: 100
);
```

```php
$uow->removeAll(
    entities: $usersToDelete,
    bulkOperation: null,
    bulkThreshold: 200,
    flushEvery: 100
);
```

---

## 🔒 transactional(...)

```php
$result = $uow->transactional(function (UnitOfWork $inner) use ($user): string {
    $inner->persist($user);
    return 'ok';
});
```

Поведение:

- UoW открывает транзакцию.
- Выполняет callback.
- Делает `flush(FlushOptions::joinExisting())`.
- Коммитит транзакцию.
- При исключении делает rollback и пробрасывает ошибку.

Примечание про `RetryPolicy`: retry применяется к `flush()` только когда UoW сам управляет транзакцией (`FlushOptions::perFlush()`).
Внутри `transactional()` по умолчанию используется `FlushOptions::joinExisting()`, и retry не выполняется.

---

## 📸 snapshot и markDirty

### Автоматический dirty-checking

По умолчанию `flush()` автоматически обнаруживает изменённые сущности.
Если сущность загружена через маппер (snapshot снимается автоматически),
достаточно просто мутировать и вызвать `flush()`:

```php
$user = $userMapper->getUser(1);

$user->name = 'Alice Updated';

$uow->flush(); // markDirty() не нужен — изменения обнаружатся автоматически
// UPDATE users SET name = ? WHERE id = ?
```

Если ничего не изменилось, UPDATE не выполняется.

### Ручной режим

Для точного контроля можно по-прежнему использовать `snapshot()` + `markDirty()`:

```php
$uow->snapshot($user);

$user->name = 'Alice Updated';
$uow->markDirty($user); // посчитает diff от snapshot

$uow->flush();
```

Явный partial-update:

```php
$uow->markDirty($user, ['name', 'email']);
$uow->flush();
```

### Отключение auto-detect для batch

В batch-сценариях автоматический скан можно отключить:

```php
$uow->setAutoDetectChanges(false);
// Теперь markDirty() обязателен
```

---

## 🏠 Каскадные операции (owned)

Если в XML описана связь `ownership="owned"`, каскадные операции выполняются автоматически:

```php
$uow->add($userWithPosts);
$uow->flush();
// insert owner + insert children

$uow->remove($userWithPosts);
$uow->flush();
// delete children + delete owner
```

```xml
<resultMap id="UserMap" type="App\User\User"
           insert="insertUser" delete="deleteUser">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <collection property="posts"
              resultMap="PostMap"
              columnPrefix="post_"
              ownership="owned"
              orphanRemoval="true"/>
</resultMap>
```

Удаление сирот:

```php
$uow->removeOrphans($user, 'posts', [$oldPost1, $oldPost2]);
$uow->flush();
```

```php
$uow->removeOrphansByOwner($user, 'posts');
$uow->flush();
```

---

## ⚠️ Типичные ошибки

### 1. Забыли вызвать flush()

```php
$uow->add($user);
// Забыли $uow->flush() — ничего не записано в БД!
```

### 2. persist() без ID

```php
$user = new User();
$uow->persist($user); // RuntimeException, если в маппинге не разрешен persistMissingId="insert"
// Для новых сущностей используйте add()/insert()
```

### 3. Некорректный размер batch

```php
$uow->flushEvery(0); // InvalidArgumentException: batchSize must be >= 1
```

### 4. Не зарегистрировали сущность в MapperRegistry

Если тип сущности не зарегистрирован, UoW не сможет найти write-graph mapper:

```php
$mapperRegistry = new MapperRegistry([
    User::class => fn() => UserRegistry::create($clients),
    // Order::class => ... забыли
]);
```

Исправление: добавьте все типы, которые планируете писать через UoW, в `MapperRegistry`.

### 5. Нет write-graph в resultMap (insert/update/delete)

UoW пишет не “магией”, а через statement'ы, указанные в `resultMap`.
Убедитесь, что у `resultMap` заданы нужные операции:

```xml
<resultMap id="UserMap" type="App\\User\\User"
           insert="insertUser" update="updateUser" delete="deleteUser">
  ...
</resultMap>
```

### 6. joinExisting() и rollback “снаружи”

Если вы используете `FlushOptions::joinExisting()` внутри внешней транзакции, то при ошибке rollback делает внешний код.
Если вы хотите, чтобы UoW сам управлял границами, используйте `FlushOptions::perFlush()` (по умолчанию).

---

## 🔜 Что дальше?

| Тема | Описание |
|------|----------|
| [Unit of Work (Reference)](../reference/unit-of-work.md) | Полный API: snapshot, markDirty, attach, merge |
| [Транзакции](../reference/transactions.md) | Savepoints, RetryPolicy |
| [Частичные обновления](../cookbook/partial-updates.md) | markDirty с полями |

---

## 🔗 См. также

- [Работа с отношениями](working-with-relations.md) — association, collection
- [Первое CRUD-приложение](first-crud.md) — базовые операции
- [Главная](../index.md) — навигация по документации
