# Как записать несколько строк за один вызов

[Учебные примеры](README.md) · [Динамический SQL](dynamic-sql.md) · [Unit of Work](using-unit-of-work.md)

Вы импортируете двух пользователей. В PHP удобно передать обоих одним массивом. Для базы за таким вызовом могут стоять разные операции. Можно собрать один `INSERT` с двумя строками в `VALUES`. Можно также дважды выполнить один и тот же короткий `INSERT` с разными значениями.

Сравним оба способа на таблице `users` из [урока про CRUD](first-crud.md). Для запуска понадобятся класс `User`, сгенерированный `UserRegistry` и [файл `users-db.php`](first-crud.md#данные-для-следующих-уроков).

## Опишите операции импорта

Создайте каталог `src/Import/` для интерфейса. Два первых метода принимают одинаковые объекты. Для обновления нам понадобятся только ID и новое имя, а для удаления хватит списка ID.

### `src/Import/Users.php`

```php
<?php
declare(strict_types=1);

namespace App\Import;

use App\User\User;

interface Users
{
    /** @param User[] $items */
    public function insertMany(array $items): void;

    /** @param User[] $items */
    public function insertEach(array $items): void;

    /** @param User[] $items */
    public function renameMany(array $items): void;

    /** @param int[] $ids */
    public function deleteMany(array $ids): void;
}
```

### `mappers/import.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Import" interface="App\Import\Users">
  <insert id="insertMany">
    INSERT INTO users (id, email, name) VALUES
    <foreach collection="items" item="user" separator="," empty="error">
      (#{user.id}, #{user.email}, #{user.name})
    </foreach>
  </insert>

  <insert id="insertEach" bulkParam="items">
    INSERT INTO users (id, email, name)
    VALUES (#{items.id}, #{items.email}, #{items.name})
  </insert>

  <update id="renameMany">
    UPDATE users SET name = CASE id
      <foreach collection="items" item="user" separator=" " empty="error">
        WHEN #{user.id} THEN #{user.name}
      </foreach>
    END
    WHERE id IN
    <foreach collection="items" item="user" open="(" close=")" separator="," empty="error">
      #{user.id}
    </foreach>
  </update>

  <delete id="deleteMany">
    DELETE FROM users WHERE id IN
    <foreach collection="ids" item="id" open="(" close=")" separator="," empty="error">
      #{id}
    </foreach>
  </delete>
</mapper>
```

### Что увидит база

В `insertMany` узел `foreach` повторит скобки со значениями и поставит между ними запятые. Для двух пользователей получится один запрос с шестью параметрами. В `insertEach` атрибут `bulkParam="items"` укажет генератору, по какой коллекции пройти циклом. В каждом выполнении будут три параметра. Путь `#{items.name}` берёт имя текущего пользователя.

В `renameMany` один список использован дважды. Выражение `CASE` подбирает имя по ID, а `WHERE` ограничивает набор обновляемых строк. Без `WHERE` запрос затронул бы и пользователей, которых нет в списке. Передавайте каждый ID один раз, иначе сработает только первый подходящий `WHEN`.

Во всех циклах стоит `empty="error"`. Для этого импорта пустая пачка означает ошибку. Если в вашем приложении она означает, что работы нет, проверьте список до вызова метода.

## Выполните импорт

После сохранения XML проверьте маппинг и сгенерируйте классы.

```sh
php vendor/bin/archetype diagnostics --in mappers/import.xml --no-sql --strict
php vendor/bin/archetype codegen --in mappers/import.xml --out var/generated
```

### `import.php`

```php
<?php
declare(strict_types=1);

use App\Import\ImportRegistry;
use App\User\User;
use App\User\UserRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$import = ImportRegistry::create($clients, new SessionContext());
$users = UserRegistry::create($clients, new SessionContext());
$show = static function () use ($users): void {
    echo implode(', ', array_column($users->listUsers(), 'name')), PHP_EOL;
};

$items = [];
foreach ([21 => 'Lee', 22 => 'Sam'] as $id => $name) {
    $user = new User();
    $user->id = $id;
    $user->name = $name;
    $user->email = strtolower($name) . '@example.org';
    $items[] = $user;
}

$import->insertMany($items);
$show();
$items[0]->name = 'Lee Wu';
$items[1]->name = 'Sam Kay';
$import->renameMany($items);
$show();
$import->deleteMany([21, 22]);
$show();
$import->insertEach($items);
$show();
```

Запустите `php import.php`. Обновление и удаление касаются только двух новых записей. В последней строке вернутся полные имена, потому что изменённые объекты всё ещё лежат в `$items`.

```text
Alex, Maya, Ada, Lee, Sam
Alex, Maya, Ada, Lee Wu, Sam Kay
Alex, Maya, Ada
Alex, Maya, Ada, Lee Wu, Sam Kay
```

## Как выбрать размер пакета

Посчитайте, сколько параметров приходится на одну запись. В `insertMany` это три значения. Пакет из 200 объектов потребует 600 параметров. Учитывайте ограничения драйвера и сервера, а также параметры за пределами цикла. Для прямого вызова `insertMany` разделите большой массив в приложении.

```php
foreach (array_chunk($items, 200) as $chunk) {
    $import->insertMany($chunk);
}
```

Если все части импорта должны сохраниться вместе, поместите цикл в [одну транзакцию](../reference/transactions.md). То же относится к `insertEach`. Без общей транзакции сбой на втором выполнении может оставить первую строку в таблице.

В `import.php` можно заменить последний вызов `insertEach` следующим блоком.

```php
$clients->withTransaction(['default'], static function () use ($import, $items): void {
    $import->insertEach($items);
});
```

При `bulkParam` форма SQL фиксирована. Допустимы `insert`, `update` и `delete` с путями вида `#{items.id}` и общими аргументами метода. Передавать весь элемент через `#{items}`, обращаться к `#{items.user.id}`, добавлять узлы динамического SQL и подстановки `${...}` в такой запрос нельзя.

## А если список принадлежит объекту

У заказа может быть две тысячи позиций. Для коллекции с `ownership="owned"` укажите `insertBatch`, `updateBatch`, `deleteBatch` или `detachBatch` и задайте положительный `batchChunk`. Например, при `batchChunk="500"` генератор разделит две тысячи позиций на четыре вызова пакетного метода. Сколько будет SQL-запросов, зависит от реализации этого метода.

Если пакетный метод использует `bulkParam`, для управляемой порции маппер
читает входной итератор один раз и подготавливает привязки до первого
изменения. Память зависит от размера порции и числа полей. При прямом
вызове размер порции задаёт сам вызывающий код. При переносе элемента
кэшируемой коллекции могут понадобиться дополнительные чтения прежних
владельцев. См. [пример переноса двух проектов](../reference/l2-cache.md#если-пакет-записался-частично).

В [примере магазина](real-world-example.md) позиции получают ключи до записи и сохраняются вместе с заказом. Если вам нужно загрузить коллекцию, смотрите [пакетную загрузку](../reference/batch-select.md). Она решает другую задачу — сокращает число запросов при чтении.
