# ⏳ Ленивая загрузка

Отложенная загрузка связанных объектов: lazy-прокси для ассоциаций и коллекций.

---

## 📋 Содержание

1. [Принцип работы](#-принцип-работы)
2. [XML-настройка](#-xml-настройка)
3. [Lazy-прокси для ассоциаций](#-lazy-прокси-для-ассоциаций)
4. [Lazy-прокси для коллекций](#-lazy-прокси-для-коллекций)
5. [collectionClass](#-collectionclass)
6. [Как это работает внутри](#-как-это-работает-внутри)
7. [Ограничения](#-ограничения)
8. [Когда использовать](#-когда-использовать)

---

## 🎯 Принцип работы

По умолчанию связанные сущности загружаются **сразу** — через JOIN или вложенный SELECT. С `lazy="true"` загрузка откладывается до **первого обращения** к объекту.

Без lazy:
```
SELECT user + JOIN profile  →  User(profile=Profile(...))
```

С lazy:
```
SELECT user  →  User(profile=ProfileLazy())  →  при обращении к profile → SELECT profile
```

---

## 📝 XML-настройка

Атрибут `lazy="true"` добавляется к `<association>` или `<collection>` с вложенным SELECT:

### Ленивая ассоциация

```xml
<resultMap id="UserMap" type="App\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <association property="profile" resultMap="ProfileMap"
               select="getProfile" column="id=user_id"
               lazy="true"/>
</resultMap>

<resultMap id="ProfileMap" type="App\Profile">
  <id property="id" column="id"/>
  <result property="bio" column="bio"/>
</resultMap>

<select id="getProfile" resultMap="ProfileMap">
  SELECT id, bio FROM profiles WHERE user_id = #{user_id}
</select>
```

### Ленивая коллекция

```xml
<resultMap id="UserMap" type="App\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <collection property="posts" resultMap="PostMap"
              select="getPostsByUser" column="id=user_id"
              collectionClass="App\Collection\PostCollection"
              lazy="true"/>
</resultMap>

<select id="getPostsByUser" resultMap="PostMap">
  SELECT id, title FROM posts WHERE user_id = #{user_id}
</select>
```

### Требования

| Требование | Описание |
|-----------|----------|
| `select` | Обязателен — lazy работает только с вложенным SELECT |
| `collectionClass` | Обязателен для `<collection>` с `lazy="true"` |

> ⚠️ `lazy="true"` **не поддерживается** для JOIN-загрузки (без `select`).

---

## 🧩 Lazy-прокси для ассоциаций

Для `<association lazy="true">` генерируется прокси-класс, **наследующий** целевой класс:

```
App/User/ProfileLazy.php  — extends App\Profile
```

Прокси переопределяет все public-методы родителя. При первом вызове любого метода происходит загрузка:

```php
$user = $mapper->getUser(1);
// $user->profile — экземпляр ProfileLazy (данные не загружены)

echo $user->profile->bio;
// Первое обращение → SELECT profile → данные загружены
// Дальнейшие обращения не вызывают SQL
```

### Что переопределяется

- Все public-методы (не static, не final, не `__*`)
- Каждый вызов проверяет: данные загружены? Если нет — загружает
- После загрузки прокси ведёт себя как обычный объект

---

## 📚 Lazy-прокси для коллекций

Для `<collection lazy="true">` генерируется прокси-класс, **наследующий** `collectionClass`:

```
App/User/PostsLazy.php  — extends App\Collection\PostCollection
```

Прокси переопределяет методы коллекции:

| Метод | Описание |
|-------|----------|
| `contains($value)` | Проверка наличия |
| `get($key)` | Получение по ключу |
| `keys()` | Список ключей |
| `add($value)` | Добавление |
| `remove($index)` | Удаление по индексу |
| `each($callable)` | Итерация |
| `sort($comparator)` | Сортировка |
| `count()` | Количество элементов |
| `isEmpty()` | Проверка пустоты |
| `getIterator()` | Итератор для foreach |
| `clear()` | Очистка |
| и другие... | |

При первом вызове любого из этих методов → загрузка данных.

---

## 📦 collectionClass

Для lazy-коллекций обязателен `collectionClass` — класс коллекции, от которого наследуется прокси:

```php
namespace App\Collection;

class PostCollection implements \IteratorAggregate, \Countable
{
    /** @var Post[] */
    private array $items = [];

    public function add(object $value): void
    {
        $this->items[] = $value;
    }

    public function get(int|string $key): ?object
    {
        return $this->items[$key] ?? null;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function getIterator(): \Traversable
    {
        return new \ArrayIterator($this->items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    // ...
}
```

```xml
<collection property="posts" resultMap="PostMap"
            select="getPostsByUser" column="id=user_id"
            collectionClass="App\Collection\PostCollection"
            lazy="true"/>
```

---

## ⚙️ Как это работает внутри

### Создание прокси

При гидрации сущности маппер:

1. Вызывает `ProfileLazy::__lazyCreate()` (создаёт объект без конструктора)
2. Вызывает `__lazyInit($mapper, $predicate, $parent)` — передаёт маппер, параметры запроса и родителя
3. Устанавливает прокси как свойство сущности

### Загрузка

При первом обращении к методу:

1. Прокси вызывает `__lazyLoad()`
2. `__lazyLoad()` вызывает `$mapper->loadProfile($this, $predicate, $parent)`
3. Маппер выполняет SELECT и заполняет свойства прокси
4. Ссылка на маппер обнуляется (повторная загрузка невозможна)
5. Дальнейшие вызовы идут напрямую к parent-методам

### Однократность

Загрузка происходит **ровно один раз**. После загрузки прокси теряет ссылку на маппер и ведёт себя как обычный объект.

---

## ⚠️ Ограничения

| Ограничение | Причина |
|-------------|---------|
| Только с `select` | Lazy работает через отложенный запрос |
| Коллекции требуют `collectionClass` | Прокси наследует от класса коллекции |
| Целевой класс не должен быть `final` | Прокси наследует класс |
| Public-методы не `final` | Прокси переопределяет методы |
| Прямой доступ к public-свойствам | Не отслеживается (без метода нет перехвата) |

### Прямой доступ к свойствам

Если у целевого класса есть public-свойства и код обращается к ним напрямую (без getter), lazy-загрузка **не сработает**:

```php
// Плохо — lazy не сработает:
echo $user->profile->bio; // bio не загружен!

// Хорошо — lazy сработает:
echo $user->profile->getBio(); // getBio() → __lazyLoad() → данные загружены
```

Рекомендация: для lazy-объектов используйте getter-методы.

---

## 📊 Когда использовать

### Используйте lazy когда:

- Связанные данные нужны **не всегда** (профиль пользователя, история заказов)
- Начальный SELECT должен быть **быстрым**
- Связанных объектов **много** и загружать все сразу расточительно

### Не используйте lazy когда:

- Связанные данные нужны **всегда** → лучше JOIN
- Много сущностей с lazy-связями → N+1 проблема
- Для избежания N+1 → используйте [batch-select](batch-select.md)

### Lazy vs Batch-select

| Подход | Когда загружает | N+1 |
|--------|----------------|:---:|
| Lazy | При первом обращении | Да, если много сущностей |
| Batch-select | Все связи пакетом | Нет |
| JOIN | Вместе с основным запросом | Нет |

---

## 🔗 См. также

- [Маппинг отношений](association-mapping.md) — association, collection, select
- [Batch-select](batch-select.md) — решение N+1
- [Главная](../index.md) — навигация
