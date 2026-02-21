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
8. [Практический пример](#-практический-пример)
9. [Подводные камни](#-подводные-камни)

---

## 🎯 Зачем нужен динамический SQL

Статический SQL быстро становится неудобным, когда у запроса есть:

- опциональные фильтры;
- ветвление по приоритету условий;
- `IN (...)` для массивов;
- динамический `ORDER BY`.

В Archetype это решается XML-узлами `if/choose/where/set/trim/foreach/bind`.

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

---

## 🔗 См. также

- [Динамический SQL (справочник)](../reference/dynamic-sql-reference.md)
- [XML-маппинг](../reference/xml-mapping.md)
- [Главная](../index.md)
