# Как передать подзапрос вместе с параметрами

[Справочник](README.md) · [Динамический SQL](dynamic-sql-reference.md) · [Запросы для отчётов](../cookbook/complex-queries.md)

Допустим, у приложения есть несколько способов выбрать адресатов рассылки. Одну и ту же группу хочется сначала пересчитать, а затем получить адреса для отправки. Для этого удобно передавать методам маппера подзапрос, который выбирает ID пользователей.

В Archetype объект `Query` хранит SQL вместе со значениями его параметров. Сгенерированный маппер может встроить такой объект в свой запрос. Если нужен только один фиксированный фильтр, проще оставить его [в XML](dynamic-sql-reference.md).

## Пример с адресатами

Возьмём [`users-db.php`](../tutorials/first-crud.md#данные-для-следующих-уроков) и выберем пользователей, чьи имена начинаются с A. Сначала опишем, что можно сделать с такой выборкой.

### `src/Audience/Directory.php`

```php
<?php
declare(strict_types=1);

namespace App\Audience;

use Archetype\Query\BindableQuery;

interface Directory
{
    public function countUsers(BindableQuery $ids): int;
    public function addresses(BindableQuery $ids): array;
}
```

### `mappers/audience.xml`

```xml
<mapper namespace="App\Audience" interface="App\Audience\Directory">
  <select id="countUsers" resultType="int" textSubstitution="raw">
    SELECT COUNT(*) FROM users WHERE id IN (${ids})
  </select>

  <select id="addresses" resultType="array" textSubstitution="raw">
    SELECT email FROM users WHERE id IN (${ids}) ORDER BY id
  </select>
</mapper>
```

`${ids}` обозначает место для текста подзапроса. Поэтому мы разрешили `raw` в двух конкретных запросах. Текст SQL будет задан в приложении. Строка поиска попадёт в отдельный параметр `?`.

### `audience.php`

```php
<?php
declare(strict_types=1);

use App\Audience\AudienceRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Query\Query;

[$db, $clients] = require __DIR__ . '/users-db.php';
$directory = AudienceRegistry::create($clients, new SessionContext());

$ids = Query::select('id')->from('users')->where('name LIKE ?', ['A%']);

echo $directory->countUsers($ids), PHP_EOL;
foreach ($directory->addresses($ids) as $row) {
    echo $row['email'], PHP_EOL;
}
```

```sh
php vendor/bin/archetype codegen --in mappers/audience.xml --out var/generated
php audience.php
```

```text
2
alex@example.org
ada@example.org
```

Попробуйте заменить `'A%'` на `'M%'`. Оба запроса получат новое значение. Сам подзапрос выполняется в составе каждого запроса. В рабочей базе между подсчётом и чтением адресов данные могут измениться. Если это важно для рассылки, заранее определите, в какой момент фиксируется список получателей.

## Что передаёт BindableQuery

```php
namespace Archetype\Query;

use Archetype\Sql\SqlDialect;

interface BindableQuery extends \Stringable
{
    public ?SqlDialect $dialect { get; }

    public function __toString(): string;

    /** @return array<string, mixed> */
    public function getBindParams(): array;
}
```

`__toString()` возвращает текст с именованными параметрами. `getBindParams()` возвращает их значения. В собственной реализации добавьте доступное для чтения свойство `$dialect`. Верните диалект, для которого подготовлен SQL, или `null` для запроса без фиксированного диалекта.

При подстановке `${ids}` маппер присваивает параметрам собственные имена и передаёт их клиенту вместе с параметрами внешнего запроса. Даже если в двух подзапросах есть `:prefix`, их значения не перепутаются. Имена в строковых литералах и комментариях сохраняются.

Передавайте объект целиком. Если заранее привести его к строке, значения параметров потеряются. В режиме `raw` маппер отклоняет обычную строку с активным `:name` или `?` до вызова клиента. В самом маппинге пишите `#{name}`.

Внутри `BindableQuery` используйте `:name` и передайте соответствующее значение через `getBindParams()`. Маппер проверяет наличие значения у каждого параметра подзапроса, даже если внешний запрос использует такое же имя. Явный `null` допустим. При повторении `:name` в SQL передайте значение один раз. Ключи `name` и `:name` обозначают один параметр. Если передать оба или занять уже используемое имя после переименования, маппер остановится до выполнения SQL. `Query::raw('SELECT ?', [7])` сам создаёт именованную привязку.

Первый символ имени должен быть латинской буквой ASCII или подчёркиванием, дальше допустимы и цифры ASCII. Регистр важен. Два двоеточия, пробелы и пути вроде `user.id` в ключе недопустимы. В маппинге по-прежнему можно писать `#{user.id}`. Для него компилятор сам выберет свободное имя.

При подключении к SQLite маппер также отклоняет `@name`, `$name`, `#name` и суффиксы вида `:name::int` или `:name(arg)`. Для приведения типа можно использовать `new RawExpression('SELECT CAST(:amount AS INTEGER)', ['amount' => 7])`.

В SQLite каждая дополнительная пара двоеточий перед именем меняет параметр. Привязка `name` задаёт значение только для `:name`. Активные `:::name` и `:::::name` отклоняются и в режиме SQLite, и без указания диалекта. Используйте `Query::raw('SELECT ?', [7])` или `new RawExpression('SELECT :name', ['name' => 7])`.

Например, вместо `$ids` из скрипта можно передать `new UsersByName('A%')`.

```php
use Archetype\Query\BindableQuery;
use Archetype\Sql\SqlDialect;

final class UsersByName implements BindableQuery
{
    public ?SqlDialect $dialect { get => null; }

    public function __construct(private readonly string $pattern) {}

    public function __toString(): string
    {
        return 'SELECT id FROM users WHERE name LIKE :pattern';
    }

    public function getBindParams(): array
    {
        return ['pattern' => $this->pattern];
    }
}
```

Правило объединения параметров действует в статическом и динамическом SQL, в том числе в `<foreach>` и `<selectKey>`. В режиме `identifier` текст проходит проверку как идентификатор. Для полноценного подзапроса нужен `raw`.

## Как собрать SELECT на PHP

`Query::select()` создаёт запрос. Задайте таблицу через `from()` до преобразования в SQL, иначе получите `RuntimeException`. В следующих фрагментах предполагается `use Archetype\Query\Query;`. Примеры с дополнительными колонками и таблицами иллюстрируют отдельные схемы.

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

Здесь легко увидеть текст и значения порознь. Внутренние имена параметров в комментариях приведены для наглядности. Приложению не стоит зависеть от этих имён.

| Метод | Назначение |
|---|---|
| `Query::select(string $columns = '*', ?SqlDialect $dialect = null)` | Создать запрос с выбранными колонками |
| `from(string $table)` | Указать источник строк |
| `join(string $joinClause)` | Добавить фрагмент `JOIN`. Метод можно вызвать несколько раз |
| `where(string $condition, array $params = [])` | Ограничить строки перед группировкой |
| `groupBy(string $columns)` | Сгруппировать строки |
| `having(string $condition, array $params = [])` | Оставить группы, прошедшие проверку |
| `orderBy(string $columns)` | Добавить сортировку |
| `limit(int $limit)`, `offset(int $offset)` | Ограничить число строк и задать смещение |
| `Query::union(BindableQuery ...$parts)`, `Query::unionAll(BindableQuery ...$parts)` | Объединить два или больше запросов |
| `Query::raw(string $sql, array $params = [], ?SqlDialect $dialect = null)` | Создать фрагмент из готового SQL и его параметров |

Для вставки, изменения и удаления используйте соответствующие методы маппера или клиента.

### Условия и параметры

Последовательные вызовы `where()` объединяют условия через `AND`. Такое же правило действует для `having()`. Конструктор сразу заключает в скобки условие с внешним `OR`, даже если оно пока единственное. Например, `where('a = ? OR b = ?', [1, 2])->where('c = ?', [3])` проверяет `(a = 1 OR b = 2) AND c = 3`. Повторные `groupBy()` и `orderBy()` дополняют список через запятую.

Передайте по одному значению на каждый `?`. Вопросительные знаки внутри литералов, имён в кавычках и комментариев не расходуют параметры. Конструктор отклонит `?1`, активные именованные маркеры и несовпадение числа значений. Для `select()`, `from()`, `join()`, `groupBy()` и `orderBy()` задавайте фрагменты без привязок. Если `where()` или `having()` выбросит исключение, запрос можно продолжить с прежними значениями.

### Как выбрать диалект

Конструктор разбирает SQL в момент добавления фрагмента, ещё до выбора подключения. По умолчанию используйте переносимую запись, например `-- текст` с пробелом, `/* текст */` и `CAST(? AS INTEGER)`. Если правила кавычек, комментариев или параметров расходятся, укажите диалект явно. Пример для таблицы `stations` в SQLite выбирает строки только из организации 7.

```php
use Archetype\Query\Query;
use Archetype\Sql\SqlDialect;

$ids = Query::select('id', dialect: SqlDialect::Sqlite)
    ->from('stations')
    ->where("id = ? --первый вариант\n OR id = ?", [1, 2])
    ->where('org_id = ?', [7]);

$rows = $ids->fetchAll($db);
```

В SQLite и PostgreSQL `--текст` начинает комментарий. В MySQL и MariaDB для такого комментария нужен пробел после дефисов. Для комментариев `#` укажите `SqlDialect::MySql` или `SqlDialect::MariaDb`. Конструктор добавляет перевод строки перед следующей частью запроса, если она может попасть в однострочный комментарий. Незакрытые кавычки и блоки комментариев приводят к исключению. В переносимом режиме, MySQL и MariaDB конструктор также отклоняет исполняемые комментарии `/*! … */` и `/*M! … */`.

Для приведения типов через `::`, строк в долларовых кавычках и операторов JSON в PostgreSQL укажите `SqlDialect::PgSql`. Экранируйте вопросительный знак оператора для PDO, например `Query::raw('SELECT ?::jsonb ?? ?', ['{}', 'id'], dialect: SqlDialect::PgSql)`.

Прямые позиции PostgreSQL вроде `$1` и `$10` запрещены и в конструкторе, и при встраивании `BindableQuery`. Это правило действует также без известного диалекта. Для одного значения подойдёт `Query::raw('SELECT ?::int', [7], SqlDialect::PgSql)`. Если одно значение нужно дважды, передайте `new RawExpression('SELECT :n::int + :n', ['n' => 7], SqlDialect::PgSql)`. Ошибка во вложенном запросе оставляет прежние условия, значения и нумерацию параметров.

В режиме `SqlDialect::PgSql` продолжение строки `E'…'` сохраняет экранирование, в том числе после однострочного комментария. В этом примере `label` получает значение `cost '$10'`. Единственный параметр задаёт `n`.

```php
$sql = <<<'SQL'
    SELECT E'cost ' -- currency
    '\'$10\'' AS label, ?::int AS n
    SQL;
$query = Query::raw($sql, [7], SqlDialect::PgSql);
```

Если во второй строке оставить только `'\'$10 :rate ?\'' AS label` и передать `[]`, `PdoClient` вернёт `cost '$10 :rate ?'`. Внутри строки вопросительный знак пишется один раз. Значение `label` остаётся тем же при потоковом чтении и при добавлении условия с настоящей привязкой.

Запись оператора `payload ?? 'key'` сохраняется и при эмуляции подготовки без привязок. В долларовой строке `$$??$$` обозначает два вопросительных знака, а `$$--$$` даёт два дефиса. Для таких строк компилятор и клиент PostgreSQL могут использовать эквивалентную запись `E'…'`, чтобы PDO распознал следующую привязку.

При встраивании запроса со специфичным синтаксисом задайте тот же диалект внешнему конструктору. `union()` и `unionAll()` используют первый явно заданный диалект среди веток. MySQL и MariaDB разделяют одни правила разбора. Если правила явно расходятся с другой веткой, внешним запросом или известным диалектом клиента, вызов остановится до отправки SQL. Для клиента без сведений о диалекте совместимость проверяет приложение.

### Условия после группировки

`having()` отбирает целые группы. Например, оставим статусы, которые встречаются более пяти раз и для которых средний возраст пользователей меньше 50 лет. Оба условия должны выполниться.

```php
$q = Query::select('status, COUNT(*) AS cnt')
    ->from('users')
    ->groupBy('status')
    ->having('COUNT(*) > ?', [5])
    ->having('AVG(age) < ?', [50]);

// SQL: SELECT status, COUNT(*) AS cnt FROM users GROUP BY status HAVING COUNT(*) > :__qb0 AND AVG(age) < :__qb1
// Bind: ['__qb0' => 5, '__qb1' => 50]
```

### Подзапрос в условии

Вместо значения на месте `?` может быть другой `BindableQuery`. Ниже внешний запрос отбирает заказы, а внутренний находит пользователей с нужной ролью.

```php
$sub = Query::select('id')->from('users')->where('role = ?', ['admin']);
$main = Query::select('*')
    ->from('orders')
    ->where('status = ?', ['pending'])
    ->where('user_id IN (?)', [$sub]);
```

Каждый уровень вложенности получает свои имена параметров. У внешнего запроса статус заказа остаётся `pending`, у внутреннего роль остаётся `admin`.

### Объединение выборок

`union()` исключает повторяющиеся строки. Если нужны все строки, включая повторы, используйте `unionAll()`.

```php
$q1 = Query::select('id, name')->from('active_users')->where('score > ?', [100]);
$q2 = Query::select('id, name')->from('archived_users')->where('score > ?', [50]);

$result = Query::union($q1, $q2)->orderBy('name')->limit(20);
// SELECT * FROM (SELECT id, name FROM active_users WHERE score > :__qbu0___qb0) AS __u0
// UNION SELECT * FROM (SELECT id, name FROM archived_users WHERE score > :__qbu1___qb0) AS __u1
// ORDER BY name LIMIT :__qbL
// Bind: ['__qbu0___qb0' => 100, '__qbu1___qb0' => 50, '__qbL' => 20]
```

При объединении фиксируются SQL и параметры каждой ветки, включая её сортировку и ограничение. Последующие изменения `$q1` и `$q2` не повлияют на `$result`. У общего результата можно задать `orderBy()`, `limit()` и `offset()`. Вызов `where()`, `from()`, `join()`, `groupBy()` или `having()` после объединения вызовет `RuntimeException`. Применяйте их внутри веток.

### Готовый SQL

`Query::raw()` пригодится, когда подходящий SQL уже есть. Возвращаемый объект реализует `BindableQuery`. Его можно передать в `where()`, `union()` или маппер. В примере с адресатами достаточно заменить строку, в которой создаётся `$ids`.

```php
$ids = Query::raw('SELECT id FROM users WHERE name LIKE ?', ['A%']);
```

В `raw()`, `where()` и `having()` для значений используйте `?`. Для готового SQL с именованными параметрами подойдёт `new RawExpression('SELECT id FROM users WHERE name LIKE :prefix', ['prefix' => 'A%'])` из `Archetype\Query`.

## Как выполнить запрос через клиент

У `Query` есть три метода чтения. Они работают и после объединения выборок. В примере с рассылкой `$db` — тот же клиент, который мы получили из `users-db.php`.

```php
$rows = $ids->fetchAll($db);
$first = $ids->orderBy('id')->fetchOne($db);
$count = Query::select('COUNT(*)')->from('users')->fetchInt($db);
```

Здесь `$ids` — исходный объект из `Query::select()`. В `$rows` будут две строки с ключом `id`, в `$first` — строка с ID 7. В последнем запросе нет фильтра, поэтому `$count` равен трём.

| Метод | Возвращает | Описание |
|-------|-----------|----------|
| `fetchAll(Client)` | `array<int, array<string, mixed>>` | Все строки |
| `fetchOne(Client)` | `?array<string, mixed>` | Первая строка или `null` |
| `fetchInt(Client)` | `int` | Первое значение первой строки как `int` |

`fetchOne()` выполняет копию запроса с `LIMIT 1`. Исходный запрос сохраняет свой лимит даже при исключении. Отрицательные значения `limit()` и `offset()` приводятся к нулю. При `limit(0)` методы `fetchAll()`, `fetchOne()` и `fetchInt()` возвращают соответственно `[]`, `null` и `0`. При вызове `offset()` без размера запрос получает `LIMIT` со значением `PHP_INT_MAX`. Последующий `limit()` может его изменить.

## Какие условия попадут в подзапрос

Фильтры XML-маппера относятся к его собственному запросу. Если подзапрос или прямой вызов клиента должен учитывать организацию и мягкое удаление, задайте условия в том SQL, который их читает.

Передавайте пользовательские значения параметрами. Имена таблиц, колонки, `JOIN` и сортировки выбирайте из заданного в приложении списка. Для фиксированного набора вариантов подойдут [критерии и проекции](query-api.md). Если нужен фрагмент SQL, сверьтесь с [правилами текстовой подстановки](dynamic-sql-reference.md#textsubstitution-).
