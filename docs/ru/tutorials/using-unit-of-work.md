# Когда Unit of Work записывает изменения

[Учебные примеры](README.md) · [Справочник Unit of Work](../reference/unit-of-work.md)

Нужно переименовать пользователя, удалить старую учётную запись и создать новую. Если третья операция завершится ошибкой, первые две тоже должны отмениться. Это удобно проверить на одной таблице и одном подключении.

В [уроке про CRUD](first-crud.md) мы вызывали `insertUser()` и `updateUser()` напрямую. Здесь отложим запись до общего `flush()`, а затем посмотрим, как сделать откат уже выполненного SQL.

## Подготовка

Вам понадобятся `App\User\User`, `App\User\Repository`, `mappers/user.xml` и [`users-db.php`](first-crud.md#данные-для-следующих-уроков). Если вы только что прошли урок про CRUD, всё готово. При изменении интерфейса или XML повторите генерацию.

```sh
php vendor/bin/archetype codegen --in mappers/user.xml --out var/generated
```

Откройте `UserMap` в XML. В атрибутах `insert`, `update` и `delete` указаны имена трёх запросов. По ним маппер определяет, какой SQL выполнить для каждой операции. В этом примере `idStrategy="assigned"`, так что новому пользователю мы сами присвоим ID.

## Измените три записи

Сохраните файл рядом с `users-db.php`. Список `listUsers()` в нашем маппинге помечен `readOnly="true"`. Поэтому вывод показывает содержимое таблицы и позволяет сравнить его с состоянием объектов в PHP.

### `changes.php`

```php
<?php
declare(strict_types=1);

use App\User\User;
use App\User\UserRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

[$db, $clients] = require __DIR__ . '/users-db.php';
$mappers = new MapperRegistry([
    User::class => static fn(SessionContext $context) => UserRegistry::create($clients, $context),
]);
$users = $mappers->getMapper(User::class);
$work = new UnitOfWork($mappers, $db->getTransactionManager());

$alex = $users->getUser(7) ?? throw new RuntimeException('Missing Alex');
$maya = $users->getUser(9) ?? throw new RuntimeException('Missing Maya');
$alex->name = 'Alex Lee';
$work->remove($maya);

$sam = new User();
$sam->id = 15;
$sam->name = 'Sam';
$sam->email = 'sam@example.org';
$work->add($sam);

echo implode(', ', array_column($users->listUsers(), 'name')), PHP_EOL;
$work->flush();
echo implode(', ', array_column($users->listUsers(), 'name')), PHP_EOL;
```

Запустите `php changes.php`. Обратите внимание, что в первой строке ещё есть Maya, а Sam появляется только во второй.

```text
Alex, Maya, Ada
Alex Lee, Ada, Sam
```

### Как маппер узнал об изменении имени

Мы получили `$alex` через маппер из того же `MapperRegistry`, с которым работает Unit of Work. При чтении маппер запомнил исходные значения полей. Такой набор значений называют снимком. Вызов `flush()` сравнил объект со снимком и обнаружил новое имя. Поэтому в примере нет отдельного вызова `persist($alex)`.

Для удаления и вставки требовалось явное решение приложения. Вызов `remove($maya)` поставил удаление в очередь, а `add($sam)` назначил вставку. В частности, наличие ID у Sam само по себе ничего не говорит о наличии строки в таблице. При вызове `persist($sam)` с заданным ID маппер попытался бы обновить существующую строку.

Попробуйте перед изменением имени вызвать `$work->setAutoDetectChanges(false);`. Вторая строка начнётся с `Alex`. Добавьте `$work->persist($alex);` после присваивания, и имя снова обновится. В этом режиме вы сами указываете, какие объекты следует записать.

## Проверьте откат

По умолчанию `flush()` открывает транзакцию на время записи. Иногда в неё нужно включить и другой запрос, например проверку результата перед подтверждением. Метод `transactional()` открывает транзакцию **до** вызова переданной функции.

В отдельном скрипте изменим имя, принудительно отправим обновление в базу и сымитируем отказ проверки. Промежуточный `flush()` нужен здесь, чтобы увидеть изменение внутри транзакции. В обычном случае `transactional()` сам вызывает `flush()` после успешного завершения функции.

### `rollback.php`

```php
<?php
declare(strict_types=1);

use App\User\User;
use App\User\UserRegistry;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

[$db, $clients] = require __DIR__ . '/users-db.php';
$mappers = new MapperRegistry([
    User::class => static fn(SessionContext $context) => UserRegistry::create($clients, $context),
]);
$users = $mappers->getMapper(User::class);
$work = new UnitOfWork($mappers, $db->getTransactionManager());

try {
    $work->transactional(function (UnitOfWork $inside) use ($users): void {
        $user = $users->getUser(7) ?? throw new RuntimeException('Missing Alex');
        $user->name = 'Alex Lee';
        $inside->flush(FlushOptions::joinExisting());
        echo $users->listUsers()[0]->name, PHP_EOL;
        throw new DomainException('Name rejected');
    });
} catch (DomainException $error) {
    echo $error->getMessage(), PHP_EOL;
}

echo $users->listUsers()[0]->name, PHP_EOL;
```

Выполните `php rollback.php`. На том же соединении новое имя видно сразу после `UPDATE`. Исключение выходит из функции, `transactional()` откатывает изменения и передаёт исключение вызывающему коду. Последний запрос снова видит исходную строку.

```text
Alex Lee
Name rejected
Alex
```

Уберите строку с `throw new DomainException` и повторите запуск. Обе строки с именем теперь совпадут. Если бы проверка перехватила исключение внутри функции и вернула управление как при успехе, транзакция тоже могла бы зафиксироваться.

## Как выбрать способ записи

| Ситуация | Что сделать |
| --- | --- |
| Вы только что загрузили объект и изменили свойство | При включённом отслеживании достаточно `flush()` того же Unit of Work. |
| Вы хотите явно поставить обновление в очередь | Вызовите `persist($user)` для объекта с известным ID. |
| Требуется менять только заданные столбцы | Опишите условный `SET` и передайте маску полей в `markDirty()`. См. [частичное обновление](../cookbook/partial-updates.md). |
| Нужно сохранить много объектов из потока | Для явной очереди вызывайте `flushEvery(100)` в цикле и `flushPending()` после него. Объекты с изменёнными свойствами до проверки снимков могут ещё не попасть в очередь. |
| Внешний код уже открыл транзакцию | Передайте `FlushOptions::joinExisting()`. Подтверждение и откат остаются за кодом, который открыл транзакцию. |

Если операция затрагивает несколько подключений, одна транзакция на `$db` не гарантирует согласованной записи в каждую базу. Границы транзакций, вложенные вызовы и повторные попытки разобраны в [справочнике](../reference/transactions.md).

Дальше можно [записать целый заказ с позициями](real-world-example.md) или [сравнить способы пакетной записи](batch-operations.md).
