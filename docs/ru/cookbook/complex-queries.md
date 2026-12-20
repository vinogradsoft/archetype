# Как собрать отчёт о продажах

В январе Alex оформил два заказа. В первом было две позиции, во втором одна. В отчёте нужно показать **два заказа**, а сумму посчитать по **трём позициям**. После `JOIN` на каждую позицию приходится отдельная строка. Если просто вызвать `COUNT(*)`, получится правдоподобная, но неверная цифра.

Ниже мы посчитаем выручку по месяцам, найдём покупателей с оплаченными заказами и проверим, попала ли в отчёт покупка ровно в полночь первого февраля. Для запуска нужен [`users-db.php`](../tutorials/first-crud.md#данные-для-следующих-уроков). Все дополнительные таблицы скрипт создаст в памяти.

## Опишите результаты

Отчёту достаточно строк с названиями столбцов. Для проверки наличия заказа нужно одно логическое значение. Поэтому здесь нет классов `Order` и `OrderItem`. Если хотите загрузить заказ целиком, посмотрите [пример с магазином](../tutorials/real-world-example.md).

### `src/Sales/Reports.php`

```php
<?php
declare(strict_types=1);

namespace App\Sales;

interface Reports
{
    /** @return list<array{month: string, order_count: int, total: int}> */
    public function salesByMonth(string $start, string $end): array;

    public function hasPaidOrder(int $id): bool;

    /** @return list<array{id: int, name: string}> */
    public function buyers(?string $prefix, bool $byName, int $limit, int $offset): array;
}
```

## Запишите запросы

В учебной базе даты хранятся как строки одного формата `YYYY-MM-DD HH:MM:SS` в одном часовом поясе. Первые семь символов обозначают месяц. В качестве цены используем целое число копеек на момент покупки.

### `mappers/sales.xml`

```xml
<mapper namespace="App\Sales" interface="App\Sales\Reports">
  <select id="salesByMonth" resultType="array">
    SELECT substr(o.created_at, 1, 7) AS month,
           COUNT(DISTINCT o.id) AS order_count,
           SUM(i.price * i.quantity) AS total
    FROM orders o
    JOIN order_items i ON i.order_id = o.id
    WHERE o.status = 'paid'
      AND o.created_at >= #{start}
      AND o.created_at &lt; #{end}
    GROUP BY substr(o.created_at, 1, 7)
    ORDER BY month
  </select>

  <sql id="paidOrder">
    EXISTS (
      SELECT 1 FROM orders o
      WHERE o.customer_id = u.id AND o.status = 'paid'
    )
  </sql>

  <select id="hasPaidOrder" resultType="bool">
    SELECT EXISTS (
      SELECT 1 FROM users u
      WHERE u.id = #{id} AND <include refid="paidOrder"/>
    )
  </select>

  <select id="buyers" resultType="array">
    SELECT u.id, u.name FROM users u
    <where>
      <include refid="paidOrder"/>
      <if test="prefix != null">
        <bind name="pattern" value="prefix + '%'"/>
        AND u.name LIKE #{pattern}
      </if>
    </where>
    <choose>
      <when test="byName">ORDER BY u.name, u.id</when>
      <otherwise>ORDER BY u.id</otherwise>
    </choose>
    LIMIT #{limit} OFFSET #{offset}
  </select>
</mapper>
```

В отчёте `COUNT(DISTINCT o.id)` учитывает каждый заказ один раз. `SUM` использует все позиции, в том числе несколько экземпляров одного товара. Заказ без позиций в этот отчёт не попадёт из-за внутреннего соединения.

В двух других запросах важен сам факт оплаты. Подзапрос `EXISTS` проверяет его без размножения строк покупателя. Оба запроса используют общий фрагмент `paidOrder`, который ссылается на псевдоним `u` из внешнего запроса. Если переименуете таблицу во внешнем запросе, обновите и фрагмент.

## Запустите отчёт

### `sales.php`

```php
<?php
declare(strict_types=1);

use App\Sales\SalesRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('CREATE TABLE orders (
    id INTEGER PRIMARY KEY, customer_id INTEGER, created_at TEXT, status TEXT
)');
$db->update('CREATE TABLE order_items (order_id INTEGER, price INTEGER, quantity INTEGER)');
$db->update("INSERT INTO orders VALUES
    (1, 7,  '2026-01-01 00:00:00', 'paid'),
    (2, 7,  '2026-01-31 23:59:59', 'paid'),
    (3, 12, '2026-02-01 00:00:00', 'paid'),
    (4, 9,  '2026-01-20 12:00:00', 'cancelled')");
$db->update('INSERT INTO order_items VALUES
    (1, 500, 2), (1, 300, 1), (2, 700, 1), (3, 400, 1), (4, 900, 1)');

$reports = SalesRegistry::create($clients, new SessionContext());
$months = $reports->salesByMonth('2026-01-01 00:00:00', '2026-03-01 00:00:00');
foreach ($months as $row) {
    echo implode(' / ', $row), PHP_EOL;
}

echo $reports->hasPaidOrder(9) ? 'yes' : 'no', PHP_EOL;
echo implode(', ', array_column($reports->buyers(null, true, 10, 0), 'name')), PHP_EOL;
echo implode(', ', array_column($reports->buyers('Al', true, 10, 0), 'name')), PHP_EOL;
```

```bash
php vendor/bin/archetype diagnostics --in mappers/sales.xml --no-sql --strict
php vendor/bin/archetype codegen --in mappers/sales.xml --out var/generated
php sales.php
```

```text
2026-01 / 2 / 2000
2026-02 / 1 / 400
no
Ada, Alex
Alex
```

В январе получилось `500 × 2 + 300 + 700 = 2000` копеек. Заказ Maya отменён, поэтому его нет ни в сумме, ни в списке покупателей. У Alex два заказа, но его имя появляется один раз.

Попробуйте задать `'2026-02-01 00:00:00'` как конец периода. В отчёте останется только январь. Нижняя граница включена, верхняя исключена. Так покупка в полночь попадёт в февраль ровно один раз. В XML знак «меньше» записан как `&lt;`.

## Как добавить фильтры и сортировку

У `buyers()` два варианта сортировки. В обоих есть уникальный `u.id`. Если у двух покупателей совпадут имена, их порядок всё равно будет определён. Проверьте это с `limit = 1` и смещениями `0` и `1`. При изменениях между запросами смещение может сдвинуть страницу. Для продолжения после последней увиденной строки рассмотрите [пагинацию по ключу](../reference/query-api.md).

Для каталога с необязательными границами цены пригодится такой фрагмент. Значение `0` может означать бесплатный товар, поэтому проверяем именно `null`.

```xml
<where>
  <if test="categoryId != null">AND p.category_id = #{categoryId}</if>
  <if test="priceMin != null">AND p.price >= #{priceMin}</if>
  <if test="priceMax != null">AND p.price &lt;= #{priceMax}</if>
</where>
```

Если все три аргумента равны `null`, `<where>` не добавит ничего. Если задана только верхняя граница, получится одно условие без начального `AND`. Нужен ещё и общий счётчик для страниц? Вынесите фильтры в `<sql>` и подключите один фрагмент к выборке и к `COUNT(*)`.

Для двух порядков сортировки легко прочитать `<choose>`. Если пользователь может комбинировать множество фильтров и выбирать колонки, опишите разрешённые поля в [`criteria` и `projection`](../reference/query-api.md). Направление сортировки и имя столбца входят в структуру SQL. Через `#{...}` передаются только значения.

## Если отчёт зависит от СУБД

В PostgreSQL для столбца `timestamp` можно группировать записи по `to_char(o.created_at, 'YYYY-MM')`. Используйте одно и то же выражение в `SELECT` и `GROUP BY`. Для времени с часовым поясом заранее определите, в каком поясе у магазина заканчивается день.

Ещё один пример для PostgreSQL — поиск по каталогу с готовым полем `search_vector` типа `tsvector`. В этом фрагменте запроса самые подходящие результаты идут первыми. При одинаковом рейтинге порядок определяет `id`.

```xml
<select id="searchProducts" resultType="array">
  SELECT p.id, p.name, p.price,
         ts_rank(p.search_vector, websearch_to_tsquery('russian', #{query})) AS rank
  FROM products p
  WHERE p.search_vector @@ websearch_to_tsquery('russian', #{query})
  ORDER BY rank DESC, p.id
  LIMIT #{limit}
</select>
```

## Если структуру запроса удобнее собрать в PHP

Сверим январскую сумму из отчёта отдельным запросом. Добавьте в конец `sales.php` следующий фрагмент.

```php
$total = \Archetype\Query\Query::select('SUM(i.price * i.quantity)')
    ->from('orders o')
    ->join('JOIN order_items i ON i.order_id = o.id')
    ->where('o.status = ?', ['paid'])
    ->where('o.created_at >= ?', ['2026-01-01 00:00:00'])
    ->where('o.created_at < ?', ['2026-02-01 00:00:00'])
    ->fetchInt($db);
echo $total, PHP_EOL;
```

Вы получите `2000`. Здесь `fetchInt()` обращается прямо к клиенту. Условия, которые вы описали в XML, при этом не применяются. Если запрос должен пройти через маппер, смотрите [`BindableQuery`](../reference/bindable-query.md). Передавайте значения отдельно от SQL и оставляйте выбор таблиц, соединений и выражений коду приложения.

[Динамический SQL](../tutorials/dynamic-sql.md) · [Частичное обновление](partial-updates.md) · [Практические задачи](README.md)
