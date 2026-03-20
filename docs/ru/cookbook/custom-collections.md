# 📚 Кастомные коллекции

`collectionClass` позволяет вернуть для `<collection>` объект-коллекцию вместо сырого `array`.

Рецепт синхронизирован с текущими parser/runtime (`MapperXmlParser`, `CollectionHelper`, `LazyClassGenerator`, `RelationCodeRenderer`).

**Задача:** иметь типизированное свойство-коллекцию (и/или доменные методы) вместо `array`.

**Минимальный рецепт:** задать `collectionClass="..."` для `<collection>` и реализовать минимальный контракт коллекции.

**Границы:** для `lazy="true"` `collectionClass` обязателен; класс должен создаваться без аргументов и поддерживать заполнение через `merge(...)` или `add(...)`.

### Пример из жизни

Сценарий: в интернет-магазине у `Category` есть коллекция `products`.

- Вы возвращаете `$category->products` в API-контроллере, и фронтенд ожидает уже отфильтрованный список — только опубликованные товары с ненулевым остатком.
- С `array` вы пишете `array_filter(...)` в каждом месте, где нужна фильтрация. Где-то забыли, где-то фильтр отличается — начинается рассинхрон.
- С типизированной коллекцией `ProductList` вы добавляете метод `available()` один раз и переиспользуете его:

```php
$available = $category->products->available(); // ProductList с товарами в наличии
```

Итого: доменная логика фильтрации живёт в одном месте, а не размазана по контроллерам и сервисам. Бонус: IDE подсказывает методы, а `lazy="true"` загружает данные только при обращении.

---

## 📋 Содержание

1. [Когда нужен `collectionClass`](#-когда-нужен-collectionclass)
2. [Реальный контракт runtime](#-реальный-контракт-runtime)
3. [Рекомендуемый шаблон коллекции](#-рекомендуемый-шаблон-коллекции)
4. [XML-настройка](#-xml-настройка)
5. [Ограничения lazy-режима](#-ограничения-lazy-режима)
6. [Типовые ошибки](#-типовые-ошибки)

---

## 🎯 Когда нужен `collectionClass`

Используйте `collectionClass`, когда нужно:

- зафиксировать тип свойства (`PostList` вместо `array`);
- добавить доменные методы (`published()`, `byAuthor()` и т.д.);
- использовать `lazy="true"` для `<collection>` (без `collectionClass` это невалидно).

Если `collectionClass` не задан, relation-коллекции остаются обычными массивами.

---

## ⚙️ Реальный контракт runtime

`CollectionHelper::build()` работает так:

1. Класс должен существовать (`class_exists`).
2. Класс должен создаваться без аргументов (`new $class()`).
3. Данные заполняются первым доступным способом: `merge(array $items)`, `add(object $item)`, `set(int|string $key, object $item)`, `ArrayAccess` (`$collection[$key] = $item`).
4. Если ни один способ не подходит, будет `RuntimeException("Unsupported collection class: ...")`.

Практический вывод: для стабильной работы коллекция должна иметь пустой конструктор и минимум один write-path из списка выше.

---

## 🧱 Рекомендуемый шаблон коллекции

Самый безопасный путь: наследоваться от `Archetype\Util\ArrayList` и добавлять доменные методы.

```php
namespace App\Collection;

use App\Post\Post;
use Archetype\Util\ArrayList;

final class PostList extends ArrayList
{
    public function add(object $value): void
    {
        if (!$value instanceof Post) {
            throw new \InvalidArgumentException('PostList accepts only Post');
        }
        parent::add($value);
    }

    public function published(): self
    {
        $out = new self();
        $this->each(static function (int|string $_, object $item) use ($out): void {
            if ($item instanceof Post && $item->status === 'published') {
                $out->add($item);
            }
        });
        return $out;
    }
}
```

---

## 📝 XML-настройка

### JOIN-связь (`resultMap`)

```xml
<collection property="posts"
            resultMap="PostMap"
            columnPrefix="post_"
            collectionClass="App\Collection\PostList"/>
```

### Select-связь (`select`)

```xml
<collection property="posts"
            select="findPostsByUserId"
            column="id"
            collectionClass="App\Collection\PostList"/>
```

### Lazy collection

```xml
<collection property="posts"
            select="findPostsByUserId"
            column="id"
            collectionClass="App\Collection\PostList"
            lazy="true"/>
```

---

## 💤 Ограничения lazy-режима

Для `<collection lazy="true">` parser/runtime требуют:

- `lazy` только вместе с `select`;
- `lazy + batch="true"` запрещено;
- `collectionClass` обязателен.

В lazy-режиме генератор создаёт прокси `...Lazy extends collectionClass` и переопределяет фиксированный набор методов:

- `contains`, `getKeyOf`, `keys`, `get`, `set`, `each`, `sort`, `add`, `merge`, `remove`, `removeIf`, `clear`, `isEmpty`, `getGenerator`, `getIterator`, `count`.

Поэтому `collectionClass` должен быть совместим с этим surface API. На практике это означает: используйте `ArrayList` как базу или полностью повторите его контракт.

---

## ⚠️ Типовые ошибки

1. Класс в `collectionClass` не существует -> runtime error `Collection class not found`.
2. У класса нет конструктора без аргументов -> ошибка при `new $class()`.
3. Нет `merge/add/set` и класс не `ArrayAccess` -> runtime error `Unsupported collection class`.
4. `lazy="true"` без `select` или без `collectionClass` -> parse error.
5. `lazy="true"` вместе с `batch="true"` -> parse error.

---

## 🔗 См. также

- [Маппинг отношений](../reference/association-mapping.md)
- [Ленивая загрузка](../reference/lazy-loading.md)
- [Batch-select и N+1](../reference/batch-select.md)
- [Главная](../index.md)
