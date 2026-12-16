# BindableQuery и Query Builder

`BindableQuery` — интерфейс для объектов, которые можно передать в `${...}` text substitution
и автоматически получить merge bind-параметров в итоговый запрос.
`Query` — встроенный fluent builder, реализующий этот интерфейс.

## Проблема

`${...}` text substitution подставляет структуру SQL (ORDER BY, подзапрос и т.п.),
но bind-параметры из подставляемого объекта терялись: mapper pipeline видел только
итоговый SQL-текст без bind.

До `BindableQuery` приходилось либо:

- встраивать значения в SQL напрямую (SQL injection risk),
- обходить mapper и использовать `Client` напрямую (теряя pipeline — policies, audit, tenant, cache).

Теперь codegen автоматически извлекает bind-параметры из `BindableQuery`-объектов
в text substitution и merge-ит их в `$client->select($sql, $bind)`.

## BindableQuery interface

```php
namespace Archetype\Query;

interface BindableQuery extends \Stringable
{
    public function __toString(): string;

    /** @return array<string, mixed> */
    public function getBindParams(): array;
}
```

Любой объект, реализующий `BindableQuery`, при подстановке через `${...}`:

1. `__toString()` отдаёт SQL-фрагмент (проходит через identifier/raw валидацию).
2. `getBindParams()` отдаёт массив именованных bind-параметров, которые автоматически merge-атся в итоговый bind.

Можно реализовать свой класс:

```php
use Archetype\Query\BindableQuery;

final class ActiveUsersSubquery implements BindableQuery
{
    public function __construct(private readonly string $status) {}

    public function __toString(): string
    {
        return 'SELECT id FROM users WHERE status = :__sub_status';
    }

    public function getBindParams(): array
    {
        return ['__sub_status' => $this->status];
    }
}
```

## Query builder

`Query` — встроенный fluent builder для SELECT-запросов.

### Базовый пример

```php
use Archetype\Query\Query;

$q = Query::select('id, name')
    ->from('users')
    ->where('status = ?', ['active'])
    ->where('age > ?', [18])
    ->orderBy('name ASC')
    ->limit(10)
    ->offset(20);

echo (string)$q;
// SELECT id, name FROM users WHERE status = :__qb0 AND age > :__qb1 ORDER BY name ASC LIMIT :__qbL OFFSET :__qbO

$q->getBindParams();
// ['__qb0' => 'active', '__qb1' => 18, '__qbL' => 10, '__qbO' => 20]
```

### API

| Метод | Описание |
|-------|----------|
| `Query::select(string $columns = '*')` | Создаёт новый запрос |
| `Query::union(BindableQuery ...$parts)` | UNION (min 2 запроса) |
| `Query::unionAll(BindableQuery ...$parts)` | UNION ALL (min 2 запроса) |
| `Query::raw(string $sql, array $params = [])` | Произвольный SQL-фрагмент |
| `->from(string $table)` | Таблица (обязательно для select) |
| `->join(string $joinClause)` | JOIN (можно вызывать несколько раз) |
| `->where(string $condition, array $params = [])` | WHERE-условие; `?` заменяются на именованные `:__qbN`. `BindableQuery` в params — встроенный подзапрос |
| `->having(string $condition, array $params = [])` | HAVING-условие; аналогично `where()` |
| `->groupBy(string $columns)` | GROUP BY |
| `->orderBy(string $columns)` | ORDER BY |
| `->limit(int $limit)` | LIMIT через bind (`:__qbL`) |
| `->offset(int $offset)` | OFFSET через bind (`:__qbO`) |

Последовательные вызовы `where()` и `having()` объединяют условия через `AND`. Если условие содержит `OR` верхнего уровня, оно получает скобки. Например, `where('a = ? OR b = ?', [1, 2])->where('c = ?', [3])` проверяет `(a = 1 OR b = 2) AND c = 3`.
Несколько `groupBy()` и `orderBy()` объединяются через `, `.

### Bind-параметры

Все значения идут через именованные bind-параметры:

- `?` в `where()` и `having()` заменяется на `:__qb0`, `:__qb1`, ...
- `limit()` использует `:__qbL`
- `offset()` использует `:__qbO`
- Подзапросы: bind remapятся с префиксом `__qbs{N}_`
- Union: bind remapятся с префиксом `__qbu{N}_`
- Raw: bind используют префикс `__qbr{N}`

Отрицательные значения `limit()` и `offset()` приводятся к нулю. При `limit(0)` методы `fetchAll()`, `fetchOne()` и `fetchInt()` возвращают соответственно `[]`, `null` и `0`. При вызове `offset()` без явного лимита запрос получает `LIMIT` со значением `PHP_INT_MAX`. Вызов `limit()` может изменить его.

Передавайте по одному значению для каждого `?` в SQL. Символы вопроса внутри литералов, имён в кавычках и комментариев не расходуют параметры. Для оператора PostgreSQL с вопросительным знаком используйте экранирование PDO `??`. Если значений не хватает или есть лишние, `raw()`, `where()` и `having()` выбросят исключение. Неудачный вызов оставит запрос без изменений.

## HAVING

`having()` работает аналогично `where()`, но добавляет условие в HAVING-секцию (после GROUP BY).

```php
$q = Query::select('status, COUNT(*) AS cnt')
    ->from('users')
    ->groupBy('status')
    ->having('COUNT(*) > ?', [5])
    ->having('AVG(age) < ?', [50]);

// SQL: SELECT status, COUNT(*) AS cnt FROM users GROUP BY status HAVING COUNT(*) > :__qb0 AND AVG(age) < :__qb1
// Bind: ['__qb0' => 5, '__qb1' => 50]
```

Несколько `having()` объединяются через `AND`.

## Subquery в where

Если в `params` передан объект, реализующий `BindableQuery`, его SQL встраивается на место `?`,
а bind-параметры автоматически merge-атся с изоляцией ключей (префикс `__qbs{N}_`).

```php
$sub = Query::select('id')->from('users')->where('status = ?', ['active']);
$main = Query::select('*')->from('orders')->where('user_id IN (?)', [$sub]);

// SQL: SELECT * FROM orders WHERE user_id IN (SELECT id FROM users WHERE status = :__qbs0___qb0)
// Bind: ['__qbs0___qb0' => 'active']
```

Подзапросы можно вкладывать на любую глубину — каждый уровень получает свой префикс.

Можно комбинировать скалярные параметры и подзапросы:

```php
$sub = Query::select('id')->from('users')->where('role = ?', ['admin']);
$main = Query::select('*')
    ->from('orders')
    ->where('status = ?', ['pending'])
    ->where('user_id IN (?)', [$sub]);
```

## UNION / UNION ALL

Static factories для объединения нескольких SELECT-запросов:

```php
$q1 = Query::select('id, name')->from('active_users')->where('score > ?', [100]);
$q2 = Query::select('id, name')->from('archived_users')->where('score > ?', [50]);

$result = Query::union($q1, $q2)->orderBy('name')->limit(20);
// SELECT * FROM (SELECT id, name FROM active_users WHERE score > :__qbu0___qb0) AS __u0
// UNION SELECT * FROM (SELECT id, name FROM archived_users WHERE score > :__qbu1___qb0) AS __u1
// ORDER BY name LIMIT :__qbL
// Bind: ['__qbu0___qb0' => 100, '__qbu1___qb0' => 50, '__qbL' => 20]
```

`Query::unionAll(...)` сохраняет повторяющиеся строки. Обе функции фиксируют SQL и параметры каждой ветви при объединении. Позднейшие изменения `$q1` или `$q2` не влияют на `$result`. Каждая ветвь сохраняет свои `ORDER BY` и `LIMIT`.

В union mode доступны только `orderBy()`, `limit()`, `offset()`.
Вызов `where()`, `from()`, `join()`, `groupBy()`, `having()` бросит `RuntimeException`.

`fetchAll()`, `fetchOne()`, `fetchInt()` работают и в union mode.

## Raw expression

`Query::raw()` создаёт произвольный SQL-фрагмент с поддержкой `?` → named bind:

```php
$expr = Query::raw('SELECT * FROM users WHERE status = ? AND age > ?', ['active', 18]);
// SQL: SELECT * FROM users WHERE status = :__qbr0 AND age > :__qbr1
// Bind: ['__qbr0' => 'active', '__qbr1' => 18]
```

`RawExpression` реализует `BindableQuery`, поэтому его можно:
- передать как subquery в `where()`:
  ```php
  $raw = Query::raw('SELECT id FROM vip_users WHERE level > ?', [5]);
  $main = Query::select('*')->from('orders')->where('user_id IN (?)', [$raw]);
  ```
- передать в `Query::union()`:
  ```php
  $union = Query::union($query1, Query::raw('SELECT id, name FROM legacy_users'));
  ```
- использовать как `${...}` text substitution в mapper.

## Использование с mapper (codegen)

Основной сценарий: передать `Query` (или любой `BindableQuery`) как параметр `${...}`
в XML-запрос, чтобы codegen автоматически подхватил bind-параметры.

### XML

```xml
<mapper namespace="App\Report" textSubstitution="raw">
  <select id="getReport" resultType="array">
    SELECT r.* FROM reports r
    WHERE r.user_id IN (${subquery})
    ORDER BY r.created_at DESC
  </select>
</mapper>
```

### PHP

```php
use Archetype\Query\Query;

$subquery = Query::select('id')
    ->from('users')
    ->where('status = ?', ['active'])
    ->where('department_id = ?', [42]);

$rows = $mapper->getReport(subquery: $subquery);
```

При подстановке `${subquery}` в режиме `raw` метод `SqlHelper::replaceTextParams()` одновременно встраивает SQL и добавляет значения `'active'` и `42` в массив параметров. Каждое место подстановки получает собственные имена. Два подзапроса могут использовать одинаковые исходные ключи. Внутренние имена параметров не входят в контракт маппера.

Это работает во всех codegen-путях:

- **Простой select** (static SQL)
- **Сложный select** (с policy, audit, tenant, criteria, pagination)
- **SelectKey**
- **Динамический SQL** (`<if>`, `<where>`, `<foreach>` и т.п.)

## Прямое использование через Client

`Query` можно использовать напрямую через `Client`, минуя mapper:

```php
use Archetype\Query\Query;

$client = $clientRegistry->get('default');

// fetchAll — список строк
$rows = Query::select('id, name')
    ->from('users')
    ->where('status = ?', ['active'])
    ->limit(10)
    ->fetchAll($client);

// fetchOne — одна строка или null
$user = Query::select('id, name, email')
    ->from('users')
    ->where('id = ?', [42])
    ->fetchOne($client);

// fetchInt — для COUNT(*) и подобных
$count = Query::select('COUNT(*)')
    ->from('users')
    ->where('status = ?', ['active'])
    ->fetchInt($client);
```

| Метод | Возвращает | Описание |
|-------|-----------|----------|
| `fetchAll(Client)` | `array<int, array<string, mixed>>` | Все строки |
| `fetchOne(Client)` | `?array<string, mixed>` | Первая строка или `null` |
| `fetchInt(Client)` | `int` | Первое значение первой строки как `int` |

> `fetchOne()` выполняет копию запроса с `LIMIT 1`. Исходный запрос сохраняет свой лимит даже при исключении.

## Безопасность

- Передавайте пользовательские значения через параметры `?`. Текст SQL собирайте из доверенных фрагментов.
- SQL-структура (имена таблиц, колонок, JOIN-ы) задаётся в коде, не из пользовательского ввода.
- При использовании с `textSubstitution="identifier"`, `__toString()` результат проходит через identifier-валидацию. Для подзапросов используйте `textSubstitution="raw"` с доверенным источником SQL.
- Имена параметров подзапроса меняются только в исполняемом SQL. Литералы и комментарии сохраняются.

> **Важно.** Если вы собираете SQL-структуру (таблицы, колонки) из пользовательского ввода, используйте allowlist-валидацию перед передачей в `Query::from()`, `join()`, `orderBy()` и т.п.

## Ограничения

- `Query` поддерживает только `SELECT`. Для INSERT/UPDATE/DELETE используйте mapper или Client напрямую.
- `from()` обязателен для обычных запросов — вызов `__toString()` без `from()` бросит `RuntimeException`. Для union mode `from()` не нужен.
- `where()` и `having()` поддерживают только `?` (positional) → `named` замену. Для именованных параметров реализуйте свой `BindableQuery`.
- Bind-ключи автоматически изолируются: `__qb{N}` для where/having, `__qbs{N}_` для subquery, `__qbu{N}_` для union, `__qbr{N}` для raw.
- В union mode нельзя вызывать `where()`, `from()`, `join()`, `groupBy()`, `having()` — только `orderBy()`, `limit()`, `offset()`.

## См. также

- [Динамический SQL — `${...}` text substitution](dynamic-sql-reference.md#textsubstitution-)
- [Criteria, Projection, Pagination](query-api.md) — декларативные query-хелперы из XML
- [Безопасность](security.md) — bind vs text substitution
- [Сложные запросы (cookbook)](../cookbook/complex-queries.md)
