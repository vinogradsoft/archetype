# Динамический SQL

[Учебные примеры](README.md) · [Синтаксис динамического SQL](../reference/dynamic-sql-reference.md)

У страницы поиска есть два фильтра. Пользователь выбирает несколько записей и может уточнить поиск по началу имени. Если поле имени пусто, мы хотим видеть всю выборку. Если сама выборка пуста, показывать всех пользователей было бы ошибкой.

Напишем один метод для обоих случаев. Вам понадобятся класс `App\User\User` и [файл `users-db.php` из урока про CRUD](first-crud.md#данные-для-следующих-уроков). Примеры выполняются в том же каталоге приложения.

## Договоритесь о значении аргументов

Создайте каталог `src/Search/`. Метод `find` получает идентификаторы выбранных пользователей, необязательное начало имени и признак сортировки. Отсутствие фильтра по имени будем обозначать значением `null`.

### `src/Search/Directory.php`

```php
<?php
declare(strict_types=1);

namespace App\Search;

use App\User\User;

interface Directory
{
    /** @return User[] */
    public function find(array $ids, ?string $prefix, bool $byName): array;
}
```

## Соберите запрос

Ограничение по `id` нужно при любом вызове. Вынесем его за пределы `if`. Фильтр по имени добавим только при заданном `prefix`, а одну из двух сортировок выберем через `choose`.

### `mappers/search.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Search" interface="App\Search\Directory">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id" cast="int"/>
    <result property="email" column="email"/>
    <result property="name" column="name"/>
  </resultMap>

  <sql id="userColumns">id, email, name</sql>

  <select id="find" resultMap="UserMap" readOnly="true">
    SELECT <include refid="userColumns"/> FROM users
    <where>
      <if test="prefix != null">
        <bind name="pattern" value="trim(prefix) + '%'"/>
        AND name LIKE #{pattern}
      </if>
      AND id IN
      <foreach collection="ids" item="id" open="(" close=")" separator="," empty="null">
        #{id}
      </foreach>
    </where>
    <choose>
      <when test="byName">ORDER BY name, id</when>
      <otherwise>ORDER BY id</otherwise>
    </choose>
  </select>
</mapper>
```

При вызове `find([7, 9, 12], 'A', true)` произойдёт следующее.

1. Генератор уже подставил список столбцов из `userColumns` на место `include`. Такой фрагмент удобно разделить с другими запросами.
2. Условие `prefix != null` выполнено. `bind` вычислит строку `A%`, а `#{pattern}` передаст её в запрос как значение. В `LIKE` символы `%` и `_` сохраняют смысл шаблона.
3. `foreach` создаст по параметру на каждый ID. `where` уберёт первый `AND` и добавит `WHERE`. Если пропустить фильтр по имени, первым окажется `AND id IN`, и правило сработает точно так же.
4. `choose` выберет первую подходящую ветку. При сортировке по имени второй ключ `id` определяет порядок записей с одинаковыми именами.

В результате база получит запрос такой формы. Знаки вопроса здесь обозначают места для значений.

```sql
SELECT id, email, name FROM users
WHERE name LIKE ? AND id IN (?, ?, ?)
ORDER BY name, id
```

## Проверьте три варианта

Выполните команды из корня приложения.

```sh
php vendor/bin/archetype diagnostics --in mappers/search.xml --no-sql --strict
php vendor/bin/archetype codegen --in mappers/search.xml --out var/generated
```

### `search.php`

```php
<?php
declare(strict_types=1);

use App\Search\SearchRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$directory = SearchRegistry::create($clients, new SessionContext());

foreach ([
    [[7, 9, 12], 'A', true],
    [[7, 9, 12], null, false],
    [[], null, false],
] as [$ids, $prefix, $byName]) {
    $users = $directory->find($ids, $prefix, $byName);
    echo json_encode(array_column($users, 'name'), JSON_THROW_ON_ERROR), PHP_EOL;
}
```

Запустите `php search.php`. Сначала появятся два имени по алфавиту, затем все три записи по ID и, наконец, пустой список.

```text
["Ada","Alex"]
["Alex","Maya","Ada"]
[]
```

Последняя строка получается благодаря `empty="null"`. Если список пуст, выражение `id IN (NULL)` не выберет ни одной строки. Это справедливо и при заданном `prefix`. Для `NOT IN` такой приём не годится. Если пустой список означает ошибку вызывающего кода, задайте `empty="error"`. Режим `skip` оставил бы в нашем запросе незавершённое `id IN`.

## Как изменить запрос

Чтобы добавить третью сортировку, замените флаг на строковый параметр и добавьте ещё один `when` с фиксированным `ORDER BY`. Для более длинного списка вариантов в справочнике разобраны [текстовые подстановки](../reference/dynamic-sql-reference.md). Через `#{...}` передавайте значения. Имя столбца или направление сортировки выбирайте из заранее заданных вариантов.

Когда условия влияют на список изменяемых столбцов, удобно использовать `set`. Он уберёт запятую после последнего присваивания. Для собственных префиксов и суффиксов есть `trim`. Пример с несколькими полями приведён в [рецепте частичного обновления](../cookbook/partial-updates.md).

Дальше попробуйте [загрузить пользователей вместе с их публикациями](working-with-relations.md).
