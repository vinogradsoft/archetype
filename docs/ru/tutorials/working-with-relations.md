# Как загрузить авторов вместе с публикациями

[Учебные примеры](README.md) · [Справочник по связям](../reference/association-mapping.md)

У Alex две публикации, у Maya одна, а Ada ещё ничего не написала. Список авторов должен содержать ровно три объекта. У Ada будет пустой массив, и Alex появится в списке один раз.

Получим этот результат двумя способами. Сначала соберём объекты из строк `LEFT JOIN`. Затем запросим авторов отдельно и загрузим все их публикации ещё одним запросом. Во втором случае можно ограничить размер страницы, не потеряв часть публикаций.

## Подготовка

Используйте приложение из [урока про CRUD](first-crud.md) и его [`users-db.php`](first-crud.md#данные-для-следующих-уроков). В каталоге `src/Feed/` создайте два класса. Оба способа чтения будут возвращать эти объекты. Класс `Author` представляет пользователя на странице публикаций. Для этого экрана достаточно имени, ID и списка публикаций.

### `src/Feed/Author.php`

```php
<?php
declare(strict_types=1);

namespace App\Feed;

final class Author
{
    public int $id;
    public string $name;
    /** @var Post[] */
    public array $posts = [];
}
```

### `src/Feed/Post.php`

```php
<?php
declare(strict_types=1);

namespace App\Feed;

final class Post
{
    public int $id;
    public int $userId;
    public string $title;
}
```

## Один запрос или два

Сделаем два маппера с одинаковым методом `authors()`. В каждом будет своя карта `Author`. Если поместить обе карты с идентификаторами в один маппер, генератор попытается создать в нём два метода `attachAuthor()`. Разные пространства имён также позволяют генерировать обе реализации за один запуск CLI.

Создайте каталоги `src/Feed/Joined/`, `src/Feed/Batched/` и `mappers/feed/`.

### `src/Feed/Joined/Queries.php`

```php
<?php
declare(strict_types=1);

namespace App\Feed\Joined;

use App\Feed\Author;

interface Queries
{
    /** @return Author[] */
    public function authors(): array;
}
```

В `JoinedAuthor` атрибут `resultMap="PostMap"` говорит мапперу, что публикации уже есть в строках основного запроса.

### `mappers/feed/joined.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Feed\Joined" interface="App\Feed\Joined\Queries">
  <resultMap id="PostMap" type="App\Feed\Post">
    <id property="id" column="id" cast="int"/>
    <result property="userId" column="user_id" cast="int"/>
    <result property="title" column="title"/>
  </resultMap>

  <resultMap id="JoinedAuthor" type="App\Feed\Author">
    <id property="id" column="id" cast="int"/>
    <result property="name" column="name"/>
    <collection property="posts" resultMap="PostMap" columnPrefix="post_"/>
  </resultMap>

  <select id="authors" resultMap="JoinedAuthor">
    SELECT u.id, u.name,
           p.id AS post_id, p.user_id AS post_user_id, p.title AS post_title
    FROM users u LEFT JOIN posts p ON p.user_id = u.id
    ORDER BY u.id, p.id
  </select>
</mapper>
```

Второму мапперу понадобится ещё один метод. В `BatchedAuthor` атрибут `select="postsByAuthor"` указывает, откуда получить публикации.

### `src/Feed/Batched/Queries.php`

```php
<?php
declare(strict_types=1);

namespace App\Feed\Batched;

use App\Feed\Author;
use App\Feed\Post;

interface Queries
{
    /** @return Author[] */
    public function authors(): array;

    /** @return Post[] */
    public function postsByAuthor(array $ids): array;
}
```

### `mappers/feed/batched.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Feed\Batched" interface="App\Feed\Batched\Queries">
  <resultMap id="PostMap" type="App\Feed\Post">
    <id property="id" column="id" cast="int"/>
    <result property="userId" column="user_id" cast="int"/>
    <result property="title" column="title"/>
  </resultMap>

  <resultMap id="BatchedAuthor" type="App\Feed\Author">
    <id property="id" column="id" cast="int"/>
    <result property="name" column="name"/>
    <collection property="posts" select="postsByAuthor"
                column="user_id" batch="true" keyComparison="exactInteger" batchChunk="100"/>
  </resultMap>

  <select id="authors" resultMap="BatchedAuthor">
    SELECT id, name, id AS user_id FROM users ORDER BY id
  </select>

  <select id="postsByAuthor" resultMap="PostMap">
    SELECT id, user_id, title FROM posts WHERE user_id IN
    <foreach collection="ids" item="id" open="(" close=")" separator="," empty="null">
      #{id}
    </foreach>
    ORDER BY user_id, id
  </select>
</mapper>
```

Здесь `user_id` хранится и сравнивается как целое, поэтому в связи указано `keyComparison="exactInteger"`. Для строк и вычисляемых ключей [верните позицию аргумента](../reference/batch-select.md#позиция-аргумента-в-порции).

### Как разобрать строку JOIN

У обеих таблиц есть столбец `id`. Без псевдонимов непонятно, какое значение принадлежит публикации. Префикс `post_` применяется ко всем столбцам `PostMap`. Например, `user_id` в карте соответствует `post_user_id` в результате запроса.

| id | name | post_id | post_user_id | post_title |
| --- | --- | --- | --- | --- |
| 7 | Alex | 1 | 7 | Draft |
| 7 | Alex | 2 | 7 | Notes |
| 9 | Maya | 3 | 9 | Review |
| 12 | Ada | `NULL` | `NULL` | `NULL` |

Первые две строки относятся к одному автору, потому что у них один и тот же `id`. В последней строке ключ публикации пуст, поэтому маппер не добавит объект `Post`. Если заменить `LEFT JOIN` на `INNER JOIN`, база не вернёт строку Ada вообще.

### Зачем в запросе авторов дважды указан id

Второй маппер читает `id` как ключ автора. То же значение под именем `user_id` нужно для сопоставления с результатом `postsByAuthor()`. Маппер передаст этому методу `[7, 9, 12]`, затем сгруппирует публикации по `user_id`.

При отдельном запросе на каждого из трёх авторов получилось бы четыре обращения к базе. Это и есть проблема N+1. Здесь ключи помещаются в один пакет, поэтому достаточно двух обращений. Когда ключей станет больше ста, `batchChunk="100"` разделит их на несколько пакетов.

## Сравните результаты

Проверьте контракт и сгенерируйте классы.

```sh
php vendor/bin/archetype diagnostics --in mappers/feed --no-sql --strict
php vendor/bin/archetype codegen --in mappers/feed --out var/generated
```

### `feed.php`

```php
<?php
declare(strict_types=1);

use App\Feed\Joined\JoinedRegistry;
use App\Feed\Batched\BatchedRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, title TEXT NOT NULL)');
$db->update("INSERT INTO posts VALUES (1, 7, 'Draft'), (2, 7, 'Notes'), (3, 9, 'Review')");

$feeds = [
    'joined' => JoinedRegistry::create($clients, new SessionContext()),
    'batched' => BatchedRegistry::create($clients, new SessionContext()),
];
foreach ($feeds as $method => $feed) {
    echo $method, PHP_EOL;
    foreach ($feed->authors() as $author) {
        $titles = array_column($author->posts, 'title');
        echo $author->name, ' — ', implode(', ', $titles) ?: 'нет публикаций', PHP_EOL;
    }
}
```

Для каждого способа мы создаём свой маппер, чтобы второй вызов начинался с пустой карты идентичности. После `php feed.php` обе части вывода должны совпасть.

```text
joined
Alex — Draft, Notes
Maya — Review
Ada — нет публикаций
batched
Alex — Draft, Notes
Maya — Review
Ada — нет публикаций
```

**Попробуйте ограничить выдачу одним автором.** Временно добавьте `LIMIT 1` после `ORDER BY` в обоих запросах `authors`. Оставьте `postsByAuthor` без изменений. Повторите генерацию и запуск. В первом случае у Alex останется только Draft. Во втором случае ограничение выберет самого Alex, и отдельный запрос вернёт обе публикации.

Поэтому для страницы родителей с коллекциями используйте [пакетную загрузку](../reference/batch-select.md). Для встроенной пагинации генератор отклоняет карту с коллекцией из того же JOIN. Вручную написанный `LIMIT` действует так, как его исполняет база.

## Если связь устроена иначе

- У автора один профиль. Используйте `association` со свойством типа `?Profile` и `LEFT JOIN`, если профиля может не быть. Для отдельного запроса укажите `select` и `column`. Префикс нужен только для колонок, которые пришли в общей строке.
- Публикации нужны только после явного обращения. Посмотрите, как устроена [ленивая загрузка](../reference/lazy-loading.md). У одной связи нельзя одновременно включить `lazy="true"` и `batch="true"`.
- У публикации несколько общих с другими публикациями тегов. Режим `ownership="link"` позволяет менять записи в промежуточной таблице. Удаление связи оставляет сам тег в базе. В [справочнике](../reference/association-mapping.md) разобраны `link`, `unlink` и `unlinkByOwner`.
- Позиции принадлежат одному заказу и сохраняются вместе с ним. В [примере оформления заказа](real-world-example.md) разберём `ownership="owned"` и [Unit of Work](using-unit-of-work.md). В нашем примере оставлен режим `reference`, поэтому чтение связи само по себе не включает каскадную запись.
