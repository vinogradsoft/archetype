# 📚 Кастомные коллекции

Свой класс коллекции через `collectionClass`: типизированные списки, фильтрация, сортировка.

---

## 📋 Содержание

1. [Зачем нужна кастомная коллекция](#-зачем-нужна-кастомная-коллекция)
2. [Реализация коллекции](#-реализация-коллекции)
3. [XML-настройка](#-xml-настройка)
4. [Полный пример](#-полный-пример)

---

## 🎯 Зачем нужна кастомная коллекция

По умолчанию `<collection>` хранит элементы в обычном массиве. С `collectionClass` можно:
- Типизировать коллекцию (`PostCollection` вместо `array`)
- Добавить доменные методы (фильтрация, агрегация)
- Реализовать `\Countable`, `\IteratorAggregate`
- Использовать lazy-загрузку (прокси наследует `collectionClass`)

---

## 🏗️ Реализация коллекции

Минимальный интерфейс для Archetype — методы `add()`, `get()`, `count()`, `getIterator()`:

```php
namespace App\Collection;

class PostCollection implements \IteratorAggregate, \Countable
{
    /** @var \App\Post[] */
    private array $items = [];

    public function add(object $value): void
    {
        $this->items[] = $value;
    }

    public function get(int|string $key): ?object
    {
        return $this->items[$key] ?? null;
    }

    public function contains(object $value): bool
    {
        return in_array($value, $this->items, true);
    }

    public function remove(int|string $index): ?object
    {
        if (!isset($this->items[$index])) {
            return null;
        }
        $item = $this->items[$index];
        unset($this->items[$index]);
        $this->items = array_values($this->items);
        return $item;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->items);
    }

    public function toArray(): array
    {
        return $this->items;
    }

    // Доменные методы

    public function published(): self
    {
        $collection = new self();
        foreach ($this->items as $post) {
            if ($post->status === 'published') {
                $collection->add($post);
            }
        }
        return $collection;
    }

    public function byAuthor(int $authorId): self
    {
        $collection = new self();
        foreach ($this->items as $post) {
            if ($post->authorId === $authorId) {
                $collection->add($post);
            }
        }
        return $collection;
    }
}
```

---

## 📝 XML-настройка

```xml
<collection property="posts" resultMap="PostMap"
            collectionClass="App\Collection\PostCollection"/>
```

Archetype создаёт экземпляр `PostCollection` и вызывает `add()` для каждого элемента при гидрации.

### С lazy-загрузкой

```xml
<collection property="posts" resultMap="PostMap"
            select="getPostsByUser" column="id=user_id"
            collectionClass="App\Collection\PostCollection"
            lazy="true"/>
```

Генерируется `PostsLazy extends PostCollection` — прокси с отложенной загрузкой.

---

## 🎯 Полный пример

### Сущности

```php
class User
{
    public int $id;
    public string $name;
    public PostCollection $posts;
}

class Post
{
    public int $id;
    public string $title;
    public string $status;
    public int $authorId;
}
```

### XML

```xml
<resultMap id="UserMap" type="App\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <collection property="posts" resultMap="PostMap"
              columnPrefix="post_"
              collectionClass="App\Collection\PostCollection"/>
</resultMap>

<resultMap id="PostMap" type="App\Post">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <result property="status" column="status"/>
  <result property="authorId" column="author_id"/>
</resultMap>

<select id="getUserWithPosts" resultMap="UserMap">
  SELECT u.id, u.name,
         p.id AS post_id, p.title AS post_title,
         p.status AS post_status, p.author_id AS post_author_id
  FROM users u
  LEFT JOIN posts p ON p.author_id = u.id
  WHERE u.id = #{id}
</select>
```

### Использование

```php
$user = $mapper->getUserWithPosts(1);

echo count($user->posts);                   // 15
echo $user->posts->published()->count();     // 8
echo $user->posts->isEmpty();                // false

foreach ($user->posts as $post) {
    echo $post->title . "\n";
}
```

---

## 🔗 См. также

- [Маппинг отношений](../reference/association-mapping.md) — collection, collectionClass
- [Ленивая загрузка](../reference/lazy-loading.md) — lazy-прокси для коллекций
- [Главная](../index.md) — навигация
