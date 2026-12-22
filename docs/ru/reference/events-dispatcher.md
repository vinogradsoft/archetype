# События Unit of Work

[Справочник](README.md) · [Сохранение изменений](unit-of-work.md) · [Транзакции](transactions.md)

До записи вы хотите проверить адрес пользователя. После записи — посчитать, сколько профилей изменилось. А когда транзакция окончательно подтверждена, нужно уведомить другую часть приложения. Это три разных момента. Ключевой вопрос при выборе события — может ли база ещё откатить изменения.

| Задача | Когда выполнять |
|---|---|
| Добавить связанную операцию в текущую очередь | `preFlush` или `onFlush` |
| Оценить объём ожидающей работы | `onFlush` |
| Проверить объект перед записью | `preInsert`, `preUpdate` или `preRemove` |
| Зарегистрировать выполнение операции над объектом | `postInsert`, `postUpdate` или `postRemove` |
| Получить счётчики всего вызова `flush()` | `postFlush` |
| Выполнить действие после подтверждения внешней транзакции | [`addAfterCommitCallback()`](transactions.md#обработчики-завершения-транзакции) на исполнителе транзакции |

## В каком порядке вызываются обработчики

Возьмём маппер и [`users-db.php`](../tutorials/first-crud.md#данные-для-следующих-уроков) из примера CRUD. Обновим одно имя и дважды вызовем `flush()`. Во второй раз ничего менять не будем.

### `events.php`

```php
<?php
declare(strict_types=1);

use App\User\User;
use App\User\UserRegistry;
use Archetype\Event\EntityEventArgs;
use Archetype\Event\EventManager;
use Archetype\Event\Events;
use Archetype\Event\FlushEventArgs;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

[$db, $clients] = require __DIR__ . '/users-db.php';
$registry = new MapperRegistry([
    User::class => static fn(SessionContext $context) => UserRegistry::create($clients, $context),
]);
$events = new EventManager();

foreach ([Events::PRE_FLUSH, Events::ON_FLUSH, Events::POST_FLUSH] as $name) {
    $events->addEventListener($name, static function (FlushEventArgs $args) use ($name): void {
        echo $name, ' / ', $args->getPendingCount(), PHP_EOL;
    });
}
foreach ([Events::PRE_UPDATE, Events::POST_UPDATE] as $name) {
    $events->addEventListener($name, static function (EntityEventArgs $args) use ($name): void {
        echo $name, ' / ', $args->getEntity()::class, PHP_EOL;
    });
}

$work = new UnitOfWork($registry, $db->getTransactionManager(), eventManager: $events);
$user = $registry->getMapper(User::class)->getUser(7) ?? throw new RuntimeException('Missing Alex');
$user->name = 'Alex Lee';
$work->flush();
$work->flush();
```

Выполните `php events.php`.

```text
preFlush / 1
onFlush / 1
preUpdate / App\User\User
postUpdate / App\User\User
postFlush / 1
preFlush / 0
onFlush / 0
postFlush / 0
```

Первый `flush()` обнаружил новое имя до вызова `preFlush`. В `postFlush` видно, сколько операций было в этой записи, хотя выполненная очередь уже отделена. Второй вызов сообщил о пустой очереди. События отдельного объекта ему не понадобились, транзакция для записи не открывалась.

Эти события относятся к `UnitOfWork`. При прямом вызове `updateUser()` у маппера такого цикла нет.

## Список событий

Константы объявлены в `Archetype\Event\Events`.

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

### Какие данные видит обработчик

`EntityEventArgs` передаёт объект и контекст записи. Маска `getUpdateFields()` содержит имена полей при частичном обновлении. При полном обновлении она может быть равна `null`.

```php
$args->getUnitOfWork();   // ChangeTracker
$args->getEntity();       // object
$args->getUpdateFields(); // ?array<string, bool>
```

У `FlushEventArgs` есть счётчики вставок, обновлений, удалений и удаления дочерних записей. `getPendingCount()` возвращает их сумму. Это число операций в очереди. С одним объектом маппер может выполнить несколько SQL-запросов.

```php
$args->getUnitOfWork();         // ChangeTracker
$args->getFlushOptions();       // FlushOptions
$args->getInsertCount();        // int
$args->getUpdateCount();        // int
$args->getRemoveCount();        // int
$args->getOrphanRemovalCount(); // int
$args->getPendingCount();       // int (сумма)
```

## Как остановить запись до SQL

Добавьте этот обработчик в `events.php` перед первым вызовом `flush()`. Если вместо `'Alex Lee'` присвоить пустую строку, до `UPDATE` дело не дойдёт.

```php
$events->addEventListener(Events::PRE_UPDATE, static function (EntityEventArgs $args): void {
    $user = $args->getEntity();
    if ($user instanceof User && trim($user->name) === '') {
        throw new DomainException('Name is required');
    }
});
```

`EventManager` передаёт исключение вызывающему коду. Внутри `transactional()` исключение, вышедшее из переданной функции, приведёт к откату. Для записи автора и времени изменения в самой таблице посмотрите [пример аудита](../cookbook/audit-logging.md).

## Когда удобнее класс

Функции достаточно для одного действия. Если обработчику нужны зависимости или он реагирует на несколько событий, можно вынести его в отдельный класс. Подписчик сам сообщает, на какие события подписан.

```php
use Archetype\Event\EventSubscriber;

final class UpdateCounter implements EventSubscriber
{
    public int $updates = 0;

    public function getSubscribedEvents(): array
    {
        return [Events::POST_UPDATE];
    }

    public function postUpdate(EntityEventArgs $args): void
    {
        ++$this->updates;
    }
}

$counter = new UpdateCounter();
$events->addEventSubscriber($counter);
```

Если подписаться до первого `flush()` в нашем примере, после двух вызовов `$counter->updates` будет равен единице. Для снятия подписки передайте тот же экземпляр в `$events->removeEventSubscriber($counter)`.

Обычный объект также можно зарегистрировать через `addEventListener()` для одного имени или списка имён. Если у него есть доступный метод с именем события, будет вызван этот метод. Иначе объект должен допускать вызов как функция. Для удаления используйте `removeEventListener()` с тем же обработчиком. Имена событий должны соответствовать `^[a-zA-Z_][a-zA-Z0-9_]*$`, иначе регистрация завершится с `InvalidArgumentException`.

## Что произойдёт с очередью

1. `UnitOfWork` обнаруживает изменения и вызывает `preFlush`, затем `onFlush`. Добавленные в этот момент операции попадут в текущую запись.
2. После `onFlush` фиксируются состав объектов и маски полей **для событий**. Затем вызываются `preInsert`, `preUpdate` и `preRemove`. Например, если `preUpdate` добавит поле для записи, `postUpdate` всё равно получит первоначальную маску. Передаются те же экземпляры объектов.
3. Мапперы выполняют [запросы в установленном порядке](unit-of-work.md#порядок-выполнения). После успешной записи следуют `postInsert`, `postUpdate`, `postRemove` и `postFlush`.
4. Операции, добавленные после коммита или в событиях `post*`, ждут следующего `flush()`. Повторный вход в `flush()` до завершения текущего вызова приведёт к `LogicException`.

### Ошибка записи и повтор

Если запись или фиксация собственной транзакции завершилась ошибкой, `flush()` передаст исключение вызывающему коду и пропустит события `post*`. При автоматическом [повторе транзакции](transactions.md#когда-можно-повторить-запись) повторяются операции базы. События `pre*` вызываются один раз, а `post*` — один раз после успеха.

### Почему postFlush может быть слишком ранним

При работе внутри внешней транзакции `postFlush` может выполниться до внешнего `COMMIT`. Например, обработчик уже увидел переименование пользователя, а следующая проверка отменила всю операцию. Если действие зависит от фиксации, зарегистрируйте его на исполнителе активной транзакции через `addAfterCommitCallback()`. При ошибке такого обработчика запись уже сохранена. [Разбор ошибок после коммита](transactions.md#обработчики-завершения-транзакции) объясняет, почему нельзя автоматически повторять запись.

## Подключение к приложению

Менеджер событий можно передать в конструктор `UnitOfWork`, как в `events.php`, или установить позже через `setEventManager()`. Вызов `getEventManager()` вернёт текущий менеджер событий или `null`, если он не задан.

### Поддержка PSR-14

Если приложение использует `Psr\EventDispatcher\EventDispatcherInterface`, передайте его в `new EventManager($psrDispatcher)` или вызовите `setPsrEventDispatcher()`. Получить текущий диспетчер можно через `getPsrEventDispatcher()`.

При `dispatchEvent($eventName, $args)` первыми вызываются локальные слушатели. Затем диспетчер получает `Archetype\Event\PsrLifecycleEvent`. У него `getName()` возвращает имя события, а `getArgs()` — исходный `EntityEventArgs` или `FlushEventArgs`.

`hasListeners()` учитывает только локальные регистрации. `shouldDispatch()` учитывает и диспетчер PSR-14. Если приложению достаточно PSR-14, локальные обработчики не требуются.
