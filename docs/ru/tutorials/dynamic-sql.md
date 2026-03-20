# 🔀 Динамический SQL

Пошаговый туториал: как собирать SQL из условий, ветвлений, циклов и безопасной текстовой подстановки.

---

## 📋 Содержание

1. [Зачем нужен динамический SQL](#-зачем-нужен-динамический-sql)
2. [`if` - условные блоки](#-if---условные-блоки)
3. [`choose/when/otherwise` - ветвление](#-choosewhenotherwise---ветвление)
4. [`where`, `set`, `trim`](#-where-set-trim)
5. [`foreach` и пустые коллекции](#-foreach-и-пустые-коллекции)
6. [`bind` - локальные переменные](#-bind---локальные-переменные)
7. [Text substitution](#-text-substitution)
8. [`sql` fragments и `include`](#-sql-fragments-и-include)
9. [Практический пример](#-практический-пример)
10. [Подводные камни](#-подводные-камни)

---

## 🎯 Зачем нужен динамический SQL

Статический SQL быстро становится неудобным, когда у запроса есть:

- опциональные фильтры;
- ветвление по приоритету условий;
- `IN (...)` для массивов;
- динамический `ORDER BY`.

В Archetype это решается XML-узлами `if/choose/where/set/trim/foreach/bind`.

### Пример из жизни

Есть страница “Список пользователей”:

- часть фильтров опциональная (email, статус, период)
- есть фильтр `IN (...)` по списку статусов
- нужна сортировка, но только по разрешённым колонкам

Динамический SQL позволяет собрать один statement, который остаётся читаемым и безопасным (все значения идут в bind), и при этом не превращается в “конструктор строк” в PHP-коде.

---

## 🔀 `if` - условные блоки

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, name, status
  FROM users
  <where>
    <if test="name != null and name != ''">
      AND name LIKE #{name}
    </if>
    <if test="status != null">
      AND status = #{status}
    </if>
  </where>
</select>
```

`<if>` добавляет SQL-фрагмент только если `test` выражение истинно.

---

## 🔄 `choose/when/otherwise` - ветвление

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, email, status
  FROM users
  <where>
    <choose>
      <when test="id != null">
        AND id = #{id}
      </when>
      <when test="email != null">
        AND email = #{email}
      </when>
      <otherwise>
        AND status = 'active'
      </otherwise>
    </choose>
  </where>
</select>
```

Работает как `switch`: используется первый подходящий `<when>`, иначе `<otherwise>`.

---

## 📎 `where`, `set`, `trim`

### `where`

Добавляет `WHERE` только если внутри остался SQL, и убирает ведущие `AND/OR`.

```xml
<where>
  <if test="status != null">AND status = #{status}</if>
  <if test="role != null">AND role = #{role}</if>
</where>
```

### `set`

Добавляет `SET` и убирает лишние запятые по краям.

```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="name != null">name = #{name},</if>
    <if test="email != null">email = #{email},</if>
  </set>
  WHERE id = #{id}
</update>
```

### `trim`

Универсальный вариант для сборки префиксов/суффиксов.

```xml
<trim prefix="WHERE" prefixOverrides="AND|OR">
  <if test="status != null">AND status = #{status}</if>
  <if test="role != null">AND role = #{role}</if>
</trim>
```

---

## 🔁 `foreach` и пустые коллекции

Типичный `IN`-запрос:

```xml
<select id="findByIds" resultMap="UserMap">
  SELECT id, name
  FROM users
  WHERE id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</select>
```

### `empty` для пустой коллекции

```xml
<select id="findByStatuses" resultMap="UserMap">
  SELECT id, name, status
  FROM users
  WHERE status IN
  <foreach collection="statuses" item="status"
           open="(" close=")" separator="," empty="null">
    #{status}
  </foreach>
</select>
```

Режимы `empty`:

- `skip` (по умолчанию): ничего не добавлять;
- `error`: бросить исключение;
- `null`: вставить `NULL` (с учётом `open/close`);
- любой другой текст: вставить как SQL-фрагмент.

Практика:

- для фильтра `IN (...)` чаще всего лучше `empty="error"` (явно запретить пустой список) или `empty="null"` (получится “ничего не найдено”);
- `empty="skip"` для `IN` обычно приводит к невалидному SQL (`WHERE x IN`).

---

## 📌 `bind` - локальные переменные

`<bind>` вычисляет выражение и сохраняет его в локальную переменную.

```xml
<select id="findByName" resultMap="UserMap">
  <bind name="pattern" value="'%' + upper(trim(name)) + '%'"/>
  SELECT id, name
  FROM users
  WHERE UPPER(name) LIKE #{pattern}
</select>
```

Поддерживается:

- конкатенация `+` и `.`;
- литералы (`'text'`, число, `null`, `true`, `false`);
- параметры и property-path (`user.name`);
- функции `trim(...)` и `upper(...)`.

---

## 💲 Text substitution

`${...}` работает только когда включён `textSubstitution` (`identifier` или `raw`) у `<mapper>` или конкретного statement.

```xml
<select id="listUsers" resultMap="UserMap" textSubstitution="identifier">
  SELECT id, name, created_at
  FROM users
  ORDER BY ${orderBy}
</select>
```

```php
use Archetype\Codegen\Runtime\SqlHelper;

$orderBy = SqlHelper::orderBy(['created_at DESC', 'id']);
$users = $repo->listUsers(orderBy: $orderBy);
```

Для `identifier` подстановка валидируется как список SQL-идентификаторов/выражений.

### Безопасная схема для внешнего ввода

Если `orderBy` приходит извне (query params, JSON), не передавайте его “как строку”.
Вместо этого сделайте allowlist:

```php
use Archetype\Codegen\Runtime\SqlHelper;

$orderBy = SqlHelper::identifierFromAllowlist(
    $sortKey, // например: "createdAtDesc"
    [
        'createdAtDesc' => 'created_at DESC',
        'idAsc' => 'id ASC',
    ],
    context: 'orderBy'
);
```

Так вы получаете гибкость `${...}`, но не открываете SQL-инъекции.

---

## 🧩 `sql` fragments и `include`

Если один и тот же кусок SQL нужен в нескольких statements, вынесите его в `<sql id="...">` и подключайте через `<include refid="..."/>`.

```xml
<sql id="UserBase">
  FROM users u
  <where>
    <if test="status != null">
      AND u.status = #{status}
    </if>
  </where>
</sql>

<select id="findUsers" resultMap="UserMap">
  SELECT u.id, u.email
  <include refid="UserBase"/>
</select>
```

Parser:

- разворачивает `<include>` в месте подключения;
- детектит циклы (`A -> B -> A`) и выбрасывает ошибку.

---

## 🧪 Практический пример

### XML

```xml
<select id="searchUsers" resultMap="UserMap">
  <bind name="namePattern" value="'%' + upper(trim(name)) + '%'"/>
  SELECT id, name, email, status, created_at
  FROM users
  <where>
    <if test="name != null and name != ''">
      AND UPPER(name) LIKE #{namePattern}
    </if>
    <if test="statuses != null">
      AND status IN
      <foreach collection="statuses" item="status"
               open="(" close=")" separator="," empty="null">
        #{status}
      </foreach>
    </if>
    <if test="createdAfter != null">
      AND created_at >= #{createdAfter}
    </if>
  </where>
  <choose>
    <when test="sortBy == 'name'">ORDER BY name ASC</when>
    <when test="sortBy == 'created_at'">ORDER BY created_at DESC</when>
    <otherwise>ORDER BY id ASC</otherwise>
  </choose>
</select>
```

### Интерфейс

```php
interface UserRepository
{
    /** @return User[] */
    public function searchUsers(
        ?string $name = null,
        ?array $statuses = null,
        ?string $createdAfter = null,
        string $sortBy = 'id',
    ): array;
}
```

### Использование

```php
$users = $repo->searchUsers(
    name: 'alice',
    statuses: ['active', 'pending'],
    sortBy: 'created_at',
);
```

---

## ⚠️ Подводные камни

- В `test` используйте `==` для сравнения, `=` невалиден.
- `${...}` запрещён без `textSubstitution`.
- В `bind` доступны только `trim(...)` и `upper(...)`.
- Для `IN (...)` при пустых массивах задавайте `empty`, иначе легко получить некорректный SQL.
- В `test` можно использовать dotted path (`user.profile.id`), но если промежуточное значение `null`, выражение может упасть. Обычно решается проверками вида `user.profile != null and user.profile.id != null`.
- Значение `${...}` не может быть `null`.

---

## 🔗 См. также

- [Динамический SQL (справочник)](../reference/dynamic-sql-reference.md)
- [XML-маппинг](../reference/xml-mapping.md)
- [Главная](../index.md)
