# Events / Dispatcher

Lifecycle-события Archetype для `UnitOfWork`: точки расширения вокруг flush-цикла, entity-операций и интеграции с PSR dispatcher.

## Lifecycle-события

Список событий задан в `Archetype\Event\Events`:

| Константа | Имя события | Args |
|----------|-------------|------|
| `Events::PRE_FLUSH` | `preFlush` | `FlushEventArgs` |
| `Events::ON_FLUSH` | `onFlush` | `FlushEventArgs` |
| `Events::POST_FLUSH` | `postFlush` | `FlushEventArgs` |
| `Events::PRE_INSERT` | `preInsert` | `EntityEventArgs` |
| `Events::POST_INSERT` | `postInsert` | `EntityEventArgs` |
| `Events::PRE_UPDATE` | `preUpdate` | `EntityEventArgs` |
| `Events::POST_UPDATE` | `postUpdate` | `EntityEventArgs` |
| `Events::PRE_REMOVE` | `preRemove` | `EntityEventArgs` |
| `Events::POST_REMOVE` | `postRemove` | `EntityEventArgs` |

## Payload объектов событий

### `EntityEventArgs`

```php
$args->getUnitOfWork();   // UnitOfWork
$args->getEntity();       // object
$args->getUpdateFields(); // ?array<string, bool>
```

`getUpdateFields()` актуален для update-сценариев partial update и может быть `null`.

### `FlushEventArgs`

```php
$args->getUnitOfWork();         // UnitOfWork
$args->getFlushOptions();       // FlushOptions
$args->getInsertCount();        // int
$args->getUpdateCount();        // int
$args->getRemoveCount();        // int
$args->getOrphanRemovalCount(); // int
$args->getPendingCount();       // int (сумма)
```

## EventManager API

`Archetype\Event\EventManager` предоставляет:

- `addEventListener(string|array $eventNames, callable|object $listener)`
- `removeEventListener(string|array $eventNames, callable|object $listener)`
- `addEventSubscriber(EventSubscriber $subscriber)`
- `removeEventSubscriber(EventSubscriber $subscriber)`
- `hasListeners(string $eventName): bool` — есть ли локальные listeners
- `shouldDispatch(string $eventName): bool` — есть ли локальные listeners или PSR dispatcher
- `dispatchEvent(string $eventName, object $eventArgs): void`
- `setPsrEventDispatcher(?EventDispatcherInterface $dispatcher): void`
- `getPsrEventDispatcher(): ?EventDispatcherInterface`

Ограничение имен событий при регистрации:
- имя должно соответствовать `^[a-zA-Z_][a-zA-Z0-9_]*$`;
- иначе выбрасывается `InvalidArgumentException`.

## Listener и Subscriber

### Callable listener

```php
use Archetype\Event\Events;
use Archetype\Event\EntityEventArgs;

$events->addEventListener(Events::POST_UPDATE, static function (EntityEventArgs $args): void {
    $entity = $args->getEntity();
    // ...
});
```

### Object listener

Если передан объект и у него есть метод с именем события, вызывается этот метод:

```php
final class AuditListener
{
    public function preInsert(\Archetype\Event\EntityEventArgs $args): void
    {
        // ...
    }
}

$events->addEventListener(\Archetype\Event\Events::PRE_INSERT, new AuditListener());
```

### Subscriber

```php
use Archetype\Event\EventSubscriber;
use Archetype\Event\Events;
use Archetype\Event\EntityEventArgs;

final class UserSubscriber implements EventSubscriber
{
    public function getSubscribedEvents(): array
    {
        return [Events::POST_UPDATE];
    }

    public function postUpdate(EntityEventArgs $args): void
    {
        // ...
    }
}
```

## Интеграция с UnitOfWork и EntityManager

### Через `UnitOfWork`

```php
use Archetype\Event\EventManager;
use Archetype\Mapper\UnitOfWork;

$events = new EventManager();
$uow = new UnitOfWork($mapperRegistry, $tx, eventManager: $events);
```

Или после создания:

```php
$uow->setEventManager($events);
$current = $uow->getEventManager();
```

### Через `EntityManager`

`EntityManager` проксирует эти методы в `UnitOfWork`:

```php
$entityManager->setEventManager($events);
$events = $entityManager->getEventManager();
```

## Порядок dispatch в flush

Стабильный порядок lifecycle dispatch:

1. `preFlush`
2. `onFlush`
3. `preInsert` / `preUpdate` / `preRemove`
4. DB-операции (`insert/update/orphan/remove`)
5. `postInsert` / `postUpdate` / `postRemove`
6. `postFlush`

Если после проверки изменений и работы слушателей очередь пуста, вызываются
`preFlush`, `onFlush` и `postFlush`. В этом случае `flush()` не открывает транзакцию.
Операции, добавленные в `preFlush` или `onFlush`, попадают в текущую запись.
После `onFlush` Unit of Work фиксирует состав очереди и маски полей для событий.
Например, если `preUpdate` добавит поле для записи, `postUpdate` получит ту же маску,
что и `preUpdate`. Обработчикам передаются те же экземпляры сущностей.
К моменту `postFlush` выполненная очередь уже отделена. Операции, добавленные
обработчиками после коммита или событиями `post*`, остаются до следующей записи.
Повторный вызов `flush()` до выхода из текущего вызова приводит к `LogicException`.
Для действий, зависящих от фиксации внешней транзакции, используйте
[обработчик после COMMIT](transactions.md#транзакции-в-unitofwork).

Отдельных lifecycle-событий для orphan-removal нет.

## Ошибки, rollback и retry

### Если flush завершился ошибкой

Если запись или фиксация собственной транзакции завершилась ошибкой, `flush()`
передаёт исключение вызывающему коду и пропускает события `post*`.
Ошибка обработчика после успешного коммита также прерывает `flush()`. Выполненные
записи сохраняются. События `post*` внутри внешней транзакции могут произойти
до её фиксации.

### Если сработал retry (`RetryPolicy`)

При retriable ошибке (`deadlock/serialization`) `UnitOfWork` повторяет DB-операции, но lifecycle-события dispatch-ятся один раз на весь `flush()` вызов:

- pre-события не дублируются на каждую retry-попытку;
- post-события вызываются один раз после успешного завершения flush.

## PSR-14 bridge

`EventManager` может дополнительно отправлять lifecycle-события в `Psr\EventDispatcher\EventDispatcherInterface`.

```php
use Archetype\Event\EventManager;

$events = new EventManager($psrDispatcher);
// или: $events->setPsrEventDispatcher($psrDispatcher);
```

В PSR dispatcher уходит `Archetype\Event\PsrLifecycleEvent`:

- `getName(): string` — имя lifecycle-события (`preUpdate`, `postFlush`, ...);
- `getArgs(): object` — исходный payload (`EntityEventArgs` или `FlushEventArgs`).

## Типовые сценарии: когда какое событие

### Аудит: кто какие сущности менял

Используйте `postInsert` / `postUpdate` / `postRemove` для записи аудит-лога
после успешного выполнения DB-операции.

```php
use Archetype\Event\Events;
use Archetype\Event\EntityEventArgs;

$events->addEventListener(Events::POST_INSERT, function (EntityEventArgs $args): void {
    $entity = $args->getEntity();
    $logger->info('INSERT', [
        'type' => $entity::class,
        'entity' => $entity,
    ]);
});

$events->addEventListener(Events::POST_UPDATE, function (EntityEventArgs $args): void {
    $entity = $args->getEntity();
    $fields = $args->getUpdateFields(); // ?array — какие поля обновились
    $logger->info('UPDATE', [
        'type' => $entity::class,
        'fields' => $fields ? array_keys($fields) : 'all',
    ]);
});
```

### Инвалидация кэша после flush

Используйте `postFlush` — он вызывается один раз после успешного завершения всех операций.

```php
use Archetype\Event\Events;
use Archetype\Event\FlushEventArgs;

$events->addEventListener(Events::POST_FLUSH, function (FlushEventArgs $args) use ($cache): void {
    if ($args->getInsertCount() + $args->getUpdateCount() + $args->getRemoveCount() > 0) {
        $cache->invalidateTag('products');
    }
});
```

### Валидация перед записью

Используйте `preInsert` / `preUpdate` для проверки бизнес-правил непосредственно перед DB-операцией.
Исключение в таком обработчике прерывает `flush()` до выполнения записи.
`transactional()` откатит открытую им транзакцию при выходе с исключением.

```php
use Archetype\Event\Events;
use Archetype\Event\EntityEventArgs;

$events->addEventListener(Events::PRE_INSERT, function (EntityEventArgs $args): void {
    $entity = $args->getEntity();
    if ($entity instanceof Order && empty($entity->customerName)) {
        throw new \DomainException('Order must have a customer name');
    }
});
```

### Подсчёт статистики flush

`onFlush` позволяет увидеть, что будет выполнено, до начала DB-операций.

```php
use Archetype\Event\Events;
use Archetype\Event\FlushEventArgs;

$events->addEventListener(Events::ON_FLUSH, function (FlushEventArgs $args): void {
    $metrics->gauge('uow.pending', $args->getPendingCount());
});
```

### Какое событие для чего — таблица

| Задача | Событие | Почему |
|--------|---------|--------|
| Аудит-лог | `postInsert` / `postUpdate` / `postRemove` | После успешной DB-операции |
| Инвалидация кэша | `postFlush` | Один раз после всех операций |
| Бизнес-валидация | `preInsert` / `preUpdate` | Исключение останавливает запись до SQL |
| Метрики/observability | `onFlush` / `postFlush` | Подсчёт pending/результатов |
| Модификация очереди | `preFlush` | До формирования операций |

## Ограничения и нюансы

1. Исключение в listener/subscriber не перехватывается `EventManager` и ломает текущий flush-path.
2. `hasListeners()` проверяет только локальные listeners/subscribers `EventManager`.
3. `UnitOfWork` dispatch-ит события если есть локальные listeners **или** подключён PSR dispatcher. PSR-only bridge работает без no-op заглушек.

## См. также

- [Unit of Work](unit-of-work.md)
- [Транзакции](transactions.md)
- [Ограничения](limitations.md)
- [Архитектура](architecture.md)
