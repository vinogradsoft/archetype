# Фильтры, отчёты и страницы результатов

[Справочник](README.md) · [Динамический SQL](dynamic-sql-reference.md) · [Пакетная загрузка связей](batch-select.md)

В каталоге пользователей можно искать по имени, сортировать результаты и листать страницы. У отчёта по тем же данным другая задача — показать, сколько раз встречается каждое имя. Базовые запросы зададим в XML. Приложение будет выбирать из тех полей и операций, которые мы разрешили в маппере.

| Что передать в метод | Что объявить в XML | Какие методы появятся в PHP |
|---|---|---|
| Фильтры и сортировку | [`criteria`](#criteria) | `where*`, `orderBy*`, а когда допустимо — `limit` и `offset` |
| Поля отчёта и группировку | [`projection`](#projection) | `select*`, `groupBy*` |
| Номер страницы или положение последней строки | [`pagination`](#pagination) | `page` и `offset` либо `after*`, а также `limit` |

## Пример на трёх пользователях

В [примере CRUD](../tutorials/first-crud.md#данные-для-следующих-уроков) мы уже создали `App\User\User` и `users-db.php` с таблицей в памяти. Добавьте к ним три файла. В интерфейсе будут ссылки на классы, которые появятся после генерации.

### `src/Browse/Directory.php`

```php
<?php
declare(strict_types=1);

namespace App\Browse;

use App\User\User;

interface Directory
{
    /** @return User[] */
    public function find(UserCriteria $criteria, UserPage $page): array;

    /** @return User[] */
    public function next(UserCursor $cursor): array;

    public function report(NameReport $projection): array;
}
```

### `mappers/browse.xml`

```xml
<mapper namespace="App\Browse" interface="App\Browse\Directory">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id" cast="int"/>
    <result property="email" column="email"/>
    <result property="name" column="name"/>
  </resultMap>

  <criteria id="UserCriteria" resultMap="UserMap">
    <field name="id" column="id" ops="eq,in"/>
    <field name="name" column="name" ops="eq,like"/>
    <sort name="id" column="id"/>
  </criteria>

  <pagination id="UserPage"/>
  <pagination id="UserCursor" mode="keyset">
    <field name="name" column="name" dir="asc"/>
    <field name="id" column="id" dir="asc"/>
  </pagination>

  <projection id="NameReport">
    <field name="name" column="name"/>
    <count name="total" column="*"/>
  </projection>

  <select id="find" resultMap="UserMap" criteria="UserCriteria" pagination="UserPage">
    SELECT id, email, name FROM users
  </select>

  <select id="next" resultMap="UserMap" pagination="UserCursor">
    SELECT id, email, name FROM users
  </select>

  <select id="report" resultType="array" projection="NameReport">
    SELECT /*projection*/ FROM users /*groupBy*/ ORDER BY name
  </select>
</mapper>
```

Каждый `id` в `criteria`, `projection` и `pagination` задаёт имя класса в пространстве имён маппера. Например, `UserCriteria` станет `App\Browse\UserCriteria`. У метода `find()` есть параметр ровно этого типа. Первые два запроса возвращают объекты, а последний — строки отчёта с ключами `name` и `total`.

```sh
php vendor/bin/archetype codegen --in mappers/browse.xml --out var/generated
```

### `browse.php`

```php
<?php
declare(strict_types=1);

use App\Browse\BrowseRegistry;
use App\Browse\NameReport;
use App\Browse\UserCriteria;
use App\Browse\UserCursor;
use App\Browse\UserPage;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$directory = BrowseRegistry::create($clients, new SessionContext());

$criteria = (new UserCriteria())->whereNameLike('A%')->orderByIdAsc();
$page = (new UserPage())->page(2, 1);
foreach ($directory->find($criteria, $page) as $user) {
    echo 'Page 2 — ', $user->name, PHP_EOL;
}

$cursor = (new UserCursor())->limit(2);
$first = $directory->next($cursor);
if ($first !== []) {
    $last = $first[array_key_last($first)];
    $cursor->after(['name' => $last->name, 'id' => $last->id]);
    foreach ($directory->next($cursor) as $user) {
        echo 'Next — ', $user->name, PHP_EOL;
    }
}

$db->update("INSERT INTO users (id, name, email) VALUES (15, 'Ada', 'ada2@example.org')");
$report = (new NameReport())->selectName()->selectTotal()->groupByName();
foreach ($directory->report($report) as $row) {
    echo $row['name'], ' — ', $row['total'], PHP_EOL;
}
```

Запустите `php browse.php`.

```text
Page 2 — Ada
Next — Maya
Ada — 2
Alex — 1
Maya — 1
```

У двух выборок разный порядок. В первой фильтр оставил Alex и Ada. По ID Alex идёт первым, поэтому на второй странице из одной строки оказалась Ada. Для курсора мы взяли всех пользователей и упорядочили их по имени. Первая порция закончилась на Alex, за ним идёт Maya. Перед отчётом мы добавили ещё одну Ada, и в группе с этим именем стало две строки.

**Попробуйте изменить пример.** Замените `whereNameLike('A%')` на `whereIdIn([])`. Первая строка вывода исчезнет. Курсор и отчёт продолжат работать со всеми строками, потому что критерии переданы только в `find()`.

## Criteria

`<field>` разрешает операции для поля, а `<sort>` — сортировку по нему. В примере можно отбирать пользователей по имени, но метода `orderByNameAsc()` у `UserCriteria` нет. Чтобы он появился, добавьте `<sort name="name" column="name"/>` внутрь `<criteria>` и повторите генерацию.

### Атрибуты

| Элемент | Атрибуты |
|---------|----------|
| `<criteria>` | `id` (обязательно), `resultMap` (обязательно) |
| `<field>` | `name` (обязательно), `column` (обязательно), `ops` (обязательно) |
| `<sort>` | `name` (обязательно), `column` (обязательно) |

В `ops` через запятую перечисляются `eq`, `ne`, `gt`, `gte`, `lt`, `lte`, `like`, `in`, `between`, `isNull` и `isNotNull`. Парсер приводит `isnull` и `isnotnull` к `isNull` и `isNotNull`.

Методы `where*` объединяются через `AND`. Пустой список для `in` даёт заведомо ложное условие `1=0`. Значения передаются отдельно от SQL. При выборе имён параметров генератор учитывает обе формы имени в PDO, например `__crit1` и `:__crit1`.

Методы `orderBy*` дополняют уже заданную сортировку. При отрицательном аргументе `limit()` и `offset()` используют ноль. У карты с коллекцией из `JOIN` есть [дополнительные ограничения](#страницы-и-коллекции).

## Projection

В `NameReport` мы объявили две возможности — выбрать колонку `name` и посчитать строки. Нужные выражения попадают в запрос только после вызовов `selectName()` и `selectTotal()`.

### Атрибуты

| Элемент | Атрибуты |
|---------|----------|
| `<projection>` | `id` (обязательно), `resultMap` (необязательно) |
| `<field>` | `name`, `column` |
| `<count>`, `<sum>`, `<min>`, `<max>`, `<avg>` | `name`, `column` |

Проекция должна объявлять хотя бы одно поле или агрегат. Каждое имя `name` уникально в пределах проекции и становится псевдонимом SQL. Например, PostgreSQL вернёт ключ `postCount` для `COUNT(*) AS "postCount"`. Если у проекции указан `resultMap`, его столбцы должны включать все такие имена.

Для `count` можно задать `column="*"`. Для `sum`, `min`, `max` и `avg` укажите имя столбца.

### Маркеры в SQL

Генератор заменяет отдельный комментарий `/*projection*/` списком выбранных выражений. Такой же текст внутри строкового литерала, кавычек или другого комментария остаётся без изменений.

Для запроса `report` из примера результат эквивалентен такому SQL.

```sql
SELECT name AS name, COUNT(*) AS total
FROM users GROUP BY name ORDER BY name
```

Поместите `/*groupBy*/` после фильтров и перед `HAVING`, `WINDOW` и `ORDER BY`. Маркер нужен при вызове `groupBy*()`. Для каждой выбранной колонки без агрегата укажите группировку, если запрос содержит агрегаты или вы задали хотя бы одну группировку. Если нужен только общий итог, достаточно `selectTotal()`. В таком запросе уберите и сортировку по имени.

### Ошибки при сборке отчёта

| Сообщение `apply()` | Как исправить |
|---|---|
| `Projection requires at least one field or aggregate` | Выберите хотя бы одно выражение через `select*()` |
| `Projection with aggregates requires groupBy` | Сгруппируйте выбранные поля без агрегата |
| `Projection field must be grouped` | Добавьте пропущенное поле в группировку |
| `Projection placeholder not found in SQL` | Укажите в `SELECT` маркер `/*projection*/` |
| `Projection groupBy placeholder not found in SQL` | Укажите маркер `/*groupBy*/` там, где нужна группировка |

## Pagination

### Переход по номеру страницы

По умолчанию `<pagination id="UserPage"/>` использует смещение. Вызов `page(3, 20)` запрашивает двадцать строк, пропуская первые сорок. Укажите устойчивый порядок, например по первичному ключу. Без него база может вернуть те же строки на другой странице.

Номер страницы начинается с единицы. Меньшее значение заменяется единицей. Размер ограничен снизу нулём. Смещение равно `(page - 1) * size`. Можно задать размер и смещение по отдельности через `limit()` и `offset()`. В этом режиме элементы `<field>` в `<pagination>` не допускаются.

Если смещение превышает `PHP_INT_MAX`, метод выбрасывает `OutOfRangeException` и сохраняет прежние настройки страницы. При вызове `offset()` без размера страницы генератор добавляет `LIMIT` со значением `PHP_INT_MAX`, если во внешнем запросе ещё нет `LIMIT` или `FETCH`. Так тот же запрос работает на SQLite, PostgreSQL, MySQL и MariaDB.

### Приоритет размера и смещения

При переходе по номеру страницы размер и смещение выбираются независимо. Для каждого ограничения приоритет имеет внешний SQL, затем Criteria, затем объект страницы. `FETCH FIRST` и `FETCH NEXT` задают размер. Форма `LIMIT offset, count` задаёт сразу оба ограничения.

Например, при `$criteria->offset(1)` и `$page->page(3, 2)` запрос получает `LIMIT 2 OFFSET 1`. Значение `limit(0)` даёт пустую страницу. Исходный объект страницы можно использовать повторно. Если в XML одновременно указаны `criteria` и `pagination` со смещением, сгенерированный метод вызывает `$criteria->apply($sql, $bind, $page)` и применяет ограничения один раз.

### Продолжение по курсору

Когда пользователь нажимает «Показать ещё», можно продолжить с последней увиденной строки. Сохраните значения **всех** полей сортировки. В нашем каталоге это имя и ID. Для ленты с новыми записями в начале возьмём другую пару — дату создания и ID.

```xml
<pagination id="UserKeyset" mode="keyset">
  <field name="createdAt" column="created_at" dir="desc"/>
  <field name="id" column="id" dir="desc"/>
</pagination>
```

Для режима `keyset` нужен хотя бы один `<field>`. Имена и значения `column` не должны повторяться. Направление `dir` принимает `asc` и `desc` в любом регистре.

Укажите поля в порядке сортировки. Их комбинация должна однозначно определять позицию строки. Здесь `id` задаёт порядок для записей с одинаковым `created_at`. Используйте столбцы без `NULL`.

- `after(array $cursor)` целиком заменяет курсор. `after([])` возвращает на первую страницу, сохраняя `limit`.
- `afterCreatedAt(...)` и `afterId(...)` изменяют по одному полю.
- Неизвестное поле или значение `null` вызывает исключение и оставляет предыдущий курсор без изменений.
- `offset(...)` и `page(...)` выбрасывают `RuntimeException`.

### Как курсор ограничивает выборку

Допустим, последняя строка создана в полдень и имеет ID 42. При сортировке по убыванию нужны все более ранние записи, а среди созданных ровно в полдень — записи с ID меньше 42. Поэтому в условии два сравнения даты.

```sql
WHERE (created_at < :__page0)
   OR (created_at = :__page1 AND id < :__page2)
ORDER BY created_at DESC, id DESC
```

Значения курсора передаются параметрами `:__page*`. Если установлен только один из двух ключей, `apply()` сообщит `Missing cursor value for keyset field: ...`. Для первой страницы оставьте курсор пустым.

В [примере с четырьмя полями](../../../tests/fixtures/xml/codegen/codegen-pagination-mixed.xml) записи идут в порядке `author_id ASC, status DESC, title ASC, id DESC`. Для перехода на следующую страницу передайте значения последней строки под **именами полей** из XML. Благодаря псевдониму `author` в SQL подходит вся строка.

```php
use Archetype\Codegen\Pagination\Mixed\PostOrder;

$sql = 'SELECT author_id AS author, status, title, id FROM posts';
$page = (new PostOrder())->limit(20);
$query = $page->apply($sql);
$rows = $db->select($query['sql'], $query['bind']);
if ($rows !== []) {
    $query = $page->after(end($rows))->apply($sql);
    $next = $db->select($query['sql'], $query['bind']);
}
```

При обновлении перегенерируйте классы пагинации. Начиная с трёх полей генератор группирует сравнения. В примере для перехода нужны восемь разных параметров вместо десяти. Номера `__page` могут измениться. Используйте SQL и привязки из одного вызова `apply()`.

- Порядок задают поля `<pagination>`, размер страницы задаёт `limit()`. Удалите внешние `ORDER BY`, `LIMIT`, `OFFSET` и `FETCH` из SQL. В Criteria для этого запроса используйте только условия отбора.
- `UNION`, `INTERSECT` и `EXCEPT` можно поместить в подзапрос. Внутренние сортировки и ограничения подзапроса сохраняются.
- Статический SQL проверяется при разборе XML, динамический запрос проверяется при вызове `apply()`.

### Страницы и коллекции

Если `resultMap` собирает коллекцию из строк одного `JOIN`, один родитель может занимать несколько строк. Например, `LIMIT 1` для заказа с двумя позициями вернёт только первую позицию. Следующая страница по ключу заказа пропустит вторую.

Компилятор отклоняет `pagination` для такого `resultMap`, в том числе при коллекции внутри встроенной `association`. У его Criteria остаются фильтры и сортировка, а `limit()` и `offset()` не генерируются.

Для постраничного чтения выбирайте в основном запросе по строке на родителя. Загружайте коллекцию через отдельный `select` или [пакетный запрос](batch-select.md). При такой загрузке можно явно указать `resultMap` у связи, например для каскадной записи. В этом случае пагинация по-прежнему ограничивает только родителей. Если раньше в сгенерированном классе Criteria отсутствовали методы ограничения строк, перегенерируйте классы маппера вместе. При явном ограничении в SQL учитывайте кратность строк самостоятельно.

## В каком порядке маппер собирает запрос

1. Маппер собирает SQL и привязки, добавляет общие фильтры маппера.
2. Проекция формирует список выражений и группировку.
3. Criteria добавляет условия и сортировку. Условия попадают перед группировкой и именованными окнами.
4. При переходе по номеру страницы маппер объединяет ограничения Criteria и страницы. Для курсора он проверяет исходный запрос, затем применяет курсор, порядок и размер.
5. Если задан `lock`, маппер добавляет [блокировку строк](pessimistic-locking.md) в синтаксисе выбранной СУБД.

## Если запрос не генерируется

1. Убедитесь, что `criteria`, `projection` и `pagination` подключены к `<select>`. Если у маппера есть `interface`, у метода нужен аргумент соответствующего класса для каждого подключённого элемента.
2. Сверьте карты. Для `criteria` у запроса и критериев должна быть одна и та же `resultMap`. Если у проекции указана карта, она тоже должна совпадать с картой запроса. Для `resultType="array"` оставьте проекцию без карты, как в `report`.
3. Проверьте маркер `/*projection*/`. Для статического SQL его ищет парсер. В динамическом запросе он должен остаться после выбора веток.
4. Проверьте имена. Колонки должны быть допустимыми SQL-идентификаторами, имена классов и методов — различимыми в PHP. Например, `PostPage` и `postpage` совпадают. При автозагрузке по PSR-0 подчёркивание в имени класса становится разделителем каталогов. [`codegen --dry-run`](cli-reference.md) поможет найти пересечения между файлами и ошибки вида `Generated ... method name collision`.

## Если параметры приходят из формы

Свяжите каждый вариант сортировки или фильтра с конкретным сгенерированным методом. Ограничьте число значений в `IN` и размер страницы. Для длинной ленты с большим смещением рассмотрите курсор. Если в базовом SQL остались [текстовые подстановки](dynamic-sql-reference.md#textsubstitution-), их нужно ограничивать отдельно.

## См. также

- [Как передать подзапрос и его параметры](bindable-query.md)
- [XML-маппинг (основы)](xml-mapping.md)
- [Элементы и атрибуты XML-маппера](xml-mapping-reference.md)
- [Динамический SQL](dynamic-sql-reference.md)
- [Пессимистическая блокировка](pessimistic-locking.md)
