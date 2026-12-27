# Mapping SQL to PHP

[Documentation](index.md) · [SQLite tutorial](getting-started.md) · [XML reference in Russian](../ru/reference/xml-mapping-reference.md)

The application calls `$weather->readStation('MSK-01')` and gets a `Station` with a `temperature` property. The database knows that property as `degrees_c`. The mapping is where you connect those names.

## Follow one reading through the mapper

Keep [`weather.xml`](getting-started.md#map-columns-and-write-sql) open and follow the method in four steps.

1. **Find the method.** The `interface` attribute points to `App\Weather\Observations`, which Composer must be able to load. Each part of the name starts with an ASCII letter or `_`. An interface name of `0` is invalid. The statement `id="readStation"` matches the method name. The `namespace` attribute determines where the generated classes live.
2. **Bind the argument.** `#{code}` takes its value from the `$code` parameter. The driver receives `MSK-01` as a bound value.
3. **Identify the row.** The select names `StationMap` as its result map. Its `<id>` entry takes `station_key` from the row and assigns it to `Station::$code`.
4. **Fill in the other fields.** The `<result>` entry for `temperature` takes `degrees_c` and converts it to a PHP integer. If you alias that column in SQL, use the alias in the mapping.

The update goes the other way. Its argument is an object called `$station`, so `#{station.temperature}` reads the PHP property. The SQL still uses the database name `degrees_c`.

With a PHP interface, the parser checks each statement against its method signature. For example, `readStation(string $code)` accepts `#{code}`. Changing the placeholder to `#{station.code}` would require an object parameter named `$station`. The generated method keeps the PHP argument order even if the SQL mentions the parameters in a different order. Without an interface, the parser derives the arguments from the mapping.

Queries with `criteria`, `projection` or `pagination` require an interface. Declare a parameter of the type named by the corresponding ID. For example, a select with `pagination="UserPage"` can use `findUsers(UserPage $page): array`. A missing interface stops compilation before any files are written.

Declare instance methods that return by value. An inherited method follows the same rules. Use a single type such as `string` or a nullable type such as `?Station`. A union like `int|string` or an intersection like `Countable&Iterator` stops the build before it writes PHP files. The error identifies the interface, method and unsupported type.

For a method that reads an object, return the type in the result map. A method cannot return its own declaring interface, whether written as `self` or by name. The return types `static` and `never` are also unsupported.

The repository preserves parameter names, references, defaults and variadic arguments. For example, a call to `readMany('MSK-01', 'MSK-02')` passes two values to `readMany(string ...$codes)`. PHP collects them into an array. Use `<foreach collection="codes" item="code">` and bind each `#{code}` separately.

Names such as `sql`, `client` and `value` are valid parameters. With `increment(int &$sql): int` mapped to `SELECT #{sql} + 1`, calling `$repo->increment(sql: $number)` with `$number = 7` returns `8` and leaves `$number` equal to `7`. The generator chooses separate names for its local variables. A write can still set a generated key on the supplied object, and reading an iterator still consumes it.

Use bound values for data. Keep identifiers such as table names in the SQL. For a sort order selected by a user, translate each supported choice to a fixed SQL fragment. See [dynamic SQL](../ru/reference/dynamic-sql-reference.md) for conditional clauses and lists.

### Keep SQL inside the right element

Inside a `test` expression, parentheses and unary `!` each add one nesting level. In `bind`, each nested function call adds one level. Both allow up to 64 levels per branch. The compiler reports the offset of the first excess level. The XML schema cannot check the contents of these expressions.

An explicit client name `"0"` selects that client in XML and PHP attributes. Regenerate affected mappers after upgrading. For `returning`, use `*` or a column name, optionally qualified. A `<selectKey>` accepts `order="AFTER"` and `resultType="int"` or `"string"`. The compiler rejects `0` in these attributes.

A `<choose>` needs one or more `<when>` branches and may end with one `<otherwise>`. Put SQL and CDATA inside a branch. Only whitespace and XML comments may appear between branches or inside `<bind>` and `<include>`. Move a condition shared by every branch outside `<choose>`.

An `<include refid="..."/>` inserts the contents of a mapper-level `<sql id="...">` at the point of use. Supply any spaces needed between tokens. You can include the same fragment inside and outside a `<foreach>`. Each occurrence uses its own surrounding arguments, items and indexes. Nested references must be acyclic. Repeated copies count towards the [expanded SQL limit](cli.md#xml-include-size).

Archetype joins adjacent text, CDATA and static includes before finding parameters. In `SELECT 'a<!-- note -->#{p}'`, the result is the literal string `a#{p}`. No argument is needed. Add spaces between SQL words yourself. Keep a quoted span or block comment within one branch and end a line comment with a newline before a dynamic tag.

Write each input as `#{name}` in XML and PHP attributes. For example, change `SELECT :extra + #{id}` to `SELECT #{extra} + #{id}`. The compiler rejects an active `:name` even when another occurrence uses `#{name}`. Different branches may bind different values. Quoted text and comments can contain `:name`. In automatic mode the marker must be protected in every applicable dialect. For a SQLite identifier such as `[:extra]`, select `--dialect sqlite` or use double quotes.

SQLite can silently read an unbound `@amount`, `$amount` or `#amount` as `NULL`. Write `SELECT #{amount} + #{tax}`. This check also applies in `auto` when SQLite is a possible target. A dollar sign inside a column name such as `price$usd` is part of the name. Keep the whole name in one fragment.

SQLite treats `:amount`, `:::amount` and `:::::amount` as three distinct parameters. Binding the first leaves the other two unset. Use `#{amount}` in a mapper, `?` in positional query builder calls and `:amount` with a matching binding in a `BindableQuery`. Regenerate mappers to check existing templates. A `raw` substitution that creates `:::amount`, even across several fragments, fails before the client receives the SQL. The string literal `':::amount'` stays intact.

The compiler distinguishes an outer clause from an inner window order in `SUM(n) OVER w … WINDOW w AS (ORDER BY id)`. It recognises case-sensitive PostgreSQL dollar tags, including `$метка$text$метка$`. In MySQL and MariaDB, a dollar sign can belong to an identifier. Quote such names for the target server. When composing complete SQL manually, supply the dialect if the same text could have different boundaries. Regenerate the mapper classes after upgrading so that both static filters and dynamic statements use the new boundaries.

If the SQL uses session variables or `#comment` in MySQL or MariaDB, [select the target](cli.md#targeting-one-database) with `--dialect mysql` or `--dialect mariadb`. For PostgreSQL dollar-quoted strings such as `$tag$value$tag$`, use `--dialect pg`. SQLite can read the entire string as a single parameter. An explicit `upsert="mysql"` already limits the insert syntax to MySQL and MariaDB.

For driver names such as `:1`, choose a valid mapper input such as `#{value}`. PostgreSQL array slices such as `a[1:2]` remain valid. A `trim` override cannot remove the colon of a compiled parameter or a property from its path.

Write `#{id} AS id` with a space and put the whole path inside the braces, as in `#{item.id}`. The compiler rejects `#{id}AS`, `:#{id}` and `#{item}.id` because the driver could see a different parameter. It also checks adjacent fragments. For example, `#{id}<if test="sort">ORDER BY id</if>` needs a space before `ORDER`. Keep separators in place even when a branch or an iteration produces no SQL. Use `<choose>` for mutually exclusive branches.

Use `CAST(#{id} AS INTEGER)` for portable casts. When SQLite is a possible target, including in `auto`, the compiler rejects `#{id}::int` and `#{id}(arg)`. SQLite reads the suffix as part of the parameter name and can write `NULL` even when the update reports success.

This check also applies when a `raw` substitution supplies the suffix at runtime. In automatic mode a client without a declared dialect, including an HTTP gateway, follows the SQLite rule. Select a fixed dialect only when it matches the remote database.

Mapper SQL rejects positional markers such as `?` and `?1`. Declare inputs with `#{name}`. For PostgreSQL casts such as `#{id}::int` and JSON operators select `--dialect pg`. Double a question mark in an operator for PDO, as in `payload ?? #{key}`. Question marks in strings and comments remain literal.

PostgreSQL reserves `$1`, `$2` and higher numbers for parameter positions. A number can refer to a value already bound by PDO. Write `SELECT #{amount}::int` in a PostgreSQL mapper. Both `pg` and `auto` reject direct slots in XML and PHP attributes. Regenerate mappers after upgrading to check the templates and update their dynamic branches.

Each trusted `raw` value must be free of active parameters. The generated method also checks the assembled SQL. With `parts = ['$', '1', '0']`, both `price<foreach collection="parts">${item}</foreach>` and `<foreach collection="parts" open="price">${item}</foreach>` form the identifier `price$10`. If the prefix disappears and the expression becomes `$10`, the method fails before calling the client. A single `raw` value of `$10` fails on its own.

The compiler checks each literal SQL fragment for direct parameters before checking joins. A branch containing only `$10` fails this check. To switch between two columns, put the complete names in the branches, for example `<choose><when test="wide">price$10</when><otherwise>price</otherwise></choose>`.

With `--dialect pg`, `$tag$cost $1$tag$` is a string. PostgreSQL also continues an escape string across a line break, even after a line comment. The following query returns `cost '$10'` with no parameters. Keep the line break between the two parts.

```sql
SELECT E'cost ' -- currency
'\'$10\'' AS label
```

Change the second line to `'\'$10 :rate ?\'' AS label` to return `cost '$10 :rate ?'`. Keep the question mark single inside the string. With `PdoClient`, the value stays the same when an optional `WHERE` clause supplies the only binding or when that clause is absent. This also applies to streamed rows.

Keep the operator spelling `payload ?? 'key'` even with emulated prepares and no bindings. Inside a dollar-quoted string, `$$??$$` returns two question marks and `$$--$$` returns two hyphens. The PostgreSQL compiler and client can use an equivalent escape string so PDO still sees the next binding.

Use `textSubstitution="identifier"` for a name like `u.email`, a list of names, a projection like `u.email AS address, id` or a sort like `created_at DESC NULLS LAST, id`. Pass a string or a flat array of strings or `Stringable` values. The combined list must be nonempty and at most 8192 bytes. Each name segment starts with an ASCII letter or underscore and continues with letters, digits or underscores. The validator rejects SQL operators and clause keywords, function calls, quoted names, literals and wildcards. Keep expressions such as `lower(email)` in the SQL template or a `<choose>` branch.

Bare values such as `USER`, `CURRENT_ROLE` and `UTC_TIMESTAMP` are invalid. A qualified column such as `u.user` is valid. When substitutions touch each other or literal name characters, the mapper also checks the resulting word before executing SQL.

The portable name rules reject `OVER`, `WINDOW` and `LOCK` in every segment and alias, regardless of case. Qualify `ignore`, `low_priority` and `only` with a table name to distinguish them from write modifiers. For an existing column called `over`, put a quoted expression such as `s."over" AS sample` in fixed PostgreSQL or SQLite SQL. Choose between trusted expressions with `<choose>`. The quoted output label of a projection and the property in `#{scope.union}` use their own rules. The name check covers the grammar used by Archetype. Database servers can reserve additional names.

Map external choices to application-defined fragments before passing them to the mapper. For example, `SqlIdentifiers::identifierFromAllowlist($sort, ['recent' => 'created_at DESC, id', 'name' => 'name, id'])` accepts only those two keys. In `Archetype\Sql\SqlIdentifiers`, `identifier()` checks one name, `identifierList()` checks names without modifiers, `selectList()` permits `AS` and `orderBy()` permits sort directions and null placement. Criteria, projection and keyset pagination `column` attributes require a single name. Only `<count name="total" column="*"/>` permits the wildcard for `COUNT(*)`. A syntactically valid name still needs application permission.

The generated method checks boundaries that depend on `${…}` before sending SQL to the client. With `textSubstitution="raw"`, `#{id}${op}` accepts `+1` and rejects `suffix`, which would change `:id` into `:idsuffix`. Pass a [`BindableQuery`](../ru/reference/bindable-query.md) with its bindings when the fragment needs parameters. Each `:name` must have a value in that query's bindings, even if an outer argument has the same name. The keys `name` and `:name` refer to one binding. Duplicate keys and collisions after renaming fail before execution. `Query::raw('SELECT ?', [7])` converts the positional input to a named binding. Plain strings cannot contain active parameters. On SQLite the same check covers `@name`, `$name` and `#name`, including parameters created by joining pieces. These SQLite-specific forms also cannot carry a binding inside `BindableQuery`. Use only trusted SQL in `raw` mode.

Use `-- ` followed by comment text for portability. In `SELECT 5 --2 + #{p}`, PostgreSQL and SQLite see a comment and return 5 with no binding. MySQL and MariaDB evaluate the arithmetic expression and return 17 when `p` is 10. The method signature covers both variants. The client receives only the bindings used by its SQL.

With `--dialect pg`, `SELECT 5 /* a /* b */ #{ghost} */ + #{n}` takes just `n`. PostgreSQL closes the outer block at the second `*/`. The compiler checks for a missing closing delimiter even when there are no parameters. The same rules protect text inside the comment when a generated method adds a filter. For mixed connections, use a single block such as `/* a and b */`. Automatic compilation reports nested comments before checking the method signature.

## Build a query in PHP

Use `Query::select()` or `Query::raw()` for SQL that the application assembles outside the mapper. Supply one value or `BindableQuery` per `?` in `where()`, `having()` or `raw()`. Keep the projection, sources, joins and sort and group keys free of parameters. Choose those fragments from trusted application code.

For PostgreSQL use `Query::raw('SELECT ?::int', [7], SqlDialect::PgSql)`. A custom `BindableQuery` can return `SELECT :n::int + :n` with `['n' => 7]`. An active `$1` is invalid in both forms, including when the dialect is unknown. If a condition fails validation, the builder retains its previous clauses, bindings and parameter numbering.

```php
use Archetype\Query\Query;
use Archetype\Sql\SqlDialect;

$ids = Query::select('id', dialect: SqlDialect::Sqlite)
    ->from('stations')
    ->where("id = ? --first candidate\n OR id = ?", [1, 2])
    ->where('org_id = ?', [7]);

$rows = $ids->fetchAll($db);
```

The organisation filter applies to both alternatives. Each call to `where()` or `having()` prepares one complete predicate. The builder groups top-level alternatives and ends line comments before adding `AND` or another clause. Casting to a string, fetching rows and embedding the query preserve the conditions and parameter order.

Without `dialect:`, use portable syntax such as `-- note`, `/* note */` and `CAST(? AS INTEGER)`. The builder rejects ambiguous quotes, comments and parameter forms before execution. For `--note` on SQLite or PostgreSQL, `#` comments on MySQL or MariaDB, or PostgreSQL dollar quotes and JSON operators, set the dialect when building the query. For example, `Query::raw('SELECT ?::jsonb ?? ?', ['{}', 'id'], dialect: SqlDialect::PgSql)` uses the PDO escape for a literal question mark. Use an unnumbered `?` for each value.

Set the same syntax on the outer builder when embedding dialect-specific SQL. `union()` and `unionAll()` use the first explicit dialect among their parts. A known conflict with another part, a parent query or a client's reported syntax raises an exception. MySQL and MariaDB share lexical rules. An unknown client syntax leaves the choice of a compatible connection to the application.

If you implement `BindableQuery`, add a readable `?SqlDialect $dialect` property. Return the dialect used to build the SQL. A portable implementation can use `public ?\Archetype\Sql\SqlDialect $dialect { get => null; }`. For an existing statement and its named values, you can also use `new \Archetype\Query\RawExpression('SELECT :id', ['id' => 7])`.

## Pass an object to a query

Use the [SQLite tutorial](getting-started.md) project. Save each type under `src/Blog` so Composer can load it during generation. Place `posts.xml` in the project root.

### `src/Blog/User.php`

```php
<?php
declare(strict_types=1);

namespace App\Blog;

final class User
{
    public function __construct(public int $id) {}
}
```

### `src/Blog/Post.php`

```php
<?php
declare(strict_types=1);

namespace App\Blog;

final class Post
{
    public int $id;
    public int $userId;
}
```

### `src/Blog/Posts.php`

```php
<?php
declare(strict_types=1);

namespace App\Blog;

interface Posts
{
    /** @return list<Post> */
    public function getPostsByUser(User $user): array;
}
```

### `posts.xml`

```xml
<mapper namespace="App\Blog" interface="App\Blog\Posts">
  <resultMap id="PostMap" type="App\Blog\Post">
    <id property="id" column="id"/>
    <result property="userId" column="user_id"/>
  </resultMap>
  <select id="getPostsByUser" resultMap="PostMap">
    SELECT id, user_id FROM blog_posts WHERE user_id = #{user.id} ORDER BY id
  </select>
</mapper>
```

### Run the query

Generate the classes from the project root.

```sh
php vendor/bin/archetype codegen --in posts.xml --out var/generated --dialect sqlite
```

Append this block to the tutorial’s `run.php`. Running `php run.php` should print `11,12` and `21` after the temperatures.

```php
$db->update('CREATE TABLE blog_posts (id INTEGER PRIMARY KEY, user_id INTEGER)');
$db->insert('INSERT INTO blog_posts VALUES (11, 1), (12, 1), (21, 2)');
$posts = \App\Blog\BlogRegistry::create($clients, new \Archetype\Mapper\SessionContext());
$user = new \App\Blog\User(1);
echo implode(',', array_column($posts->getPostsByUser($user), 'id')), PHP_EOL;
$user->id = 2;
echo implode(',', array_column($posts->getPostsByUser($user), 'id')), PHP_EOL;
```

For `$mapper->getPostsByUser($user)` the generated method uses `WHERE user_id = :user__id` and reads the current `$user->id` on every call. With a public zero-required-argument `getId()`, automatic access calls that getter directly. An explicit `propertyMap` can select another access method or add a conversion. The compiler reports a missing property on a known class. Dynamic objects use the runtime property helper.

An exact parameter name wins. Without `$id`, `#{id}` can refer to a property on the only object argument. With two objects use `#{user.id}` explicitly. The same rules apply inside `test` and `bind`. Paths allow one member. `#{userId}` and `#{user.profile.id}` are not aliases for `#{user.id}`.

A declared `?User $user` may be `null`. Binding `#{user.id}` then passes SQL `NULL`. For dynamic objects a missing member raises an error, while a member whose value is `null` is valid. A typed array field mask still treats an absent key in `<if test="fields.email">` as false. An explicit `readAccess="getter" getter="customerNumber"` calls `customerNumber()` even when the object implements it through `__call`.

With more than one object, name the generated-key recipient explicitly. In `add(User $user, User $source)` the insert can bind `#{source.id}` while `<selectKey keyProperty="user.id" …>` assigns the new ID to `$user`. The compiler reports an unused `$source` if it never appears in the mapping.

For a nested collection, `<collection property="posts" column="id" select="getPostsByUserId"/>` passes the scalar column value. Give its select a method such as `getPostsByUserId(int $userId)` with `#{userId}`. Share SQL fragments using `<sql>` and `<include>` if both methods are needed.

Run `php vendor/bin/archetype explain --in posts.xml --statement getPostsByUser --json` to inspect the accessor in `inputs` and the driver parameter in `variants`.

## Bind an object for a write

The [stock example](../../tests/fixtures/xml/examples/write-argument.xml) has no PHP interface. The generated `store(\stdClass $row)` accepts an object. For `$mapper->store((object) ['units' => '0'])` the driver gets integer `0` under `:row__quantity`.

```xml
<mapper namespace="App\Stock">
  <propertyMap id="Fields" type="stdClass">
    <property name="units" cast="strict:int"/>
  </propertyMap>
  <writeMap id="Stock" type="stdClass" propertyMap="Fields">
    <field property="units" column="quantity"/>
  </writeMap>
  <insert id="store" writeMap="Stock" writeParam="row">
    INSERT INTO stock (quantity) VALUES (#{row.quantity})
  </insert>
</mapper>
```

For `insert`, `update` and `delete`, `writeParam` names the object argument. With an interface the compiler can infer it from one parameter matching `writeMap.type`. Without an interface, specify `writeParam` and use a member path such as `#{row.quantity}`. A bare `#{quantity}` is a separate argument in that case. Keep collection inputs and scalar bindings separate from the mapped object.

| Input | Rule before SQL |
|---|---|
| Explicit `writeMap.propertyMap` | The two maps must name the same type. An array or an unrelated object fails the generated type check, even if a condition skips every field. |
| Object without an explicit property map | Use the declared class when known, otherwise the actual class, including for `foreach` and bulk items. The first map for that type wins. Otherwise use the most specific mapped parent class or interface. |
| Free array in a method without an interface, a `foreach` item or a bulk item | The key must exist. Its value, including `null`, passes through unchanged. To require a conversion, pass the mapped object. |
| Missing member | The compiler reports a missing property on a known class. Dynamic access checks the instance before binding. |
| Nullable object parameter in an interface | A null object supplies SQL `NULL` without reading a member. A present object with a null member still runs the field conversion. |

If two inherited maps apply and neither type is more specific, declare a map for the concrete class. The compiler reports ambiguity for a known class. Dynamic inputs fail before SQL.

On an input field, `converter` calls `to()`. A `secret="true"` field uses its converter or the mapper's `secretConverter`. A `cast` also receives `null`, so `strict:int` rejects a null member. On a result field SQL `NULL` skips conversion. Non-null results prefer `from()` and fall back to `to()`. Define rules in both directions when you need both.

The first active use of a converted field supplies its value to repeated conditions, aliases and placeholders in the same SQL execution. This includes a converter result of `null`. A loop item has its own value on each iteration. An argument shared by all iterations keeps one value. Separate statements, including a key query, evaluate their inputs separately. Avoid relying on converter side effects.

For a managed single-row write, the mapper checks a prepared ID or collection owner key against the input to `to()` or `cast`. For example, a getter can return the same ID object that the mapper captured, while the converter returns a string for SQL. Returning a different object at binding time stops the write before SQL. The check uses the original read and does not call the converter again.

Regenerate the mapper and data access classes together. Check `inputs` in [`explain --json`](cli.md#explain-a-mapper-statement) for the argument type, resolved property and conversion.

## Filter rows for each organisation

Direct calls bind the tenant and audit actor supplied by the application. For generated graph calls, [set them on the session](runtime.md#set-the-tenant-and-author-for-graph-writes) before scheduling a write. An active policy argument takes precedence over a matching field or write column.

Give each active policy role in a method its own PHP argument. The compiler compares the names for `tenantParam`, `withDeletedParam`, `policyScopeParam`, `auditActorParam` and the arguments used by `globalFilter`. Names are case-sensitive. A [table lookup in `selectKey`](#read-the-key-after-an-insert) shares the insert's arguments, so its filter also needs a separate input. A connection-local key function uses no such filter.

Both mapper and statement filters can reuse `#{filter.active}` or read other fields of `$filter`. Keep `$filter` separate from the scope provider. Ordinary SQL can reference a policy argument, and the same actor can supply both creator and editor on insert. Other methods and disabled policies reserve no names.

**When upgrading**, split any shared argument in the mapping, the PHP interface if present and all callers before regenerating the mapper. For example, use `tenantParam="orgId"` and `withDeletedParam="includeDeleted"` with `history(int $orgId, bool $includeDeleted)`. Call `$stations->history($orgId, $canViewDeleted)`. For writes, pass the actor ID separately from the organisation ID.

Each configured `tenantColumn`, `auditCreatedByColumn` or `auditUpdatedByColumn` can identify only one property in a `resultMap` or `writeMap`. The compiler drops the table qualifier from the policy name and ignores ASCII case when matching it against the complete mapped name, including any embedded prefix. It checks each map even during partial validation. The result map and the write maps used for the same object must agree on that property. Give the tenant, creator and editor separate properties.

For example, with `auditCreatedByColumn="docs.created_by"`, mapping `created_by` to `creator` and `CREATED_BY` to `copy` is ambiguous. Remove the duplicate or select the extra value as `creator_copy` and use that exact alias for `copy`. To read `created_by AS author_id`, map `author_id` to `creator` in the result map and `created_by` to `creator` in the write map. Row keys are always literal. Aliases unrelated to a configured policy can still differ only in case. Regenerate the mapper after correcting the mapping.

Suppose the stations table also has `org_id`, `active` and `deleted_at` columns. Set `tenantColumn="org_id"`, `tenantParam="orgId"`, `globalFilter="active = 1"` and `softDeleteColumn="deleted_at"` on the mapper. Pass the organisation ID to each scoped method.

For a static select, the compiler inserts `org_id = :orgId AND active = 1 AND deleted_at IS NULL` before the outer sort and limit. Each call binds its own `orgId`. A name such as `#{scope.union}` refers to the argument's property even when the property name matches a SQL keyword.

With `policyScopeParam`, the fixed filters stay in the template. Suppose a `PolicyScopeProvider` returns `new SqlPolicyScope('region_id = :region OR public_access = 1', ['region' => 3])`. The method adds `AND (region_id = :region OR public_access = 1)`. Both alternatives must satisfy the organisation, activity and soft-delete filters. Passing `true` for `withDeletedParam` removes only the soft-delete check. Returning `SqlPolicyScope::none()` leaves the other filters in place.

Regenerate mappers that use `policyScopeParam`. When you [target one database](cli.md#targeting-one-database), the method uses its dialect for the provider's predicate and all subsequent changes to the query. In `auto`, the method uses the client's dialect even when the template itself is portable. This matters for SQLite bracketed identifiers and PostgreSQL escape strings continued across lines.

For dynamic SQL or a text substitution, the compiler combines the fixed conditions and groups alternatives joined by `OR`. Once the method has assembled the SQL, it locates the outer `WHERE` and inserts the prepared predicate in one pass. It then applies any optional filters.

Pass a comment-free predicate to `SqlPolicyScope`. A scope can run on any connection, so `--note` and `#` outside quoted text count as possible comments. For `textSubstitution="raw"`, use trusted SQL only. A custom client without dialect information can use portable predicates. If the supported dialects disagree on quote or comment boundaries, the method stops before sending the query. Have the client implement `ProviderCapabilitiesProvider` and supply `ProviderCapabilities::$dialect`, or rebuild with the appropriate target, for example `--dialect pg`.

In the example above, you can also pass `[':region' => 3]`. The scope strips one optional leading colon and checks [binding names](runtime.md#pdo-settings-and-bindings). A predicate may refer to a value the method already binds. Omit that key from the scope. Supplying `orgId` or `:orgId` would conflict with the tenant input, even if one value were `null`. The key `::orgId` is invalid. Embedded queries have their own bindings and receive a distinct prefix.

Supply one boolean expression to `SqlPolicyScope` or `Query::where()`. A top-level `UNION`, `INTERSECT` or `EXCEPT` is invalid in a predicate. A parenthesized subquery such as `id IN (SELECT id FROM a UNION SELECT id FROM b)` is valid.

Regenerate mappers that add row filters, especially those built in `auto` mode. Move executable conditions into ordinary SQL. In `auto`, `mysql` and `mariadb`, the compiler rejects executable comments (`/*! … */` and `/*M! … */`) in `globalFilter` or where they prevent adding a static filter. If a dynamic branch supplies such a comment, the method uses the selected dialect or the client's syntax. PostgreSQL and SQLite treat it as an ordinary block comment. For MySQL, MariaDB or unknown syntax, the method stops before sending an ambiguous query.

For example, with `tenantColumn="tenant_id"` and `tenantParam="tenant"`, the filter in `SELECT s.offset FROM samples s ORDER BY s.offset LIMIT 1 OFFSET 0` goes immediately before `ORDER BY`. Both references to `s.offset` still name the column. Keep each mapped operation to one statement. An unfinished comment, unbalanced parentheses or a MySQL executable comment can make the insertion point ambiguous. In that case the operation fails before execution.

### Read the key after an insert

A table lookup in `<selectKey>` inherits the insert's tenant scope and the mapper's `globalFilter` and `softDeleteColumn`. Setting `applyTenantScope="false"` on the insert disables only the tenant condition. Use a lookup that uniquely identifies the new row within that scope. For example, assume that `(org_id, code)` is unique.

```xml
<mapper namespace="App\Items" tenantColumn="org_id" tenantParam="tenant"
        globalFilter="enabled = #{visible}" softDeleteColumn="deleted_at">
  <insert id="save">
    INSERT INTO items (code, enabled) VALUES (#{code}, 1)
    <selectKey resultType="int">SELECT id FROM items WHERE code = #{code}</selectKey>
  </insert>
</mapper>
```

Calling `save('A', 7, 1)` binds `code` and `tenant` on the insert. The key query also binds `visible`. Its compiled condition is `WHERE code = :code AND org_id = :tenant AND enabled = :visible AND deleted_at IS NULL`. A read/write split uses the primary for this lookup even with sticky reads disabled.

With any of these policies active, select one column or a simple `MIN`, `MAX` or `COUNT` from one named table. Match any qualified policy columns to the table or its alias. Keep `globalFilter` to a single predicate. Put `ORDER BY` and `LIMIT` in the key query. The compiler rejects joins, subqueries, set operations, unrecognised function calls and `${...}` substitutions when it cannot establish the scope. Without read policies, existing substitution rules still apply.

For a connection-local key use `SELECT last_insert_rowid()` on SQLite, `SELECT LAST_INSERT_ID()` on MySQL or MariaDB, or `SELECT lastval()` on PostgreSQL. To name a specific PostgreSQL sequence, use a literal such as `SELECT currval('items_id_seq')`. These queries need no filter arguments. With policies active, a fixed target checks the function at compilation. In `auto` the client must report a compatible dialect before the insert. You can also use `keyFromParam`, `returning` or the driver's generated key without a second query.

If the insert affects zero rows, the mapper skips the key query. If no key is available, the mapper leaves `keyProperty` unchanged and returns `null` for a nullable result or throws for a required key. Use an explicit transaction to roll back a successful insert when the lookup fails.

Regenerate the mappers and inspect `selectKey` in `explain --json`. Add any filter arguments to the insert method, even when only the key query uses them. For graph writes, provide a mapped field or the appropriate write context for each argument.

### Protect columns in graph updates

For each `UPDATE` used by a graph or relation, the compiler checks which columns your `SET` can change. The check covers full updates, including automatic writes from `flush()`, and every `fields.*` branch.

- With tenant scope enabled, leave `tenantColumn` out of `SET`. The tenant predicate limits which rows can change. Setting `applyTenantScope="false"` on a statement disables its tenant scope and leaves the author rules in force.
- Omit `auditCreatedByColumn` and `auditUpdatedByColumn` from `SET`. The creator stays protected even if the update takes no actor argument. Archetype sets the editor from the actor captured for the graph operation.

For example, with `auditCreatedByColumn="created_by"` and `auditUpdatedByColumn="updated_by"`, write `UPDATE docs SET title = #{doc.title} WHERE id = #{doc.id}`. You can still read `created_by` in a condition.

After the assignments, the outer `WHERE` can be dynamic. With `textSubstitution="identifier"`, `WHERE ${doc.lookup} = #{doc.id}` can use a name such as `docs.id`. For an ID list, `<foreach>` can supply `open="WHERE id IN ("` and `close=")"`. Use `empty="error"` to stop the write when the list is empty. Raw substitutions and variable assignment targets prevent the compiler from verifying the protected columns.

With any of these columns protected, compilation fails if the compiler cannot determine all assignment targets. Remove manual assignments to protected columns, use explicit column names in place of tuple targets or text substitutions, and regenerate the mappers. For a standalone repository statement outside the graph, the application controls the written columns and supplies the policy arguments explicitly.

### Limit the columns in a partial update

In a graph update, `fields.name` selects the whole branch. The compiler checks every column on the left of `=` in that branch against the current statement's `writeMap` for the entity. Only `write="update"` and `write="both"` allow a write. A column marked `insert` or `never`, or omitted from the map, can still appear in an expression or in `WHERE`. Each step in an update chain needs its own permission.

For example, if the map allows both `name` and `email`, selecting `name` can save them together.

```xml
<set>
  <if test="fields.name">name = #{user.name}, email = #{user.email},</if>
</set>
```

After a successful write the snapshot records both properties. To save them independently, give each assignment its own `<if>`. Keep all assignments inside `<set>`, including the version increment for an optimistic update.

`flush()` and `markDirty($user)` compare the object with its snapshot. They select a branch that writes the changed property, preferring the matching `fields.*` key when it writes that property. In the example, editing only the email selects `fields.name`. Load both properties before saving the group. A second `flush()` without further edits issues no update.

An explicit mask such as `markDirty($user, ['name'])` selects the named branch exactly as written. Adding `email` to its assignments does not create a `fields.email` key. If you also define a separate `fields.email` assignment, automatic detection skips that redundant assignment when the group already covers it in the same statement. Avoid requesting both explicitly. PostgreSQL rejects two assignments to the same column.

Without an applicable `writeMap`, the compiler uses the non-ID fields of the `resultMap`. It can resolve an alias from a simple, unambiguous projection of the updated table on the same client. If reads disagree or the physical name cannot be inferred, supply an explicit `writeMap` with the physical column names, including any embedded prefixes. In PostgreSQL and `auto` mode, use the exact case of a quoted target and lowercase for an unquoted target in the write map.

If the compiler cannot verify a target or a branch writes a forbidden column, it rejects the mapping. Split the branch, move the assignment to an operation that permits it or correct the column mapping. Keep the intended permissions and regenerate the mappers.

### Conditions and local values

In XML and PHP attributes, `<if>` and `<when>` treat `x == null` as true only for `null`. The values `0`, `0.0`, `false`, `''` and `[]` all satisfy `x != null`. This also applies with the literal on the left or in parentheses, as in `null != x` or `x == (null)`. An empty list passes `ids != null`, so the enclosed `<foreach>` applies its `empty` rule. Use `test="active"` to test a flag and `test="name != null and name != ''"` to skip empty strings.

Regenerate existing mappers to apply these checks. For a single-row update or delete, require the key and write `WHERE id = #{id}` unconditionally. For `UPDATE` and `DELETE` with `<where>` or `<trim prefix="WHERE">`, the mapper checks the outer `WHERE` before adding policy filters. If it disappeared, the call raises `RuntimeException` before execution. A `SELECT` may still omit the clause. Use `empty="error"` to reject empty lists, or `empty="1=0"` to match no rows when the loop supplies the entire predicate.

Both `test` and `bind` use decimal literals. Use `0`, `10` or `0.25`. Quote an identifier such as `'010'` to keep its leading zeros. The compiler rejects `08`, `010`, an out-of-range integer or a trailing decimal point. In `bind`, `1 . 2` concatenates two values while `1.2` is one number. Double a single quote inside a string literal. A quoted `'user.id'` is text. Within `foreach`, local names shadow the outer scope and expire when the loop ends.

### Bind a list of values

```xml
<select id="findUsersByIds" resultType="array">
  SELECT id, username FROM users WHERE id IN
  <foreach collection="ids" item="id" open="(" separator="," close=")" empty="null">
    #{id}
  </foreach>
</select>
```

Each element gets a separate binding. Repeating `#{id}` in the same text fragment reuses that element's value. A nested loop can read outer values, and its `empty` expression runs in the enclosing scope. If the list is empty or every iteration is skipped, this example produces `IN (NULL)`. The default `empty="skip"` would leave the preceding `IN` without a list.

Regenerate all mapper classes together. The compiler locates local parameters and text substitutions in advance. The generated PHP builds local names directly and formats each distinct text input once per fragment. An embedded query supplies its own SQL and bindings at execution time.

## Choose the shape of the result

What should happen if the station doesn't exist? A lookup by a code supplied in a form might reasonably find nothing. A missing station in an import that expects every code to exist might instead signal an error. Express that choice in the return type.

| Query | PHP contract | Mapping |
| --- | --- | --- |
| One required station | `readStation(string $code): Station` | `resultMap="StationMap"` |
| One optional station | `findStation(string $code): ?Station` | The same result map and a nullable return type |
| Several stations | `allStations(): array` | The same result map and a query that returns several rows |
| A count | `countStations(): int` | `resultType="int"` and a single column |

A required object raises an exception when there is no matching row. A nullable return type lets the caller handle `null`. Specify ordering and limits in the SQL when they matter.

## Declare a query with PHP attributes

Sometimes a caller only needs a number. Add one method to the [tutorial application](getting-started.md) to read the stored temperature directly. The method uses the same table and connection as the XML mapper.

XML `<mapper>` and PHP `#[Mapper]` require a non-empty `namespace`. Use one backslash between segments, as in `App_2\Daily3`. Each segment starts with an ASCII letter or `_` and continues with ASCII letters, digits or `_`. The parser trims outer whitespace first, then outer backslashes. Both `App\Bad-Name` and `App\\Daily` fail while parsing the draft, before PHP generation. The error identifies the XML root or the interface declaring `#[Mapper]`.

### `src/Stats/Readings.php`

```php
<?php
declare(strict_types=1);

namespace App\Stats;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\Stats')]
interface Readings
{
    #[Select(sql: 'SELECT degrees_c FROM weather_stations WHERE station_key = #{code}')]
    public function temperature(string $code): int;
}
```

From the application root, scan the directory containing the new interface.

```sh
php vendor/bin/archetype codegen --in src/Stats --out var/generated
```

Append these lines to `run.php` and run `php run.php`. Leave the existing script in place so the new query can see the in-memory table.

```php
$stats = \App\Stats\StatsRegistry::create($clients, new \Archetype\Mapper\SessionContext());
echo $stats->temperature('MSK-01'), PHP_EOL;
```

The last line should be `15`. Try moving these two lines just above `$work->flush();`. You'll see `12` at that point, even though `$station->temperature` is already `15`. The scalar query reads the stored value. [Change tracking](runtime.md#understand-a-managed-object) explains what happens when you ask for the object again.

### Return a list or an object

For a method returning `array`, a plain select gives a list of rows. Add `resultType: 'int'` to the attribute to get a list of integers from the first column. The supported `resultType` values are `int`, `float`, `string`, `bool` and `array`.

To read objects with an attributed method, define a result map in XML. Set the `xml` argument of `#[Mapper]` to the file path relative to the input directory. Reference the map with `#[ResultMap('StationMap')]` on the method. Define each statement once. The [attribute guide](../ru/reference/attribute-mapping.md) has a complete example.

In a hybrid mapping, both namespaces must be valid and may differ. The merged XML determines the generated class names, including any `name` or `classPrefix` setting. A `client: 'primary'` setting in `#[Mapper]` applies only to attributed statements. A method can override it with `client: 'replica'`. XML statements without a `client` use `default`.

Use only one statement attribute per method. You can add one `#[ResultMap]` alongside `#[Select]`. Errors in these declarations identify the interface and method.

### Write SQL in an attribute

Ordinary SQL in a PHP attribute can contain `id < #{limit}`, `code<trim (label)`, `mask & 1` and the literal `'<if>'`. An opening `if`, `choose`, `where`, `set`, `trim`, `foreach` or `bind` tag outside SQL quotes and comments makes the whole string an XML fragment. Follow XML escaping rules throughout that fragment, including in SQL literals. For example, write `<if test="limit != null">AND id &lt; #{limit}</if>`. Use `when` and `otherwise` inside `choose`. For dialect-specific quoting, select the same [target](cli.md) when checking and generating the mapper.

## Choose how to construct objects

With the default `constructor="none"`, loading a row bypasses the constructor. The compiler checks each mapped class, including embedded values and discriminator targets. It emits `new` without arguments for a known, instantiable user class with no declared or inherited constructor. Otherwise, it uses a cached `ReflectionClass` to bypass construction. Both paths keep the same property access rules.

**Regenerate the mapper classes after changing constructors in a class, parent or trait.** Deploy them with the matching model classes. Stale code containing `new` could call a newly added constructor even in `none` mode.

Use `constructor="auto"` to pass mapped values in constructor parameter order. It also accepts a class without a constructor. For `constructor="explicit"`, list the arguments in call order using `<arg property="..."/>` inside `<constructor>`. Both modes require the class at compile time and a public constructor if one is called.

A managed read can fill missing properties on an existing object, even when another mapper created it and the query has no lock. Constructor arguments therefore need a valid assignment path for that read. The compiler checks configured setters and writable properties in the scope of the generated hydrator. For a projection that only uses its constructor, choose `noIdentity="true"` on the select or omit the identity mapping when appropriate.

Use `stdClass` for a row with dynamic properties. For example, `read(string $id): ?\stdClass` can return an object with an integer `id` and a string `label` when both columns have values.

```xml
<resultMap id="Row" type="stdClass">
  <id property="id" column="id" cast="int"/>
  <result property="label" column="label" cast="string"/>
</resultMap>
<select id="read" resultMap="Row">SELECT id, label FROM reports WHERE id = #{id}</select>
```

Both `none` and `auto` support `stdClass`, including refilling an object and building a result from `RETURNING *`. Use distinct classes for unrelated entities whose IDs can overlap in one session. The identity map keys objects by class and ID.

When a join replaces a link on a managed `stdClass` or `#[AllowDynamicProperties]` object, [rollback](runtime.md#what-happens-to-related-objects) restores its previous reference or explicit `null`. A newly created property is removed. This requires an actual property on the instance. A value exposed only through `__get` and `__set` has no such storage.

## Check property access

When the class is available at build time, the compiler checks the methods and properties used by the selected statements, snapshots and graph writes. For example, this field requires `recordName()` when the mapper fills the object.

```xml
<result column="name" property="name" writeAccess="setter" setter="recordName"/>
```

Even if `$name` is public, a missing `recordName()` raises `MappingException` during compilation. The error identifies the map, property, method and XML line. The compiler checks instance methods for visibility and argument count. Getters must work with zero arguments and setters must accept one. Optional and variadic parameters are supported.

| Operation | Access at the call site |
|---|---|
| Bypass a user class constructor or refill an instance of that class | The closure runs in the mapped class scope. It can call a private setter on that class or an inherited protected setter. A parent's private method is outside that scope. |
| Fill an instance of a PHP internal class such as `stdClass` | PHP forbids binding a closure to that class. Writes and reads for keys or snapshots need publicly accessible properties or methods. |
| Call the constructor | Properties passed to the constructor need no setter on the first load. Any remaining setters must be public. |
| Build an `embeddableMap` | The builder calls setters from outside the class, including when it bypasses the constructor. |
| Read SQL arguments, identities and snapshots | The mapper calls getters from outside the class. An ID check after assignment can also call the getter inside the bound closure. |
| Advance or restore an optimistic version | Both calls use the field's `writeAccess`. The mapper needs a public setter or a mutable property. |
| Set a relation, back-reference or separately returned key | The receiving map's `assign` policy selects a public setter or property access. |

A locking read can refresh an existing object without calling its constructor again. A lazy association and `returning="*"` with `assignToParam` also fill existing objects. Check the write path for constructor arguments when using these operations.

Property access respects private parent fields, `private(set)` and PHP 8.4 hooks. A get-only virtual property can supply a snapshot but cannot receive a direct assignment. A `readonly` property can be initialized once. A different value on refresh raises an error.

The compiler leaves unknown types, methods supplied by concrete implementations of interfaces, SQL array inputs and supported `__get`, `__set` and `__call` operations to PHP. A key with no backing property needs declared public accessors for rollback. If the getter can return `null`, the setter must accept it.

Regenerate the mapper classes together after changing accessors. For ID parameters passed by reference, the generated code keeps the original value for comparison. Changing the identity in a setter or constructor raises `UnexpectedValueException` before the mapper registers the object.

### Track an embedded value

Suppose `ProductMap` declares `update="updateProduct"`. The update's `writeMap` maps `price.amount` to `price_amount` through an `embeddable` with `columnPrefix="price_"`. Use `#{price_amount}` to bind the value and `fields.price_amount` to guard a partial update. A null `price` supplies SQL `NULL` without reading `amount`.

For embedded fields with `write="update"` or `write="both"`, the graph snapshot needs both properties on the read side. The read prefix may differ. If the write map refers to `price.minor` while the read map declares only `price.amount`, compilation reports the write map, property and XML location. Align the PHP property names or use a separate SQL method outside the graph when the value is only an input. See the [complete product mapping](../../tests/fixtures/xml/codegen/codegen-embeddable.xml).

## Convert column values

For `int`, `float`, `string` and `bool`, generated field casts and scalar `resultType` queries use PHP casts directly. For example, `cast="bool"` converts the string `"false"` to `true`. Use `cast="strict:bool"` for textual boolean values. The XSD checks the spelling of casts and constructor modes. The compiler also checks reserved PHP class names and reports unsupported casts at the mapped property and XML line.

When reading a field, a missing column is an error. A SQL `NULL` skips conversion. A custom converter uses `from()` when available and falls back to `to()`. When binding a `propertyMap` parameter, `to()` receives even a null value. The two directions keep separate converter instances and reuse them across calls. Keep request state out of converters.

For `cast="enum:App\UserStatus"`, an invalid backing value raises `ValueError` with the enum name and input type. The message omits the value. This also applies to the built-in `::from` named explicitly through `enum:` or `class:`. An argument of the wrong type still raises `TypeError`. Application factories and converters keep their own exceptions, so review their messages and trace arguments before logging.

## Preserve the identity of a row

If a cast or converter returns an object for an ID, it must implement `Stringable`. The mapper compares its string form with the original column and checks the assigned ID after a constructor, setter or property hook runs. A different key stops hydration before the object enters the session.

Imagine a station with the code `001`. Casting it to an integer would make it indistinguishable from `1`. Archetype rejects the conversion with `UnexpectedValueException`. Converting the string `"1"` to the integer `1` is fine because the key stays the same. Use a string for identifiers with significant leading zeroes. For a composite key, select every key column. The same rule applies to each part. Generated mappers order composite keys by PHP property name using case-sensitive string comparison. Declare the same ID properties for a type across the session. After regenerating, clear the affected L2 entity and collection regions.

Use `cast="strict:int"` when the value must fit in a PHP integer. An out-of-range decimal string raises an exception. `strict:float` rejects non-finite results, nonzero values that round to zero and integer inputs that lose precision. Decimal fractions and exponent notation use normal floating-point precision. These conversions also apply to bound values in a `propertyMap`.

A map with relations needs a complete root key in every returned row. A `null`, an empty string or an integer zero in the key raises `UnexpectedValueException`. A missing row can still produce `null`.

### When a join finds no related row

For a `LEFT JOIN`, the mapper needs to distinguish two cases. The query might return the child key as `NULL`, or the query might have left out the key column altogether.

- Select all child key aliases. For an association without a key, select all mapped columns, including embedded fields. A missing alias raises an exception.
- If there is no child, the mapper sets the association to `null`, even on a previously loaded parent. Declare the property or setter parameter nullable.
- For [embedded objects](../ru/reference/embeddables.md), `nullIfAll` and `nullIfAny` inspect the raw columns before casts, converters and required-field checks.

### Page owners with collections

A row limit can split a collection assembled from the same result set, even inside a joined association. The compiler rejects `pagination` on that map. Its generated criteria class supports filtering and sorting and omits `limit()` and `offset()`.

Select one row per owner and load the children through a separate `select` or a batch query. Both offset and keyset pagination then apply to owners. A relation can still specify a `resultMap` for writes. If you previously used both `resultMap` and `select`, regenerate the mapper classes together to expose the available bounds on the criteria class.

Regenerate criteria and pagination classes together when upgrading. Custom SQL modifiers can apply both bounds in one call to `SqlClauses::appendPageBounds($sql, $limit, $offset, $dialect)`. Pass `null` for an unused bound. An existing outer bound takes precedence. Keyset pages still reject `offset()`.

A collection select returns all rows even if its return type is `mixed`. Prefer `array` or `iterable`. For a `bool` argument, the loader accepts booleans, `0`, `1`, `"0"` and `"1"`. A flat batch select preserves repeated rows, including duplicates from a SQL join. Use `DISTINCT` for unique rows. A map with nested relations groups rows by child ID.

### Batch a collection select

For each `<collection select="…" batch="true">` choose exactly one of the two forms below, even without a cache. The compiler reports an ambiguous batch before generating PHP. To keep a single-owner method only, remove `batch`, `selectBatchId` and any unused batch options. That method runs once per distinct eligible key on the path. Associations and collections assembled from a join keep their existing rules.

**Use positions for general comparisons.** Suppose `offers(string $code, float $rate)` returns offers ordered by ID. Under a case-insensitive collation both `APR` and `apr` can match the same offer. Have `offersByKeys(array $keys)` return it once for each matching input.

```xml
<collection property="offers" column="{code=code,rate=rate}" select="offers"
            selectBatchId="offersByKeys" batch="true" batchPositionColumn="list_pos"
            batchChunk="40"/>

<select id="offers" resultMap="Offer">
  SELECT id, code, rate FROM offers
  WHERE code = #{code} AND rate = #{rate} ORDER BY id
</select>
<select id="offersByKeys" resultMap="Offer">
  <foreach collection="keys" item="key" index="pos" separator=" UNION ALL " empty="error">
    SELECT #{pos} AS list_pos, id, code, rate FROM offers
    WHERE code = #{key.code} AND rate = #{key.rate}
  </foreach>
  ORDER BY list_pos, id
</select>
```

The `foreach` index starts at zero in each chunk of misses. For `[A, B, C, A]` with B cached, the first two positions identify A and C. Every result row must include the position as an integer or a canonical decimal string in range. Reserve the alias for this purpose. The mapper removes it before hydration and rejects missing, malformed and out-of-range values. Check duplicate aliases at the database too, since a driver may merge them. Keep each owner's rows in the same deterministic order and multiplicity as the single call. An incorrect but valid position, a missing branch or a global `LIMIT` can silently change a list.

For one column bind `#{key}` directly. With multiple columns supply a separate `selectBatchId` and bind the named components as above. Both queries must use the same client, visibility and result map. SQL in `#[Select]` works with the same XML relation and `#[ResultMap]`. When only a list method exists, its reference call is the same method with one raw value in the list. No scalar conversion is inferred from `array`.

**Keep an IN query for exact integers.** Use this declaration only when the schema, driver and writes preserve each key as an exact PHP-range integer. Check the storage type and comparison semantics. A PHP `int` can match both `'1'` and `'01'` in a MySQL text column.

```xml
<collection property="posts" column="user_id" select="postsByUser"
            batch="true" keyComparison="exactInteger" batchChunk="100"/>

<select id="postsByUser" resultMap="Post">
  SELECT id, user_id, title FROM posts WHERE user_id IN
  <foreach collection="ids" item="id" open="(" close=")" separator="," empty="error">
    #{id}
  </foreach>
  ORDER BY user_id, id
</select>
```

Map `user_id` on `Post` and return it under that name. The compiler checks a direct scalar or tuple `IN` with one `foreach`, physical columns, a simple projection and optional column ordering. A separate single method must use matching equalities on the same table, projection and relative order. For expressions such as `ABS`, joins, additional filters or mixed types use positions. Untyped inputs must already be integers. Returned key parts can also be canonical decimal strings. A row outside the current chunk fails the read.

`batchChunk` is an upper bound. Positioned reads default to 40 and cap a chunk at 500. The planner also budgets 32,766 placeholders, counting repeated bindings in the SQL loops. The example uses three per pair. Short integer batches use one per component, with no 40-key default. Lower the bound for stricter drivers, long queries, nested loops or expensive plans. For MySQL temporary tables that cannot be reopened, join the table once to a derived list of positions and match each position with its original predicate. Check type coercion before moving values into a derived table.

A shared child ID must have the same projected data for every owner. An exclusive `backref` cannot name two owners. Conflicting arguments for one repeated owner on a path also fail the read. For the cache and write rules see [loading collections](runtime.md#loading-collections).

### Continue a keyset page

Use non-null columns and a unique final ordering. For example, the [post cursor](../../tests/fixtures/xml/codegen/codegen-pagination-mixed.xml) sorts by `author_id ASC, status DESC, title ASC, id DESC`. To continue, pass the last row's values under the **field names** from the mapping. Here the SQL alias `author` lets you pass the row directly.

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

Leave the outer ordering and bounds to the page. Use `after([])` to start again. Regenerate the pagination classes when upgrading. For three or more fields the generated predicate groups comparisons and may use fewer bindings. The four-field example uses eight distinct placeholders on subsequent pages. Use the SQL and bindings returned together by `apply()`. The numbering of `__page` parameters can change.

### Bound a recursive read

Use `backref` when a child should point to the owner already being assembled. Two paths may call the same query and share an object by ID. The identity map and the collection cache can both supply data that still needs its relations loaded.

The compiler follows joined maps, discriminator cases and eager selects for the chosen SQL and fetch profiles within each mapper. A batch follows `selectBatchId` when present, otherwise `select`. Changing the database client does not end the path. A lazy relation starts a separate read when accessed, subject to the [proxy requirements](#lazy-collections).

Each cycle needs an explicit bound on at least one eager select. An unbounded cycle reports the path and the closing property. For example, [a parent chain](../../tests/fixtures/xml/examples/ancestor-read.xml) can revisit the same map with a different key each time.

```xml
<resultMap id="Node" type="App\Tree\Node">
  <id property="id" column="id"/>
  <association property="parent" select="item" column="parent_id" maxDepth="2"/>
</resultMap>
<select id="item" resultMap="Node">
  SELECT id, parent_id FROM nodes WHERE id = #{id}
</select>
```

With `item(int $id): ?Node`, a row, its parent and its grandparent fit this limit if the grandparent's `parent_id` is `NULL`. A non-null key at the limit raises `RuntimeException` before the next query or cache lookup. This also applies when the database would return no rows. No partial tree is returned.

`maxDepth` is a positive integer for an eager `association` or `collection` with `select`, including batches. It counts traversals of **that declaration on the active path**. Siblings, batch chunks and separate public calls do not consume each other's depth. It does not bound the total rows or queries. Choose a small domain limit and test the deepest valid path. A join-only cycle must be removed from the mapping.

### When a column selects the class

A [discriminator](../ru/reference/inheritance-mapping.md) chooses a concrete class from a column value. Select that column even with `default="base"`. Integer `1` and string `"1"` choose the same case. The string `"01"` stays distinct.

Each case must pair the same ID properties and columns as the base map. The mapper checks the discriminator on every returned row, even when it already holds that key. A conflicting class raises `LogicException` and preserves local edits. Joined and secondary relations declared on a case load only for that subtype. When accessing mapped fields by reflection, the mapper uses the closest declaration, including a private field inherited from a parent.

### Custom collections

With `<collection property="posts" resultMap="Post" columnPrefix="post_" collectionClass="App\Feed\PostList"/>`, make `PostList` autoloadable during full compilation and at runtime. The mapper constructs the class without arguments. Without `collectionClass` the result is an array.

The compiler looks for `merge($items)`, then `add($item)`, then `set($key, $item)`. If none is callable, it uses indexed assignment through `ArrayAccess`. A public `__call()` can handle `merge`. Compilation fails if the selected method is static or cannot take the required number of arguments. The generated mapper skips the writer for empty results. Regenerate the mapper after changing the collection API.

For parameters passed by reference, the mapper isolates each call to the writer or owner setter. When two owners share a batch lookup key, each gets a separate collection. The objects inside can still be shared.

### Lazy collections

A lazy collection uses a separate select and a `collectionClass`. Choose an extensible, concrete, non-readonly class that can be constructed without arguments. Use `ArrayObject`, a subclass, or an instance method `public clear()` with no required arguments to reset a loaded collection. Public methods intercepted by the proxy must be overridable. Full compilation checks these requirements before emitting PHP. The proxy, loader and write methods use one plan. Inspect `proxy`, `loader` and `reload` with [`explain`](cli.md).

A lazy association creates a proxy without running the entity constructor. Compute derived values in a method or load the association eagerly. Mapped properties and the back-reference must support reassignment after rollback. The compiler rejects `readonly` properties in these positions.

## Map a database-generated key

When inserting a graph with `idStrategy="generated"`, leave the ID unset. The first insert must return a scalar key or populate the same result map through `returning="*"` and `assignToParam`. The graph needs that key to save related rows. It rejects an insert that returns no key.

For a direct insert that can skip a row, declare a nullable key result. To assign a key to an argument, use a concrete, non-nullable object parameter. Provide a writable instance property or a getter and setter that can restore the previous value. See [retrieving an inserted key](runtime.md#retrieve-the-inserted-key) for a PostgreSQL example.

## Write one statement per item

Use `bulkParam` on a static XML `insert`, `update` or `delete` to send one command for each item in an array or iterable. A `<foreach>` inside a statement builds a single SQL string. Neither form starts a transaction. In the [complete mapping](../../tests/fixtures/xml/examples/cache-writes.xml) the method accepts `iterable $items`.

```xml
<update id="moveProjects" bulkParam="items">
  UPDATE cache_projects SET user_id = #{items.userId}, name = #{items.name} WHERE id = #{items.id}
</update>
```

For a cached child collection, bind every ID component directly in `WHERE` and every changed owner component directly in `SET`. An expression such as `#{items.userId} + 1` can affect a different list and fails compilation. For `insertBatch` with `bulkParam`, list the columns including the ID and owner key and bind the item fields directly in a single `VALUES` tuple.

For managed child batches the mapper consumes a one-shot input once, checks the collection keys and prepares the active bindings before the first write. Keep IDs and owner keys stable for [single writes](runtime.md#loading-collections) and batches. A getter that changes the transaction or savepoint during binding can abort the batch. Memory use grows with the number of items and bound fields in the chunk. Use `batchChunk` for graph writes and bound the input of a direct call yourself. See [what happens when the second command fails](runtime.md#if-a-batch-stops-partway-through).

## Choose an UPSERT dialect

Set `upsert="pg"` for PostgreSQL and SQLite or `upsert="mysql"` for MySQL and MariaDB on a static `<insert>`. Each statement selects its own conflict syntax. Use profiles for alternate versions of one method. The client checks UPSERT support at runtime.

With `--dialect auto`, the compiler considers only the databases that accept the chosen conflict syntax. For example, SQLite treats `[#{note}]` as a column name, while PostgreSQL binds `idx` in `items[#{idx}]`. The compiler preserves the original text until it can identify the active parameters for each variant. A fixed target such as `--dialect sqlite` produces a single variant and rejects an incompatible directive in the selected profile.

The XML directive needs one outer `INSERT`. List simple unquoted column names separated by commas. Supply at least one column in `upsertConflict`. Repeated names count once, ignoring case. Keep dynamic nodes, `${...}`, `selectKey`, `keyProperty`, `keyFromParam`, SQLite `INSERT OR ...` and hand-written conflict clauses out of this statement. In a mapper that also uses PHP attributes, put the directive on the XML statement.

### Preserve the creator and creation time

Leave the columns configured by `auditCreatedByColumn` and `auditCreatedAtColumn` out of `upsertUpdate`. The mapper supplies the actor and the database's `CURRENT_TIMESTAMP` for a new row. On conflict, the stored creation values must stay intact. For both `pg` and `mysql`, the compiler rejects a list that would overwrite either value, even without tenant scope. For example, `auditCreatedAtColumn="scoped_tags.created_at"` rules out `CREATED_AT` in the list.

To record the edit, configure `auditUpdatedByColumn="updated_by"` and `auditUpdatedAtColumn="updated_at"` and use `upsertUpdate="note,updated_by,updated_at"`. When upgrading, remove the creation columns from existing lists and regenerate the affected mappers. This change cannot restore previously overwritten values.

### Protect a tenant on conflict

Suppose `scoped_tags` has a primary key on `(org_id, id)`. A method `put(int $id, string $note, int $org, int $actor): int` can keep the creator and record the last editor.

```xml
<mapper namespace="App\Tags" tenantColumn="org_id" tenantParam="org"
        auditCreatedByColumn="created_by" auditUpdatedByColumn="updated_by" auditActorParam="actor">
  <insert id="put" upsert="pg" upsertConflict="org_id,id" upsertUpdate="note,updated_by" returning="id">
    INSERT INTO scoped_tags (id, note) VALUES (#{id}, #{note})
  </insert>
</mapper>
```

Pass the tenant authorized by your application. The mapper adds `org_id` and both audit values to each proposed row. On conflict only the columns in `upsertUpdate` take their proposed values. Here two tenants can each write tag 7. Editing tenant 1's tag leaves its `created_by` and tenant 2's row unchanged.

| Directive | Effect of a conflict | Rule with automatic tenant scope |
| --- | --- | --- |
| `pg` with `upsertUpdate` | `ON CONFLICT (...) DO UPDATE` copies the listed columns | Include the tenant column in `upsertConflict` and leave it out of `upsertUpdate`. |
| `pg` with an empty or omitted list | `DO NOTHING` skips the row | A global target is allowed. A skip can disclose that a value exists in another tenant. Use a tenant-specific unique key when existence is private. |
| `mysql` with either form | Any applicable unique index can select the row. An empty list assigns the first conflict column to itself and can fire update triggers. | Compilation fails even for self-assignment. Use a tenant-scoped update and insert with appropriate transaction and retry handling. |

The database must enforce the matching unique key. Use a non-null tenant column, consistent comparisons for tenant IDs and no triggers or SQLite constraint-level `ON CONFLICT REPLACE` rules that can change another row. A collision on an unrelated unique key can fail the statement. The compiler does not inspect the live schema.

For insert policies, provide the column list and one `VALUES` source, optionally with multiple tuples. The compiler rejects an outer `UNION`, `EXCEPT` or `INTERSECT` after `VALUES` because it cannot apply the policy to every source.

With `applyTenantScope="false"` or no tenant policy, supply the tenant yourself. For MySQL and MariaDB, `upsertConflict` cannot select an index. In a shared table include the tenant in **every** applicable unique key, keep it immutable and ensure all matches identify the same row. For SQL you write yourself, including an explicit conflict clause, the application owns the conflict behavior. Adding the tenant to `VALUES` alone does not constrain a custom update.

Use `returning="id"` with `pg` to retrieve the affected key. A skipped row needs a nullable return type. The `mysql` directive rejects implicit `int` and `string` keys because `lastInsertId` cannot reliably identify the affected row. Use `void` or `bool`. A boolean reports whether the driver counted any rows. It cannot distinguish insert, update and self-assignment. See [runtime effects](runtime.md#write-a-mapped-upsert) for managed objects and cached collections.

## Integrate with the compiler

`MappingCompiler::compileFile()`, `compileXml()` and `compileAttributes()` return a sealed `CompiledMapping`. The compiler resolves names, bindings, object construction, SQL variants, relationship loading, writes and cache policy. `StubGenerator` renders those plans. Invalid constructor arguments and conflicting class or method names fail during compilation, before any PHP file is written.

```php
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Sql\SqlDialect;

$compiler = new MappingCompiler();
$mapping = $compiler->compileFile(__DIR__ . '/posts.xml', dialect: SqlDialect::PgSql);
$read = $mapping->select('getPostsByUser');
$arguments = $read->parameterOrder;          // ['user']
$variant = $read->sql->primary;
$bindings = $variant->bindings;             // ['user__id' => 'user.id']
$shape = $read->result->value;              // 'entities'

$output = (new StubGenerator())->generate($mapping);
$phpByPath = $output->all();
$baseDir = __DIR__ . '/var/generated';
$preview = GenerationPublisher::publish($output, $baseDir, dryRun: true);
$written = GenerationPublisher::publish($output, $baseDir)->paths;
```

`generate()` returns [`GeneratedFiles`](../../src/Codegen/Generator/GeneratedFiles.php) in memory. Use `all()` to read the PHP source by relative path. To migrate from `$generator->write($mapping, $baseDir)`, generate once and pass the result to [`GenerationPublisher::publish()`](../../src/Codegen/Output/GenerationPublisher.php). The preview is optional. Both calls check PHP syntax. The returned `paths` include unchanged files.

Use a [trusted local directory and protected parents](cli.md#publishing-to-a-trusted-directory) throughout publication, rollback and cleanup. To remove obsolete classes, pass the complete list of source paths as `managedInputs` to both calls. The preview creates nothing and holds no lock between calls. If `Archetype\Codegen\Output\OutputException` is thrown, inspect its `messages` for every affected path. The files may already be installed if only cleanup failed. These checks run during the build. The generated mapper uses the same direct PHP.

For custom output, replace `writeFiles()` with `$output = new \Archetype\Codegen\Generator\GeneratedFiles()`, call `$output->add($source, $phpByPath)` separately for each source, then publish the set once. Combining the arrays first can hide duplicate paths. Use [`codegen`](cli.md) for merged XML, attributes across multiple inputs and aggregate ordering.

The compiler, database clients and query builder share the lexer and clause rules in `Archetype\Sql`. `SqlDialect::lexerMode()` selects quoting and comment rules. For example, MySQL and MariaDB share a lexer mode, but `Codegen\Dialect\SqlGrammar` selects `FOR SHARE` for MySQL and `LOCK IN SHARE MODE` for MariaDB. A fixed target resolves these choices during compilation without opening a connection. The generated method still checks [the capabilities reported by the client](runtime.md#register-a-client-factory).

| Field | Contents |
|---|---|
| `mapper` | Checked definitions for the selected profiles |
| `dialect` | The fixed target or `null` for automatic selection |
| `symbols` | Generated class names, method names and interfaces |
| `objects` | Constructors, property access and hydration for each map |
| `statements` | One `CompiledSelect` or `CompiledDml` per selected ID in declaration order |
| `criteria` | One `CriteriaPlan` per declaration, including criteria without a selected query |
| `lazy` | Proxy and loader plans shared by all reads of an owner and property |
| `cache` | Query, entity and collection regions and row sources for cached IDs |
| `writes` | The shared `graph` and `operations` for each result map |

Use `$plan = $mapping->objects->results[$mapId]` for a result map. Read `$plan->columns` for ordered aliases, including embedded prefixes, and `$plan->embedded[$property]` for the resolved target and prefix. The target's hydration plan in `$mapping->objects->embedded` specifies when raw nulls produce a null object. For a tracked value, `$plan->paths['price.amount']` carries the source map, the first read, the optional `leaf` read and the terminal `field`. SQL inputs have separate access and conversion rules in `bindings`.

Use `$mapping->statement($id)` for either kind of method. The typed lookups `select($id)` and `dml($id)` also check the operation. Each method has a client, profile, signature, parameter order, `bindings` and `sql`. The interface sets the argument order. SQL variants carry their own active bindings. A key query belongs to `$mapping->dml($id)->sql->selectKey` and has no separate entry in `statements`.

Compiler integrations now receive a `SqlTextNode` or `null` from `MapperIr::getGlobalFilter()`. Use `getSql()` for the normalized template and `getParams()` for its inputs. The linker uses the same node for ordinary reads and [key lookups](#read-the-key-after-an-insert).

For a read, `result` distinguishes one value, a list of values, raw rows, one entity and a list of entities. A `SELECT` with `resultType="array"` and a `mixed` return type returns a list of rows, including an empty list when nothing matches. An `INSERT` with `returning="*"`, no result map and a `?array` return type returns one row or `null`. The write plan also specifies the key source, assignments and cache effects.

For each path in `$read->relations?->selects ?? []`, set `$load = $path->load`. A `DirectSelectPlan` reuses the result for repeated owner keys within that path. A `BatchSelectPlan` records the effective `batchChunk` and, for collections, `positionColumn` or `exactInteger`. A `LazyRelationPlan` supplies the proxy and loader. Resolve a method with `$mapping->select($load->selectId)` or, for a batch, `$mapping->select($load->batchSelectId)`. These IDs can be equal. The path keeps its own prefix when two joins share the same load.

Read `$mapping->criteria[$id]->canPage` to check whether the generated class offers row bounds. Its `pageTypes` list contains the distinct offset page types accepted by `apply()`, in the order of the selected statements. Keyset pages apply separately.

`StatementIr::$sql` holds the template. Read `$statement->insert?->upsert` for the optional `UpsertIr` with `dialect`, `conflictColumns` and `updateColumns`. It replaces the three separate options. `explicitTarget` tells you whether the server uses the named conflict target. `writesOnConflict` includes MySQL self-assignment. For the SQL and active bindings that a SQLite client will receive, use `$variant = $mapping->dml($id)->sql->forDialect(SqlDialect::Sqlite)` and read `$variant->sql` and `$variant->bindings`. The compiler places the conflict clause before an explicit SQL `RETURNING` or a final semicolon. If you use `returning="id"`, omit `RETURNING` from the SQL.

The compiler can also append `RETURNING` to a template such as `INSERT INTO tags (${columns}) VALUES (#{id})` when `columns` is a validated identifier list and no insert policy changes that list.

When the insertion point depends on a dynamic branch, a `raw` substitution or a runtime policy, `$variant->deferred->returning` holds the columns to append after assembling the SQL and applying the insert policies. A second top-level `RETURNING` raises an error before execution. The `upsert` directive still requires static SQL.

For single-table inheritance, `$mapping->objects->discriminators[$baseId]` holds the column, the `useBase` fallback and the resolved maps. Use `cases` for value dispatch and `targets` for one pass per distinct map. For example, if both `dog` and `hound` select `DogMap`, the constructor accepts both values and the mapper emits one snapshot branch for `DogMap`.

In `HydrationPlan`, `constructor === null` means bypassing the constructor and `[]` means calling with no arguments. Check `allocateWithReflection` for the allocation strategy and `bindHydrator` for whether the row hydrator runs in the mapped class scope. The generated `ref…()` accessor and `ResultMapMethods::$ref` are gone. For custom renderers, pass `HydratedProperty::$scalarCast` or `CompiledSelect::$scalarCast` to `GeneratorContext::renderScalarCastExpr()`. Its second argument is now a nullable `Archetype\Codegen\Ir\ScalarType`. A null target leaves the expression unchanged.

For a writable relation, `$mapping->writes->graph->targets($owner, $relation)` returns the declared map and its distinct subtypes. `WriteOperationPlanner` prepares snapshot fields for all maps before planning the first cascade. Read `$mapping->writes->operations[$mapId]->relations` for the ordered steps before and after each owner write. `RelationWritePlanner` schedules reads and checks for all replacement collections before the first `unlinkByOwner` call. An owner-only orphan removal keeps the child target for eviction without loading the collection.

The `insertBefore`, `insertAfter`, `updateBefore`, `updateAfter`, `deleteBefore` and `deleteAfter` lists include `CascadeGuard` checks and the link and detach steps. They replace the separate `links`, `linkUpdates` and `detach` lists. The owner plan exposes `fullUpdateMethod` and `partialUpdateMethod`. A relation-only update has no partial method. For inserts, `$write->insert->insertState` identifies the generated property, the key to capture, when to take the snapshot and which fields to read back after SQL.

Both `unlinkByOwner` and `orphanRemovalByOwner` take only owner arguments. In `WHERE post_id = #{id}`, a scalar `$id` refers to the post even if the child also has an `id`. For an object argument use `#{post.id}`. A link can use `UPDATE` or `DELETE` for `unlinkByOwner`. An owned collection requires `DELETE` for `orphanRemovalByOwner`.

For a batch update, look for an `OwnedBatchWriteStep` in `updateBefore` or `updateAfter`. The step records the statement ID, target, allowed types, chunk size, field mask and state change. With a known mask, `MERGE` advances just the fields written. With an unknown mask the statement still runs and `EVICT` removes the affected instances and snapshots. An owner-only operation can use `EVICT_TYPE` when individual keys are unknown. For direct statements, the L2 contract check returns a `DirectWritePlan` with the sources of the collection keys. Generated code performs these actions without loading the planners.

For a [declared primary key read](runtime.md#declare-a-row-lookup-for-l2), `$mapping->select($id)->lookup` holds the linked method, map, client, profile, projection and parameter bindings. Read `bindings` in canonical ID order and `arguments` in interface order. Check `reuseIdentity` on the select to see whether a public call may skip SQL. An ordinary select has a null `lookup`.

For a cached collection, `StatementAnalyzer` identifies assignment targets, their bindings and the predicates that hold in every supported branch. `CollectionKeyResolver` checks the SQL inputs against the mapped properties, including write aliases. Direct writes and graph writes share this analysis. For a read, `SqlPolicyPlan` combines fixed filters after the compiler assigns parameter names. Read the prepared SQL from `$variant->sql`. A predicate that still needs the assembled query appears in `$variant->deferred?->predicate`.

Both `$mapping->dml($id)->direct->targets` and `$mapping->writes->operations[$mapId]->update->evictions` contain `CrudEvictionPlan` entries. Direct writes list the owner side in `direct->owners`. Inspect `current`, `snapshotFields` and `recovery` for the key inputs. A recovery with `lookup` reads the previous row by ID. Otherwise the recovery uses the previous key bound in `WHERE`. A null `recovery` means the plan has no fallback. `guardFields` lists changes that require a complete snapshot in that case. `unchanged` lists components kept from the previous tuple during a move. `maskFields` records the actual `SET` conditions by key component. The generated methods use these inputs to schedule collection invalidation. Snapshot changes still depend on the outcome of the individual operation.

`CollectionCacheMutationPlanner::planWriteGraphEmission()` takes statements in execution order. `planSingleRelation()` resolves a single relation mutation from the owner, the member or a lookup by ID. A batch move can require both the old and the new sets of keys.

### Check and extend a partial mapping

Use `MapperXmlParser::parseDraft()` or `AttributeParser::parseDraft()` to start a `MapperDraft`. If `collectInto()` rejects an attribute group, the draft keeps its original interface and statements. In this example XML supplies `byId`. A schema tool can inspect the input before the attribute supplies `countAll`.

```php
namespace App;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Select;

interface OrderQueries
{
    public function byId(int $id): array;

    #[Select(sql: 'SELECT COUNT(*) FROM orders', resultType: 'int')]
    public function countAll(): int;
}

$xml = <<<'XML'
<mapper namespace="App\Orders">
  <select id="byId" resultType="array">SELECT id FROM orders WHERE id = #{id}</select>
</mapper>
XML;

$compiler = new MappingCompiler();
$draft = (new MapperXmlParser())->parseDraft($xml, OrderQueries::class);
$view = $compiler->validateDraft($draft);
$schema = $draft->schema;
(new AttributeParser())->collectInto($draft, OrderQueries::class);
$mapping = $compiler->compileDraft($draft);
```

`collectInto()` reads `#[Mapper]` on the interface and falls back to the `default` client when the attribute is absent. If you previously passed a client name as the third argument, omit it to use the declaration. If your loader already has the definition, pass the `Archetype\Mapping\Mapper` object as the third argument. The parser then validates and uses that object without reading the attribute again.

`validateDraft()` resolves references and checks the selected statements on an independent, sealed `MapperIr`. It allows interface methods without statements, but all references from the selected statements must resolve. The draft stays open even when a check fails. You can add definitions and check again. The earlier `$view` still contains only `byId`. The same read-only contract applies to the results of `validateFile()`, `validateXml()` and `validateAttributes()`.

Import `Archetype\Sql\SqlDialect` and pass the same `dialect` to partial validation and compilation. For example, `$compiler->validateFile($path, dialect: SqlDialect::MySql)` and `$compiler->compileFile($path, dialect: SqlDialect::MySql)` both accept MySQL session variables. The same option is available on `validateXml()` and `validateAttributes()`. Omitting it selects `auto`.

`compileDraft()` consumes the draft, including on a linking, validation or planning error. It requires a statement for every interface method and builds the plans used by `StubGenerator`. Start a fresh draft to retry or change the profile or dialect. Catch `Archetype\Codegen\MappingException` to inspect the statement or definition and the available source coordinates.

### Migrate compiler extensions

XML and attributes share `StatementBuilder`. It constructs a complete `StatementIr` for each variant. For direct construction use `select: new SelectOptionsIr(...)`, `insert: new InsertOptionsIr(...)` or `update: new UpdateOptionsIr(...)`. The `write` argument takes `WriteOptionsIr` for options shared by inserts, updates and deletes. An insert can have a `resultMap` only with `returning="*"`.

| Previous API | Current API |
|---|---|
| `$statement->setProfile('pg')` | Set `profile: 'pg'` when declaring a variant. Select it with `$parser->parseDraft($xml, profile: 'pg')`. |
| `$statement->getSql()` | `$statement->sql` |
| `$statement->getParamNames()` | `$statement->inputs->params` for bound paths in SQL order. Use `$statement->getParamOrder()` for method arguments. |
| `$statement->getSelectKey()?->getKeyParam()` | `$statement->insert?->selectKey?->keyParam` |
| `$statement->getWriteParam()` | `$statement->write?->writeParam` |
| `$statement->isOptimisticLock()` | `$statement->update?->optimisticLock ?? false` |
| `StatementIr::LOCK_*`, `StatementIr::RESULT_CACHE_MODE_*` | The same constant names on `SelectOptionsIr` |

These changes affect compiler extensions. Existing XML, attributes and generated PHP need no changes for this refactor.

### Customize the generated PHP

[`PhpClassWriter`](../../src/Codegen/Generator/PhpClassWriter.php) owns the file and class declaration. [`CollectionCacheRenderer`](../../src/Codegen/Generator/Renderer/CollectionCacheRenderer.php) emits the collection methods for a compiled read plan. Configure them on a generator instance. For example, given the `$mapping` above, add a header to mappers and a comment before the collection cache methods.

```php
use Archetype\Codegen\Generator\PhpClassWriter;
use Archetype\Codegen\Generator\Renderer\CollectionCacheRenderer;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Planning\CollectionCacheReadPlan;

$classes = new class extends PhpClassWriter {
    protected function header(string $namespace, string $name): string
    {
        $base = parent::header($namespace, $name);
        return str_ends_with($name, 'Mapper') ? $base . "\n// Generated mapper" : $base;
    }
};
$collections = new class extends CollectionCacheRenderer {
    public function render(CollectionCacheReadPlan $plan): string
    {
        return "    // Collection cache\n" . parent::render($plan);
    }
};

$generator = new StubGenerator(classes: $classes, collections: $collections);
$files = $generator->generate($mapping)->all();
```

`Archetype\Tool\CodegenTool` accepts the same `classes` and `collections` arguments. This replaces file-based template overrides. `AggregateOrderPlan` combines all compiled inputs before the shared writer renders `AggregateOrder`. During a preview or publication the publisher parses every generated PHP file with `PhpToken::tokenize(..., TOKEN_PARSE)`. An invalid custom fragment leaves the previous files and managed manifest intact.

`GeneratedFiles::add()` checks every path in the group before changing the set. You can correct a collision and retry, or clone the set to build an independent variant. Managed output accepts only PHP files, with case-insensitive extensions, at preview and publication time.

## Check a change

Use the [XML schema](../../resources/xsd/mapper-v1.xsd) for editor completion. It checks local syntax, including write modes, property access, duplicate fields and relation options. `maxDepth`, `batchChunk` and `cacheTtl` take positive decimal integers up to `PHP_INT_MAX`. The schema uses the 64-bit upper bound.

The PHP compiler validates mappings independently. It checks combinations such as `lazy` with `maxDepth` or `converter` with `cast` and resolves references across files, PHP interfaces and selected profiles. After changing a statement, a column alias or a PHP signature, [check the mapping and regenerate](cli.md). Deploy the generated classes with the application. If the database schema also changes, review and apply the migration separately.
