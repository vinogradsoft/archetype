# 🔎 Criteria, Projection, Pagination

`Query API` в Archetype — это генерация типизированных helper-классов для фильтрации (`criteria`), SELECT-листа (`projection`) и пагинации (`pagination`) с безопасной подстановкой bind-параметров.

---

## 📋 Содержание

1. [Что генерируется](#-что-генерируется)
2. [Criteria](#-criteria)
3. [Projection](#-projection)
4. [Pagination](#-pagination)
5. [Порядок применения в select](#-порядок-применения-в-select)
6. [Ограничения и ошибки](#-ограничения-и-ошибки)

---

## ⚙️ Что генерируется

Для каждого блока XML:

- `<criteria id="...">` -> класс `${id}` с `where*`, `orderBy*`, `limit/offset`, `apply(...)`.
- `<projection id="...">` -> класс `${id}` с `select*`, `groupBy*`, `apply(...)`.
- `<pagination id="...">` -> класс `${id}` с `page/limit/offset` (offset mode) или `after*` (keyset mode), `apply(...)`.

`<select ... criteria="..." projection="..." pagination="...">` подключает эти классы в сгенерированный data-access метод.

Если у mapper задан `interface`, parser требует параметр соответствующего типа:

- `criteria` -> параметр типа `Namespace\CriteriaId`
- `projection` -> параметр типа `Namespace\ProjectionId`
- `pagination` -> параметр типа `Namespace\PaginationId`

---

## ✅ Когда применять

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

---

## 🔍 Criteria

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
- Все значения уходят в bind-параметры (`:__crit1`, `:__crit2`, ...).
- `limit()`/`offset()` принимают `int` и приводят к `max(0, value)`.
- Сортировки добавляются через `appendOrderByClauses(...)`.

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

---

## 📊 Projection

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

Нюансы:

- Для aggregate `column` допускает SQL identifier или `*` (например, `COUNT(*)`).
- При `projection resultMap="..."` parser валидирует, что alias-имена `name` есть в указанном `resultMap`.

### Placeholder-правила

В SQL должен быть placeholder `/*projection*/`.

```xml
<select id="findUserStats" resultMap="UserStatMap" projection="UserStatsProjection">
  SELECT /*projection*/
  FROM users
  /*groupBy*/
</select>
```

`/*groupBy*/` обязателен только если реально вызваны `groupBy*()` методы.

### Ошибки runtime `Projection::apply(...)`

- Не выбрано ни одного `select*` -> `Projection requires at least one field or aggregate`.
- Выбраны и fields, и aggregates, но нет `groupBy*` -> `Projection with aggregates requires groupBy`.
- Нет `/*projection*/` -> `Projection placeholder not found in SQL`.
- Есть groupBy, но нет `/*groupBy*/` -> `Projection groupBy placeholder not found in SQL`.

---

## 📄 Pagination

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

### Keyset mode

```xml
<pagination id="UserKeyset" mode="keyset">
  <field name="createdAt" column="created_at" dir="desc"/>
  <field name="id" column="id" dir="desc"/>
</pagination>
```

Ограничения parser:

- `mode="offset"` -> `<field>` запрещены
- `mode="keyset"` -> нужен минимум один `<field>`
- `dir` только `asc|desc` (регистр не важен)

API keyset:

- `after(array $cursor)` — принимает только объявленные field-ключи
- `afterCreatedAt(...)`, `afterId(...)` — field-specific cursor setters
- `offset(...)` и `page(...)` выбрасывают `RuntimeException` в keyset mode

### Как строится keyset SQL

Для полей `[created_at DESC, id DESC]` генерируется лексикографический фильтр через OR-цепочку, например:

```sql
WHERE (created_at < :__page1)
   OR (created_at = :__page2 AND id < :__page3)
ORDER BY created_at DESC, id DESC
```

Нюансы:

- Все cursor-значения идут в bind (`:__page*`), без конкатенации в SQL.
- Если cursor задан частично, `apply()` бросит `Missing cursor value for keyset field: ...`.
- `ORDER BY` по keyset fields добавляется всегда (даже если cursor пустой).
- `limit()` работает и в keyset mode.

---

## 📐 Порядок применения в select

В сгенерированном data-access pipeline:

1. Базовый SQL (static/dynamic).
2. Statement-level модификации SQL (text substitution, policy where, policy scope bind merge).
3. `projection->apply($sql)`.
4. `criteria->apply($sql, $bind)`.
5. `pagination->apply($sql, $bind)`.
6. Lock (`FOR UPDATE` / `FOR SHARE`), если задан.

Это значит, что при комбинации `criteria + pagination` сначала применяется criteria.

---

## 🔐 Заметки по безопасности

- Criteria/Projection/Pagination проектируются как allowlist: колонка и операция берутся из XML, а значения всегда уходят в bind-параметры.
- Не принимайте от пользователя “сырые” имена колонок/`ORDER BY`/`SELECT`-листы: маппьте вход в вызовы сгенерированных методов.
- `IN (...)`: `in([])` безопасно превращается в `1=0`, но большой список значений может превратить запрос в DoS. Ограничивайте размер входного массива.
- Offset pagination: большие `page/offset` создают тяжелые сканы. Для публичных/неограниченных списков предпочитайте keyset mode и ставьте верхнюю границу на `limit`.
- Если вы используете text substitution (см. Dynamic SQL), следите, чтобы подстановки были только по безопасным allowlist-правилам: Query API защищает bind-параметры, но не может “обезопасить” произвольные текстовые вставки.

---

## ⚠️ Ограничения и ошибки

- `criteria/projection/pagination` разрешены только для `<select>`.
- `criteria` требует `resultMap` у statement (select только с `resultType` не может использовать criteria).
- `criteria` должен ссылаться на тот же `resultMap`, что и statement.
- `projection` с `resultMap` должен ссылаться на тот же `resultMap`, что и statement.
- `projection` с `resultMap` нельзя комбинировать с `resultType`.
- Для статического SQL parser требует `/*projection*/`, если указан `projection` (для dynamic SQL placeholder проверяется runtime).
- Валидация колонок в `criteria/projection/pagination` идёт через SQL identifier checks (защита от небезопасных значений).
- Есть проверка коллизий имён сгенерированных методов (`Generated ... method name collision`).

### Правило `limit/offset` конфликтов

- `appendLimitClause(...)` и `appendOffsetClause(...)` не перезаписывают уже существующие `LIMIT/OFFSET` в SQL.
- Если `limit/offset` заданы и в `criteria`, и в `pagination`, приоритет фактически у `criteria` (pagination применится позже и увидит уже добавленные секции).
- Это не parser-ошибка: запрос остаётся валидным.

---

## 🔗 См. также

- [BindableQuery и Query Builder](bindable-query.md) — fluent builder и bind merge через `${...}`
- [XML-маппинг (основы)](xml-mapping.md)
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [Динамический SQL](dynamic-sql-reference.md)
- [Пессимистичные блокировки](pessimistic-locking.md)
