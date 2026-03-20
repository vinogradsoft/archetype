# 🔍 Сложные запросы

Рецепты для типовых сценариев за пределами базового CRUD:
отчёты с агрегацией, фильтры с пагинацией, подзапросы, полнотекстовый поиск.

---

## 📋 Содержание

1. [Отчёт с GROUP BY и агрегатами](#-отчёт-с-group-by-и-агрегатами)
2. [Каталог с фильтрами и пагинацией](#-каталог-с-фильтрами-и-пагинацией)
3. [Подзапрос в WHERE](#-подзапрос-в-where)
4. [Полнотекстовый поиск (PostgreSQL)](#-полнотекстовый-поиск-postgresql)
5. [EXISTS-проверка](#-exists-проверка)
6. [Сложная сортировка через allowlist](#-сложная-сортировка-через-allowlist)
7. [Dynamic Repository — замена QueryBuilder](#-dynamic-repository--замена-querybuilder)
8. [Raw Query Repository — полностью динамический SQL](#-raw-query-repository--полностью-динамический-sql)
9. [Query Builder — ad-hoc запросы с безопасным bind](#-query-builder--ad-hoc-запросы-с-безопасным-bind)

---

## 📊 Отчёт с GROUP BY и агрегатами

**Задача:** сумма продаж по месяцам за указанный период.

### Интерфейс

```php
interface ReportRepository
{
    /** @return array */
    public function salesByMonth(string $dateFrom, string $dateTo): array;
}
```

### XML

```xml
<select id="salesByMonth" resultType="array">
  SELECT
    TO_CHAR(o.created_at, 'YYYY-MM') AS month,
    COUNT(*)                          AS order_count,
    SUM(oi.quantity * oi.price)       AS total_amount
  FROM orders o
  JOIN order_items oi ON oi.order_id = o.id
  WHERE o.created_at >= #{dateFrom}::timestamp
    AND o.created_at &lt; #{dateTo}::timestamp
  GROUP BY TO_CHAR(o.created_at, 'YYYY-MM')
  ORDER BY month
</select>
```

**Замечание:** `resultType="array"` возвращает массив ассоциативных массивов — удобно для отчётов,
где нет доменной сущности. Если нужна типизация, создайте DTO и используйте `resultMap`.

> В XML символ `<` нужно экранировать как `&lt;`. Альтернатива — `CDATA`:
> ```xml
> <![CDATA[ AND o.created_at < #{dateTo}::timestamp ]]>
> ```

---

## 🛒 Каталог с фильтрами и пагинацией

**Задача:** список товаров с опциональными фильтрами (категория, цена от-до, поиск по имени)
и пагинацией LIMIT/OFFSET.

### Интерфейс

```php
interface ProductRepository
{
    /** @return Product[] */
    public function findProducts(
        ?int $categoryId,
        ?int $priceMin,
        ?int $priceMax,
        ?string $search,
        int $limit,
        int $offset
    ): array;
}
```

### XML

```xml
<select id="findProducts" resultMap="ProductMap">
  SELECT p.id, p.name, p.price, p.category_id
  FROM products p
  <where>
    <if test="categoryId != null">
      p.category_id = #{categoryId}
    </if>
    <if test="priceMin != null">
      AND p.price >= #{priceMin}
    </if>
    <if test="priceMax != null">
      AND p.price &lt;= #{priceMax}
    </if>
    <if test="search != null">
      AND p.name ILIKE '%' || #{search} || '%'
    </if>
  </where>
  ORDER BY p.name
  LIMIT #{limit} OFFSET #{offset}
</select>
```

**Как работает `<where>`:**
- Если ни один `<if>` не сработал, `WHERE` не добавляется.
- Лишние `AND` в начале автоматически удаляются.
- Каждый фильтр независим: можно передать любую комбинацию.

> Для строгой пагинации (keyset / cursor-based) смотрите
> [Query API — pagination](../reference/query-api.md).

---

## 🔗 Подзапрос в WHERE

**Задача:** найти клиентов, у которых есть хотя бы один заказ со статусом "completed".

### Интерфейс

```php
interface CustomerRepository
{
    /** @return Customer[] */
    public function findCustomersWithCompletedOrders(): array;
}
```

### XML

```xml
<select id="findCustomersWithCompletedOrders" resultMap="CustomerMap">
  SELECT c.id, c.name, c.email
  FROM customers c
  WHERE EXISTS (
    SELECT 1 FROM orders o
    WHERE o.customer_id = c.id
      AND o.status = 'completed'
  )
  ORDER BY c.name
</select>
```

**Замечание:** подзапросы работают без ограничений — SQL в Archetype пишется напрямую.
Если подзапрос повторяется в нескольких select, вынесите его в `<sql>` фрагмент:

```xml
<sql id="HasCompletedOrder">
  EXISTS (
    SELECT 1 FROM orders o
    WHERE o.customer_id = c.id AND o.status = 'completed'
  )
</sql>

<select id="findCustomersWithCompletedOrders" resultMap="CustomerMap">
  SELECT c.id, c.name, c.email
  FROM customers c
  WHERE <include refid="HasCompletedOrder"/>
  ORDER BY c.name
</select>
```

---

## 🔎 Полнотекстовый поиск (PostgreSQL)

**Задача:** поиск товаров по `tsvector` с ранжированием.

### Интерфейс

```php
interface ProductRepository
{
    /** @return Product[] */
    public function searchProducts(string $query, int $limit): array;
}
```

### XML

```xml
<select id="searchProducts" resultMap="ProductMap">
  SELECT p.id, p.name, p.price,
         ts_rank(p.search_vector, websearch_to_tsquery('russian', #{query})) AS rank
  FROM products p
  WHERE p.search_vector @@ websearch_to_tsquery('russian', #{query})
  ORDER BY rank DESC
  LIMIT #{limit}
</select>
```

**Замечание:** platform-specific SQL — одна из сильных сторон Archetype.
Вы контролируете запрос целиком: `tsvector`, `GIN`-индексы, `ts_rank` — всё доступно напрямую.

---

## ✅ EXISTS-проверка

**Задача:** быстро проверить, существует ли запись (без загрузки данных).

### Интерфейс

```php
interface UserRepository
{
    public function emailExists(string $email): bool;
}
```

### XML

```xml
<select id="emailExists" resultType="bool">
  SELECT EXISTS (
    SELECT 1 FROM users WHERE email = #{email}
  )
</select>
```

Return type `bool` + `resultType="bool"` — Archetype приведёт результат к boolean.

---

## 🔀 Сложная сортировка через allowlist

**Задача:** пользователь выбирает поле сортировки из UI (name, price, created_at).
Нельзя подставлять user input в SQL напрямую.

### Интерфейс

```php
interface ProductRepository
{
    /** @return Product[] */
    public function listProducts(string $sortKey): array;
}
```

### Сервис (PHP)

```php
use Archetype\Codegen\Runtime\SqlHelper;

// Маппинг внешних ключей на безопасные SQL-фрагменты
$sortColumn = SqlHelper::identifierFromAllowlist($sortKey, [
    'name'       => 'p.name',
    'price'      => 'p.price',
    'newest'     => 'p.created_at DESC',
    'cheapest'   => 'p.price ASC',
]);

$products = $productMapper->listProducts($sortColumn);
```

### XML

```xml
<mapper namespace="App\Product" textSubstitution="identifier">
  <select id="listProducts" resultMap="ProductMap">
    SELECT p.id, p.name, p.price
    FROM products p
    ORDER BY ${sortKey}
  </select>
</mapper>
```

**Как это работает:**
1. `SqlHelper::identifierFromAllowlist()` принимает внешний ключ и возвращает безопасный фрагмент из allowlist.
2. `textSubstitution="identifier"` дополнительно валидирует syntax подставляемого значения.
3. Если ключ не в allowlist — exception. SQL-инъекция невозможна.

Подробнее: [Безопасность — text substitution](../reference/security.md).

---

## 🏗️ Dynamic Repository — замена QueryBuilder

**Задача:** типичный CRUD-репозиторий с гибким поиском: произвольные фильтры, сортировка
от пользователя, keyset-пагинация, partial update — всё через один mapper.

Это паттерн, который в Doctrine решается через `QueryBuilder`. В Archetype комбинация
dynamic SQL + criteria + pagination покрывает те же сценарии декларативно.

### Интерфейс

```php
interface ProductRepository
{
    /** @return Product[] */
    public function search(ProductCriteria $criteria, ProductPage $page): array;

    public function countByFilter(
        ?int $categoryId,
        ?string $status,
        ?string $search,
    ): int;

    public function updatePartial(
        int $id,
        ?string $name,
        ?int $price,
        ?string $status,
    ): void;
}
```

### XML — criteria + keyset pagination

```xml
<criteria id="ProductCriteria" resultMap="ProductMap">
  <field name="categoryId" column="p.category_id" ops="eq,in"/>
  <field name="status"     column="p.status"       ops="eq,in,isNull"/>
  <field name="price"      column="p.price"        ops="gte,lte,between"/>
  <field name="name"       column="p.name"          ops="like"/>
  <sort  name="price"      column="p.price"/>
  <sort  name="name"       column="p.name"/>
  <sort  name="createdAt"  column="p.created_at"/>
</criteria>

<pagination id="ProductPage" mode="keyset">
  <field name="createdAt" column="p.created_at" dir="desc"/>
  <field name="id"        column="p.id"         dir="desc"/>
</pagination>
```

### XML — search (criteria + pagination вместо QueryBuilder)

```xml
<select id="search" resultMap="ProductMap"
        criteria="ProductCriteria" pagination="ProductPage">
  SELECT p.id, p.name, p.price, p.status, p.category_id, p.created_at
  FROM products p
</select>
```

Один `<select>` — а клиентский код может:
- фильтровать по любой комбинации полей (`.whereStatus('active')`, `.wherePriceBetween(100, 500)`)
- сортировать по allowlist-полям (`.orderByPrice('asc')`)
- paginate keyset-курсором (`.afterCreatedAt($lastDate)->afterId($lastId)`)

### XML — count с dynamic SQL (аналог `->select('COUNT(*)')->from(...)`)

```xml
<select id="countByFilter" resultType="int">
  SELECT COUNT(*)
  FROM products p
  <where>
    <if test="categoryId != null">
      AND p.category_id = #{categoryId}
    </if>
    <if test="status != null">
      AND p.status = #{status}
    </if>
    <if test="search != null">
      AND p.name ILIKE '%' || #{search} || '%'
    </if>
  </where>
</select>
```

### XML — partial update (аналог `$qb->update()->set(...)`)

```xml
<update id="updatePartial">
  UPDATE products
  <set>
    <if test="name != null">
      name = #{name},
    </if>
    <if test="price != null">
      price = #{price},
    </if>
    <if test="status != null">
      status = #{status},
    </if>
  </set>
  WHERE id = #{id}
</update>
```

### PHP — использование

```php
// Поиск: фильтр + сортировка + keyset-пагинация
$criteria = ProductCriteria::create()
    ->whereStatus('active')
    ->wherePriceBetween(100, 500)
    ->orderByPrice('asc');

$page = ProductPage::create()
    ->afterCreatedAt($cursor->createdAt)
    ->afterId($cursor->id)
    ->limit(20);

$products = $productMapper->search($criteria, $page);

// Count с фильтрами
$total = $productMapper->countByFilter(
    categoryId: $request->categoryId,
    status: 'active',
    search: $request->q,
);

// Partial update — обновляются только переданные поля
$productMapper->updatePartial(
    id: 42,
    name: 'New Name',
    price: null,    // не обновится — <if test="price != null"> = false
    status: null,   // не обновится
);
```

### Сравнение с Doctrine QueryBuilder

| Doctrine QueryBuilder | Archetype эквивалент |
|-----------------------|---------------------|
| `->select('p')` | `<select>` + `resultMap` |
| `->from(Product::class, 'p')` | `FROM products p` в SQL |
| `->andWhere('p.status = :s')` | `<if test="status != null">` или `criteria.whereStatus()` |
| `->orderBy('p.price', 'ASC')` | `criteria.orderByPrice('asc')` или `${orderBy}` |
| `->setMaxResults(20)` | `pagination.limit(20)` или `LIMIT #{limit}` |
| `->setFirstResult(40)` | `pagination.offset(40)` или keyset cursor |
| `->getQuery()->getResult()` | `$mapper->search($criteria, $page)` |

**Что Archetype не покрывает в этом паттерне:**
- Программное добавление JOIN, которого нет в XML (для ad-hoc отчётов нужен отдельный statement).
- Произвольный SELECT-лист в runtime (используйте `<projection>` с allowlist или отдельные statements).

**Что Archetype делает лучше:**
- SQL виден целиком, нет "магической" генерации запросов.
- Criteria/projection/pagination — allowlist: невозможно запросить поле, не объявленное в XML.
- Все значения уходят в bind-параметры: SQL-инъекция невозможна.
- Валидация на этапе codegen: если criteria ссылается на несуществующий resultMap — ошибка до деплоя.

---

## 🧪 Raw Query Repository — полностью динамический SQL

**Задача:** универсальный query executor для внутренних отчётов, админ-панелей, ad-hoc запросов —
когда структура запроса (таблица, колонки, JOIN, WHERE) определяется в runtime.

Это максимальный уровень динамики: `${}` в режиме `raw` подставляет **структуру** SQL,
`#{}` подставляет **значения** через bind-параметры, `<if>` включает/выключает блоки.

> **Предупреждение о безопасности.** `textSubstitution="raw"` отключает валидацию подставляемого текста.
> Значения `${}` встраиваются в SQL как есть. Если хоть одно значение приходит от пользователя
> без фильтрации — вы получите SQL-инъекцию.
>
> Этот паттерн безопасен **только** когда вызывающий код — доверенный (ваш сервис/контроллер),
> а не user input напрямую.
>
> Для пользовательских фильтров используйте [criteria](#-dynamic-repository--замена-querybuilder)
> или `<if>`/`<where>` с `#{...}`.

### Интерфейс

```php
interface RawQueryRepository
{
    /** @return array<int, array<string, mixed>> */
    public function query(
        string $columns,
        string $table,
        ?string $joinClause,
        ?string $whereClause,
        ?string $groupByClause,
        ?string $orderByClause,
        ?int $limitVal,
        ?int $offsetVal,
    ): array;

    public function count(
        string $table,
        ?string $joinClause,
        ?string $whereClause,
    ): int;

    public function execute(
        string $sql,
    ): int;
}
```

### XML

```xml
<mapper namespace="App\RawQuery" textSubstitution="raw">

  <!-- Полностью динамический SELECT → массив ассоциативных массивов -->
  <select id="query" resultType="array">
    SELECT ${columns}
    FROM ${table}
    <if test="joinClause != null">
      ${joinClause}
    </if>
    <if test="whereClause != null">
      <where>
        ${whereClause}
      </where>
    </if>
    <if test="groupByClause != null">
      GROUP BY ${groupByClause}
    </if>
    <if test="orderByClause != null">
      ORDER BY ${orderByClause}
    </if>
    <if test="limitVal != null">
      LIMIT #{limitVal}
    </if>
    <if test="offsetVal != null">
      OFFSET #{offsetVal}
    </if>
  </select>

  <!-- Универсальный count -->
  <select id="count" resultType="int">
    SELECT COUNT(*)
    FROM ${table}
    <if test="joinClause != null">
      ${joinClause}
    </if>
    <if test="whereClause != null">
      <where>
        ${whereClause}
      </where>
    </if>
  </select>

  <!-- Произвольный DML (UPDATE/DELETE/INSERT) -->
  <update id="execute">
    ${sql}
  </update>

</mapper>
```

### PHP — сервис-обёртка с безопасными методами

Ключевая идея: **Raw-репозиторий не вызывается напрямую из контроллера**.
Поверх него строится сервис, который формирует SQL из доверенных частей:

```php
final class ReportService
{
    public function __construct(
        private readonly RawQueryRepository $raw,
    ) {}

    /**
     * Отчёт: продажи по категориям за период.
     * Все структурные части — литералы в коде, не user input.
     * Значения дат — через bind (#{...}) было бы идеально,
     * но в raw-паттерне мы передаём их как литералы в WHERE.
     *
     * Для безопасной передачи значений используйте отдельный
     * типизированный statement с <if>/<where> + #{...}.
     */
    public function salesByCategory(string $dateFrom, string $dateTo): array
    {
        return $this->raw->query(
            columns: 'c.name AS category, COUNT(*) AS orders, SUM(oi.price * oi.qty) AS total',
            table: 'orders o',
            joinClause: 'JOIN order_items oi ON oi.order_id = o.id '
                      . 'JOIN categories c ON c.id = oi.category_id',
            whereClause: "o.created_at >= '{$dateFrom}' AND o.created_at < '{$dateTo}'",
            groupByClause: 'c.name',
            orderByClause: 'total DESC',
            limitVal: 50,
            offsetVal: null,
        );
    }

    /** Топ пользователей по количеству заказов */
    public function topCustomers(int $limit): array
    {
        return $this->raw->query(
            columns: 'u.id, u.name, u.email, COUNT(o.id) AS order_count',
            table: 'users u',
            joinClause: 'LEFT JOIN orders o ON o.user_id = u.id',
            whereClause: null,
            groupByClause: 'u.id, u.name, u.email',
            orderByClause: 'order_count DESC',
            limitVal: $limit,
            offsetVal: null,
        );
    }

    /** Сколько активных пользователей в данном отделе */
    public function countActiveInDepartment(int $deptId): int
    {
        return $this->raw->count(
            table: 'users u',
            joinClause: null,
            whereClause: "u.department_id = {$deptId} AND u.status = 'active'",
        );
    }
}
```

### Как разделяются ответственности

| Часть запроса | Механизм | Пример |
|---------------|----------|--------|
| Таблица, JOIN | `${}` raw | `${table}`, `${joinClause}` |
| WHERE-условия (структура) | `${}` raw + `<if>` | `${whereClause}` |
| WHERE-значения (данные) | `#{}` bind | `LIMIT #{limitVal}` |
| GROUP BY, ORDER BY | `${}` raw | `${groupByClause}` |
| LIMIT, OFFSET | `#{}` bind | безопасно через PDO |

### Ограничения и когда НЕ использовать

1. **Нет entity mapping.** `resultType="array"` возвращает `array<int, array<string, mixed>>`.
   Нет identity map, UoW, snapshot, relations. Это чистый "SQL → data".

2. **Нет защиты от SQL injection в `${}`-параметрах.** Все строковые значения в WHERE
   через `${}` — raw SQL. Для user input используйте typed statements с `#{...}`.

3. **Нет compile-time валидации.** `diagnostics --strict` не может проверить
   правильность SQL, который формируется в runtime.

4. **Значения в WHERE.** В примере `"o.created_at >= '{$dateFrom}'"` — это string interpolation
   в PHP, **не** bind-параметр. Для числовых значений это приемлемо (int cast),
   для строк — потенциально опасно. Безопаснее: создавайте отдельные typed statements
   для запросов с user-provided значениями.

### Когда raw-паттерн оправдан

- Внутренние отчёты, где структура запроса меняется по бизнес-логике.
- Админ-панель с доверенным кодом (не user input).
- Миграционные скрипты, data-fix утилиты.
- Прототипирование, когда лень писать отдельный XML для каждого отчёта.

### Более безопасная альтернатива: гибрид raw + bind

Для случаев, когда структура динамическая, но **значения** должны быть безопасны,
комбинируйте `${}` для структуры и `<foreach>`/`#{...}` для данных:

```xml
<select id="flexibleSearch" resultType="array" textSubstitution="raw">
  SELECT ${columns}
  FROM ${table}
  <if test="joinClause != null">
    ${joinClause}
  </if>
  <where>
    <if test="statusFilter != null">
      AND status = #{statusFilter}
    </if>
    <if test="ids != null">
      AND id IN
      <foreach collection="ids" item="id" open="(" close=")" separator=",">
        #{id}
      </foreach>
    </if>
  </where>
  <if test="orderByClause != null">
    ORDER BY ${orderByClause}
  </if>
  LIMIT #{limit}
</select>
```

Здесь `${columns}`, `${table}`, `${joinClause}`, `${orderByClause}` — доверенная структура,
а `#{statusFilter}`, `#{id}`, `#{limit}` — безопасные bind-значения от пользователя.

---

## 🏗️ Query Builder — ad-hoc запросы с безопасным bind

**Задача:** собрать динамический SELECT в PHP-коде (как Doctrine QueryBuilder),
но с безопасными bind-параметрами и возможностью прокинуть через mapper pipeline.

Это улучшение [Raw Query Repository](#-raw-query-repository--полностью-динамический-sql):
вместо string interpolation для WHERE-значений, `Query` автоматически заменяет `?` на
именованные bind-параметры.

### Прямое использование через Client

```php
use Archetype\Query\Query;

// Отчёт: продажи по категориям
$rows = Query::select('c.name AS category, COUNT(*) AS orders, SUM(oi.price * oi.qty) AS total')
    ->from('orders o')
    ->join('JOIN order_items oi ON oi.order_id = o.id')
    ->join('JOIN categories c ON c.id = oi.category_id')
    ->where('o.created_at >= ?', [$dateFrom])
    ->where('o.created_at < ?', [$dateTo])
    ->groupBy('c.name')
    ->orderBy('total DESC')
    ->limit(50)
    ->fetchAll($client);

// COUNT
$count = Query::select('COUNT(*)')
    ->from('users')
    ->where('status = ?', ['active'])
    ->where('department_id = ?', [$deptId])
    ->fetchInt($client);

// Одна строка
$user = Query::select('id, name, email')
    ->from('users')
    ->where('id = ?', [42])
    ->fetchOne($client);
```

Все значения (`$dateFrom`, `$dateTo`, `'active'`, `$deptId`, `42`) уходят в bind-параметры.
SQL-инъекция через данные невозможна.

### Через mapper pipeline (BindableQuery)

Если нужен mapper pipeline (policies, audit, tenant, cache), передайте `Query`
как параметр `${...}`:

```xml
<mapper namespace="App\Report" textSubstitution="raw">
  <select id="run" resultType="array">
    ${q}
  </select>
</mapper>
```

```php
$q = Query::select('u.id, u.name, COUNT(o.id) AS orders')
    ->from('users u')
    ->join('LEFT JOIN orders o ON o.user_id = u.id')
    ->where('u.status = ?', ['active'])
    ->where('u.department_id = ?', [3])
    ->groupBy('u.id, u.name')
    ->orderBy('orders DESC')
    ->limit(20);

// bind-параметры из Query merge-атся в pipeline автоматически
$rows = $reportMapper->run(q: $q);
```

### Сравнение с Raw Query Repository

| Аспект | Raw Repository (string interpolation) | Query Builder |
|--------|---------------------------------------|---------------|
| WHERE-значения | `"status = '{$val}'"` — нет bind | `->where('status = ?', [$val])` — bind |
| SQL-инъекция (данные) | Возможна без валидации | Невозможна |
| Mapper pipeline | Работает | Работает (через `BindableQuery`) |
| Прямой вызов без mapper | Через `Client` вручную | `->fetchAll($client)` |
| Гибкость SQL-структуры | Максимальная | Только SELECT |

### Свой BindableQuery

Если `Query` не подходит (CTE, UNION, специфический SQL), реализуйте `BindableQuery`:

```php
use Archetype\Query\BindableQuery;

final class MonthlyReport implements BindableQuery
{
    public function __construct(
        private readonly int $year,
        private readonly string $status,
    ) {}

    public function __toString(): string
    {
        return <<<SQL
            SELECT DATE_TRUNC('month', created_at) AS month,
                   COUNT(*) AS total
            FROM orders
            WHERE EXTRACT(YEAR FROM created_at) = :__rpt_year
              AND status = :__rpt_status
            GROUP BY month
            ORDER BY month
        SQL;
    }

    public function getBindParams(): array
    {
        return [
            '__rpt_year' => $this->year,
            '__rpt_status' => $this->status,
        ];
    }
}
```

Подробнее: [BindableQuery и Query Builder (reference)](../reference/bindable-query.md).

---

## 🔗 См. также

- [XML-маппинг (основы)](../reference/xml-mapping.md) — базовые конструкции
- [Динамический SQL](../reference/dynamic-sql-reference.md) — `<if>`, `<choose>`, `<foreach>`
- [Query API](../reference/query-api.md) — criteria, projection, pagination
- [BindableQuery и Query Builder](../reference/bindable-query.md) — fluent builder с bind merge
- [Безопасность](../reference/security.md) — `${...}` и allowlist
- [Пакетные операции](../tutorials/batch-operations.md) — bulk DML
