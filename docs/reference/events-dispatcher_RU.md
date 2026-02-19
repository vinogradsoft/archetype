# Events / Dispatcher (RU)

Archetype поддерживает Doctrine-like lifecycle events через `EventManager`.

## Что есть в v1

- `Archetype\Event\EventManager`
- `Archetype\Event\EventSubscriber`
- `Archetype\Event\Events`
- `Archetype\Event\EntityEventArgs`
- `Archetype\Event\FlushEventArgs`
- `Archetype\Event\PsrLifecycleEvent` (для PSR bridge)

События:
- `preFlush`
- `onFlush`
- `postFlush`
- `preInsert`
- `postInsert`
- `preUpdate`
- `postUpdate`
- `preRemove`
- `postRemove`

## Подключение

```php
<?php

use Archetype\Event\EventManager;
use Archetype\Event\Events;
use Archetype\Mapper\UnitOfWork;

$events = new EventManager();

$events->addEventListener(Events::POST_FLUSH, static function ($args): void {
    // post-flush hook
});

$uow = new UnitOfWork($registry, $tx, eventManager: $events);
```

Через `EntityManager`:

```php
<?php

$entityManager->setEventManager($events);
```

## PSR-14 bridge (опционально)

`EventManager` может прокидывать lifecycle события в `Psr\EventDispatcher\EventDispatcherInterface`.
Это bridge поверх внутреннего API (внутренние события остаются основным контрактом).

```php
<?php

use Archetype\Event\EventManager;
use Archetype\Mapper\UnitOfWork;
use Psr\EventDispatcher\EventDispatcherInterface;

/** @var EventDispatcherInterface $psrDispatcher */
$events = new EventManager($psrDispatcher);

$uow = new UnitOfWork($registry, $tx, eventManager: $events);
```

В PSR dispatcher уходит `Archetype\Event\PsrLifecycleEvent`:
- `getName(): string` — имя lifecycle события (`preFlush`, `postUpdate`, ...)
- `getArgs(): object` — исходные args (`EntityEventArgs` или `FlushEventArgs`)

## Порядок dispatch в flush

Базовый порядок:
1. `preFlush`
2. `onFlush`
3. `preInsert/preUpdate/preRemove`
4. DB operations
5. `postInsert/postUpdate/postRemove`
6. `postFlush`

Если flush падает с rollback, `post*` события не диспатчатся.

При retry (`RetryPolicy`) `pre*` и `post*` lifecycle events диспатчатся один раз на успешный flush-call, а не на каждую retry-попытку.

## Listener и Subscriber

`addEventListener(...)` принимает:
- callable listener (`function (EntityEventArgs|FlushEventArgs $args): void`)
- object listener (вызывается метод с именем события, например `postUpdate(...)`)

`addEventSubscriber(...)` принимает объект с `getSubscribedEvents(): list<string>`.
