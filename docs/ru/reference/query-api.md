# Criteria, Projection, Pagination

`Query API` в Archetype — это генерация типизированных helper-классов для фильтрации (`criteria`), SELECT-листа (`projection`) и пагинации (`pagination`) с безопасной подстановкой bind-параметров.

## Что генерируется

Для каждого блока XML:

- `<criteria id="...">` -> класс `${id}` с `where*`, `orderBy*`, `apply(...)` и, если допустима пагинация, `limit/offset`.
- `<projection id="...">` -> класс `${id}` с `select*`, `groupBy*`, `apply(...)`.
- `<pagination id="...">` -> класс `${id}` с `page/limit/offset` (offset mode) или `after*` (keyset mode), `apply(...)`.

Значение `id` задаёт имя PHP-класса в пространстве имён маппера. Выбирайте допустимые имена без зарезервированных
слов. Например, `PostPage` и `postpage` совпадают для PHP. Учитывайте и путь PSR-0, где подчёркивание в имени
класса становится разделителем каталогов. Проверить конфликты между файлами можно через [codegen --dry-run](cli-reference.md).

`<select ... criteria="..." projection="..." pagination="...">` подключает эти классы в сгенерированный data-access метод.

Если у mapper задан `interface`, parser требует параметр соответствующего типа:

- `criteria` -> параметр типа `Namespace\CriteriaId`
- `projection` -> параметр типа `Namespace\ProjectionId`
- `pagination` -> параметр типа `Namespace\PaginationId`

## Когда применять

- Нужен безопасный и типизированный “поисковый API” поверх SQL: фильтры, сортировка, page/limit.
- Нужно дать потребителям запроса выбор набора полей (projection), но не позволять “произвольный SQL”.
- Нужна предсказуемая пагинация для больших таблиц: keyset mode вместо `OFFSET`-сканов.
- Хотите централизовать правила: какие поля можно фильтровать/сортировать/агрегировать, и в каком виде.

### Пример из жизни

Есть экран “Пользователи”:

- фильтры: `status IN (...)`, `email LIKE ...`, `createdAt between ...`
- сортировка: по `createdAt` или `id`
- пагинация: “вниз по ленте” без провалов по производительности

Вместо того, чтобы собирать SQL из входных параметров вручную, вы объявляете allowlist в XML (`<criteria>`, `<projection>`, `<pagination>`), а дальше используете только сгенерированные методы.

## Criteria

### XML

```xml
<criteria id="UserCriteria" resultMap="UserMap">
  <field name="id" column="id" ops="eq,in"/>
  <field name="email" column="email" ops="eq,like"/>
  <field name="status" column="status" ops="eq,in,isNull,isNotNull"/>
  <sort name="id" column="id"/>
  <sort name="email" column="email"/>
</criteria>
```

### Атрибуты

| Элемент | Атрибуты |
|---------|----------|
| `<criteria>` | `id` (обяз.), `resultMap` (обяз.) |
| `<field>` | `name` (обяз.), `column` (обяз.), `ops` (обяз.) |
| `<sort>` | `name` (обяз.), `column` (обяз.) |

Поддерживаемые `ops`:

- `eq`, `ne`, `gt`, `gte`, `lt`, `lte`, `like`, `in`, `between`, `isNull`, `isNotNull`
- parser также принимает `isnull`/`isnotnull` и нормализует в `isNull`/`isNotNull`

### Поведение runtime

- Все условия из `where*` объединяются через `AND`.
- `in([])` безопасно превращается в `1=0`.
- Значения условий передаются отдельно от SQL. При выборе имён параметров генератор учитывает обе записи одного имени в PDO, например `__crit1` и `:__crit1`.
- `limit()`/`offset()` принимают `int` и приводят к `max(0, value)`.
- Методы `orderBy*` дополняют уже заданный порядок сортировки.

### Подключение к `<select>`

```xml
<select id="findUsers" resultMap="UserMap" criteria="UserCriteria">
  SELECT id, email, status
  FROM users
</select>
```

```php
/** @return User[] */
public function findUsers(UserCriteria $criteria): array;
```

## Projection

### XML

```xml
<projection id="UserStatsProjection" resultMap="UserStatMap">
  <field name="status" column="status"/>
  <count name="total" column="id"/>
</projection>
```

### Атрибуты

| Элемент | Атрибуты |
|---------|----------|
| `<projection>` | `id` (обяз.), `resultMap` (опц.) |
| `<field>` | `name`, `column` |
| `<count|sum|min|max|avg>` | `name`, `column` |

Проекция должна объявлять хотя бы одно поле или агрегат. Каждое имя `name` уникально в пределах проекции и становится псевдонимом SQL. Например, PostgreSQL вернёт ключ `postCount` для `COUNT(*) AS "postCount"`. Если у проекции указан `resultMap`, его столбцы должны включать все такие имена.

Для `count` можно задать `column="*"`. Для `sum`, `min`, `max` и `avg` укажите имя столбца.

### Маркеры в SQL

Генератор заменяет отдельный комментарий `/*projection*/` списком выбранных выражений. Такой же текст внутри строкового литерала, кавычек или другого комментария остаётся без изменений.

```xml
<select id="findUserStats" resultMap="UserStatMap" projection="UserStatsProjection">
  SELECT /*projection*/
  FROM users
  /*groupBy*/
</select>
```

Поместите `/*groupBy*/` после фильтров и перед `HAVING`, `WINDOW` и `ORDER BY`. Маркер нужен при вызове `groupBy*()`. Для каждой выбранной колонки без агрегата укажите группировку, если запрос содержит агрегаты или вы задали хотя бы одну группировку. Например, для подсчёта пользователей по статусу вызовите `selectStatus()->selectTotal()->groupByStatus()`. Для одного `selectTotal()` группировка не нужна.

### Ошибки runtime `Projection::apply(...)`

- Не выбрано ни одного `select*` -> `Projection requires at least one field or aggregate`.
- Выбраны и fields, и aggregates, но нет `groupBy*` -> `Projection with aggregates requires groupBy`.
- Выбрано поле вне группировки -> `Projection field must be grouped`.
- Нет `/*projection*/` -> `Projection placeholder not found in SQL`.
- Есть groupBy, но нет `/*groupBy*/` -> `Projection groupBy placeholder not found in SQL`.

## Pagination

### Offset mode (по умолчанию)

```xml
<pagination id="UserPage"/>
```

API:

- `page(int $page, int $size)` -> выставляет `limit/offset`
- `limit(int $limit)`
- `offset(int $offset)`

`page()` делает:

- `page = max(1, page)`
- `size = max(0, size)`
- `limit = size`
- `offset = (page - 1) * size`

Если смещение превышает `PHP_INT_MAX`, метод выбрасывает `OutOfRangeException` и сохраняет прежние настройки страницы. При вызове `offset()` без размера страницы генератор добавляет `LIMIT` со значением `PHP_INT_MAX`, если во внешнем запросе ещё нет `LIMIT` или `FETCH`. Так тот же запрос работает на SQLite, PostgreSQL, MySQL и MariaDB.

### Keyset mode

```xml
<pagination id="UserKeyset" mode="keyset">
  <field name="createdAt" column="created_at" dir="desc"/>
  <field name="id" column="id" dir="desc"/>
</pagination>
```

Ограничения parser:

- `mode="offset"` -> `<field>` запрещены
- `mode="keyset"` требует хотя бы один `<field>`. Имена полей и записи `column` не должны повторяться.
- `dir` только `asc|desc` (регистр не важен)

Укажите поля в порядке сортировки. Их комбинация должна однозначно определять позицию строки. Здесь `id` задаёт порядок для записей с одинаковым `created_at`. Используйте столбцы без `NULL`.

- `after(array $cursor)` целиком заменяет курсор. `after([])` возвращает на первую страницу, сохраняя `limit`.
- `afterCreatedAt(...)` и `afterId(...)` изменяют по одному полю.
- Неизвестное поле или значение `null` вызывает исключение и оставляет предыдущий курсор без изменений.
- `offset(...)` и `page(...)` выбрасывают `RuntimeException`.

### Как строится keyset SQL

Для полей `[created_at DESC, id DESC]` генерируется лексикографический фильтр через OR-цепочку, например:

```sql
WHERE (created_at < :__page0)
   OR (created_at = :__page1 AND id < :__page2)
ORDER BY created_at DESC, id DESC
```

Нюансы:

- Все cursor-значения идут в bind (`:__page*`), без конкатенации в SQL.
- Если cursor задан частично, `apply()` бросит `Missing cursor value for keyset field: ...`.
- Порядок задают поля `<pagination>`, размер страницы задаёт `limit()`. Удалите внешние `ORDER BY`, `LIMIT`, `OFFSET` и `FETCH` из SQL. В Criteria для этого запроса используйте только условия отбора.
- `UNION`, `INTERSECT` и `EXCEPT` можно поместить в подзапрос. Внутренние сортировки и ограничения подзапроса сохраняются.
- Статический SQL проверяется при разборе XML, динамический запрос проверяется при вызове `apply()`.

### Страницы и коллекции

Если `resultMap` собирает коллекцию из строк одного `JOIN`, один родитель может занимать несколько строк. Например, `LIMIT 1` для заказа с двумя позициями вернёт только первую позицию. Следующая страница по ключу заказа пропустит вторую.

Парсер отклоняет `pagination` для такого `resultMap`, в том числе при коллекции внутри `association`. У его Criteria остаются фильтры и сортировка, а `limit()` и `offset()` не генерируются. Для постраничного чтения выбирайте в основном запросе по строке на родителя. Загружайте коллекцию через отдельный `select` или [пакетный запрос](batch-select.md). Учитывайте кратность строк самостоятельно, если задаёте ограничение прямо в SQL.

## Порядок применения в select

1. Маппер собирает SQL и привязки, добавляет условия политик доступа.
2. Проекция формирует список выражений и группировку.
3. Criteria добавляет условия и сортировку. Условия попадают перед группировкой и именованными окнами.
4. Для offset-пагинации маппер объединяет ограничения Criteria и страницы. Для keyset он проверяет исходный запрос, затем применяет курсор, порядок и размер.
5. Если задан `lock`, маппер добавляет [блокировку строк](pessimistic-locking.md) в синтаксисе выбранной СУБД.

## Заметки по безопасности

- Criteria/Projection/Pagination проектируются как allowlist: колонка и операция берутся из XML, а значения всегда уходят в bind-параметры.
- Не принимайте от пользователя “сырые” имена колонок/`ORDER BY`/`SELECT`-листы: маппьте вход в вызовы сгенерированных методов.
- `IN (...)`: `in([])` безопасно превращается в `1=0`, но большой список значений может превратить запрос в DoS. Ограничивайте размер входного массива.
- Offset pagination: большие `page/offset` создают тяжелые сканы. Для публичных/неограниченных списков предпочитайте keyset mode и ставьте верхнюю границу на `limit`.
- Если вы используете text substitution (см. Dynamic SQL), следите, чтобы подстановки были только по безопасным allowlist-правилам: Query API защищает bind-параметры, но не может “обезопасить” произвольные текстовые вставки.

## Ограничения и ошибки

- `criteria/projection/pagination` разрешены только для `<select>`.
- `criteria` требует `resultMap` у statement (select только с `resultType` не может использовать criteria).
- `criteria` должен ссылаться на тот же `resultMap`, что и statement.
- `projection` с `resultMap` должен ссылаться на тот же `resultMap`, что и statement.
- `projection` с `resultMap` нельзя комбинировать с `resultType`.
- Для статического SQL parser требует `/*projection*/`, если указан `projection` (для dynamic SQL placeholder проверяется runtime).
- Валидация колонок в `criteria/projection/pagination` идёт через SQL identifier checks (защита от небезопасных значений).
- Есть проверка коллизий имён сгенерированных методов (`Generated ... method name collision`).

### Приоритет размера и смещения

В режиме offset размер и смещение выбираются независимо. Для каждого ограничения приоритет имеет внешний SQL, затем Criteria, затем объект страницы. `FETCH FIRST` и `FETCH NEXT` задают размер. Форма `LIMIT offset, count` задаёт сразу оба ограничения.

Например, при `$criteria->offset(1)` и `$page->page(3, 2)` запрос получает `LIMIT 2 OFFSET 1`. Значение `limit(0)` даёт пустую страницу. Исходный объект страницы можно использовать повторно. Если в XML одновременно указаны `criteria` и offset-`pagination`, сгенерированный метод вызывает `$criteria->apply($sql, $bind, $page)` и применяет ограничения один раз.

## См. также

- [BindableQuery и Query Builder](bindable-query.md) — fluent builder и bind merge через `${...}`
- [XML-маппинг (основы)](xml-mapping.md)
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [Динамический SQL](dynamic-sql-reference.md)
- [Пессимистичные блокировки](pessimistic-locking.md)
