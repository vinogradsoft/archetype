# Как вернуть свою коллекцию из маппера

В [уроке про связи](../tutorials/working-with-relations.md) мы получили авторов с публикациями. Для вывода заголовков пришлось вспомнить, как устроена публикация, и написать `array_column($author->posts, 'title')`. Если заголовки нужны и в ленте, и в рассылке, удобнее один раз научить саму коллекцию отвечать на этот вопрос.

Поменяем тип `Author::$posts` и проверим, что и `JOIN`, и пакетная загрузка по-прежнему дают одну и ту же ленту.

## Соберите заголовки в одном месте

### `src/Feed/PostList.php`

```php
<?php
declare(strict_types=1);

namespace App\Feed;

use Archetype\Util\ArrayList;

class PostList extends ArrayList
{
    /** @return list<string> */
    public function titles(): array
    {
        $titles = [];
        foreach ($this as $post) {
            $titles[] = $post->title;
        }
        return $titles;
    }
}
```

В классе `App\Feed\Author` замените объявление свойства `public array $posts = [];` на следующее.

```php
public PostList $posts;
```

## Укажите тип в обеих картах

В `mappers/feed/joined.xml` сохраните префикс столбцов.

```xml
<collection property="posts" resultMap="PostMap" columnPrefix="post_"
            collectionClass="App\Feed\PostList"/>
```

В `mappers/feed/batched.xml` оставьте отдельный запрос и размер пакета.

```xml
<collection property="posts" select="postsByAuthor"
            column="user_id" batch="true" batchChunk="100"
            collectionClass="App\Feed\PostList"/>
```

Обе карты заполняют одно и то же свойство. Если изменить только одну, вторая попытается присвоить ему массив.

В `feed.php` замените строку с `array_column` и повторите генерацию.

```php
$titles = $author->posts->titles();
```

```bash
php vendor/bin/archetype codegen --in mappers/feed --out var/generated
php feed.php
```

У Alex по-прежнему два заголовка, Draft и Notes. Обратите внимание на Ada. У неё нет публикаций, но вызов `titles()` работает и возвращает пустой массив. Для вывода строки «нет публикаций» дополнительных проверок не понадобилось.

## Если у вас уже есть класс коллекции

Без `collectionClass` маппер возвращает обычный массив. Если класс указан, маппер создаёт его без аргументов. Для непустого результата он выбирает первый доступный способ заполнения.

| Вызов | Что получает коллекция |
| --- | --- |
| `merge($items)` | Весь массив за один вызов |
| `add($item)` | По одному элементу без ключа |
| `set($key, $item)` | Ключ и элемент |
| `$collection[$key] = $item` | Пару ключа и значения через `ArrayAccess` |

У `ArrayList` есть и `merge()`, и `add()`. Если проверять тип элемента только в переопределённом `add()`, при массовом заполнении проверка не сработает. Проверяйте коллекцию на примере автора хотя бы с одной публикацией. Пустая выборка не выявит отсутствие подходящего метода.

## Если публикации нужны только иногда

Для [отложенной загрузки](../reference/lazy-loading.md) нужен отдельный запрос на **одного** автора. Его сигнатуру и XML придётся добавить отдельно. Например, при наличии метода `postsByUserId(int $id)` связь может выглядеть так.

```xml
<collection property="posts" select="postsByUserId" column="id"
            collectionClass="App\Feed\PostList" lazy="true"/>
```

Генератор создаёт наследника `PostList`, который при первом вызове `titles()` загрузит публикации. Поэтому класс должен быть доступен при генерации, допускать наследование и создание без аргументов. Для повторной загрузки нужен публичный `clear()` без обязательных аргументов либо наследование от `ArrayObject`. У `ArrayList` уже есть `clear()`.

Не совмещайте `lazy="true"` с `batch="true"`. Если выводите заголовки **всех** авторов, оставьте [пакетную загрузку](../reference/batch-select.md). Иначе первый вызов `titles()` у каждого автора добавит ещё один запрос.
