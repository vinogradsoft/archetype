# ⚡ Динамический SQL — полный справочник

Условные конструкции, циклы, текстовая подстановка и локальные переменные в SQL-операторах.

---

## 📋 Содержание

1. [if](#-if)
2. [choose / when / otherwise](#-choose--when--otherwise)
3. [where](#-where)
4. [set](#-set)
5. [trim](#-trim)
6. [foreach](#-foreach)
7. [bind](#-bind)
8. [textSubstitution ${}](#-textsubstitution-)
9. [include / sql fragments](#-include--sql-fragments)
10. [Синтаксис test](#-синтаксис-test)

---

## 🔀 if

Условное включение фрагмента SQL:

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, email, name FROM users
  <where>
    <if test="email != null">
      AND email = #{email}
    </if>
    <if test="name != null and name != ''">
      AND name LIKE #{name}
    </if>
  </where>
</select>
```

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `test` | ✅ | Логическое выражение |

Если `test` = `true`, содержимое включается в SQL. Иначе — пропускается.

---

## 🔄 choose / when / otherwise

Аналог `switch/case` — выбирается первый подходящий `<when>`:

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, email, name FROM users
  <where>
    <choose>
      <when test="id != null">
        AND id = #{id}
      </when>
      <when test="email != null">
        AND email = #{email}
      </when>
      <otherwise>
        AND active = true
      </otherwise>
    </choose>
  </where>
</select>
```

**Правила:**
- Минимум один `<when>` обязателен
- Максимум один `<otherwise>` (опционально)
- Выбирается первый `<when>` с `test` = `true`
- Если ни один `<when>` не подошёл — используется `<otherwise>`

---

## 🔍 where

Добавляет `WHERE` только если тело не пустое, убирает ведущие `AND`/`OR`:

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, email, name FROM users
  <where>
    <if test="email != null">
      AND email = #{email}
    </if>
    <if test="status != null">
      AND status = #{status}
    </if>
  </where>
</select>
```

**Поведение:**
- Если оба `<if>` = `false` → `WHERE` не добавляется
- Если один `<if>` = `true` → `WHERE email = ?` (ведущий `AND` убран)
- Если оба = `true` → `WHERE email = ? AND status = ?`

---

## ✏️ set

Добавляет `SET` только если тело не пустое, убирает ведущие и хвостовые запятые:

```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="email != null">
      email = #{email},
    </if>
    <if test="name != null">
      name = #{name},
    </if>
  </set>
  WHERE id = #{id}
</update>
```

**Поведение:**
- Если оба `<if>` = `false` → `SET` не добавляется (SQL будет некорректным — это ваша ответственность)
- Хвостовая запятая после последнего поля убирается автоматически

---

## ✂️ trim

Универсальная обёртка с удалением префиксов/суффиксов:

```xml
<trim prefix="WHERE" prefixOverrides="AND|OR">
  <if test="email != null">AND email = #{email}</if>
  <if test="name != null">AND name = #{name}</if>
</trim>
```

| Атрибут | Описание |
|---------|----------|
| `prefix` | Добавляется перед телом (если тело не пустое) |
| `suffix` | Добавляется после тела (если тело не пустое) |
| `prefixOverrides` | Строки для удаления слева (через `|`, регистронезависимо) |
| `suffixOverrides` | Строки для удаления справа (через `|`, регистронезависимо) |

**Порядок:** сначала overrides, потом добавление prefix/suffix.

> 💡 `<where>` эквивалентен `<trim prefix="WHERE" prefixOverrides="AND|OR">`.
> `<set>` эквивалентен `<trim prefix="SET" suffixOverrides=",">`.

---

## 🔁 foreach

Разворачивает коллекцию в SQL (типичное применение — `IN (...)`):

```xml
<select id="getUsersByIds" resultMap="UserMap">
  SELECT id, email, name FROM users
  WHERE id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</select>
```

### Атрибуты

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `collection` | ✅ | Имя параметра-коллекции (`array`/`iterable`) |
| `item` | | Имя элемента (по умолчанию `item`) |
| `index` | | Имя индекса |
| `key` / `value` | | Алиасы для `index` / `item` |
| `open` | | Открывающая строка |
| `close` | | Закрывающая строка |
| `separator` | | Разделитель между элементами |
| `empty` | | Поведение при пустой коллекции |

Ограничения:

- `index` и `key` нельзя задавать одновременно;
- `item` и `value` нельзя задавать одновременно;
- в `open/close/separator` нельзя использовать `#{...}` и `${...}`.

### Плейсхолдеры внутри foreach

```xml
<!-- Простой элемент -->
<foreach collection="ids" item="id">#{id}</foreach>

<!-- Свойства элемента-объекта -->
<foreach collection="users" item="user">
  (#{user.email}, #{user.name})
</foreach>

<!-- С индексом -->
<foreach collection="items" item="val" index="idx">
  #{idx}: #{val}
</foreach>
```

### empty — поведение при пустой коллекции

| Значение | Описание |
|----------|----------|
| `skip` | Ничего не добавляет (по умолчанию) |
| `error` | Выбрасывает исключение |
| `null` | Вставляет `NULL` (с учётом open/close) |
| Любой текст | Вставляется как SQL-фрагмент (без open/close). Внутри можно использовать `#{...}` (и `${...}` если разрешено textSubstitution) |

Если включён `ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=1`, в `empty="..."` запрещён `${...}` (используйте `#{...}`).

```xml
<!-- fallback при пустом списке -->
<foreach collection="ids" item="id"
         open="(" close=")" separator=","
         empty="(#{fallbackId})">
  #{id}
</foreach>
```

### Batch INSERT

```xml
<insert id="insertUsers">
  INSERT INTO users (email, name) VALUES
  <foreach collection="users" item="user" separator=",">
    (#{user.email}, #{user.name})
  </foreach>
</insert>
```

---

## 📌 bind

Создаёт локальную переменную для использования в `#{...}`:

```xml
<select id="findUsers" resultMap="UserMap">
  <bind name="pattern" value="'%' + upper(username) + '%'"/>
  SELECT id, email, name FROM users
  WHERE UPPER(name) LIKE #{pattern}
</select>
```

### Атрибуты

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `name` | ✅ | Имя переменной (лучше не пересекать с параметрами метода) |
| `value` | ✅ | Выражение |

### Синтаксис value

- **Конкатенация:** `+` или `.`
- **Литералы:** `'строка'`, числа, `null`, `true`, `false`
- **Идентификаторы:** параметры метода, `param.prop`, `prop`, ранее объявленные bind
- **Функции:** `trim(...)`, `upper(...)`

```xml
<bind name="base" value="trim(username)"/>
<bind name="lower" value="upper(base)"/>
<bind name="pattern" value="'%' + lower + '%'"/>
```

> ⚠️ bind должен быть объявлен до первого использования.

---

## 💲 textSubstitution `${}`

Подстановка текста в SQL **до выполнения** (не bind). Включается через атрибут
`textSubstitution` у `<mapper>` или конкретного оператора.

### Режимы

| Режим | Описание |
|-------|----------|
| `none` | Запрещено (по умолчанию) |
| `identifier` | Только безопасные идентификаторы и выражения |
| `raw` | Подставляет как есть (используйте с осторожностью) |

### Безопасность

- `${...}` это подстановка текста, а не bind-параметр. Если вы подставите туда пользовательский ввод, вы получите SQL-инъекцию.
- Для внешнего ввода используйте только `identifier` и прокидывайте значения через allowlist (например, `SqlHelper::identifierFromAllowlist(...)` / `SqlHelper::identifierListFromAllowlist(...)`), а не “как пришло”.
- Если `${...}` встречается в SQL, но `textSubstitution` не включён (или `none`) — парсер выбросит ошибку.

Runtime-правила подстановки:

- Значение `${...}` не может быть `null`.
- Можно передать массив: элементы будут отформатированы по тем же правилам и склеены через `, `.
- Объекты должны быть stringable (`__toString()`).
- Если объект реализует `BindableQuery`, его bind-параметры автоматически merge-атся в `$bind` итогового запроса. См. [BindableQuery и Query Builder](bindable-query.md).

### Пример identifier

```xml
<select id="findUsers" resultMap="UserMap" textSubstitution="identifier">
  SELECT * FROM users ORDER BY ${orderBy}
</select>
```

```php
// Допустимые значения для identifier:
$mapper->findUsers(orderBy: 'created_at DESC');
$mapper->findUsers(orderBy: 'email ASC, id');
$mapper->findUsers(orderBy: 'lower(name)');
```

### SqlHelper — безопасные хелперы

```php
use Archetype\Codegen\Runtime\SqlHelper;

$orderBy = SqlHelper::orderBy(['created_at DESC', 'id']);
$cols = SqlHelper::selectList(['id', 'email', 'name']);
```

Эти функции валидируют идентификаторы по тем же правилам, что и режим `identifier`.

### Область действия

- Значение у оператора перекрывает значение `<mapper>`
- Применяется к SQL внутри `<selectKey>` и `empty` у `<foreach>`
- `${}` запрещён в `test` выражениях

---

## 🧩 include / sql fragments

Фрагменты можно выносить в `<sql id="...">` и подключать через `<include refid="..."/>`.

```xml
<sql id="UserBase">
  FROM users u
  <where>
    <if test="tenantId != null">
      AND u.tenant_id = #{tenantId}
    </if>
  </where>
</sql>

<select id="findUsers" resultMap="UserMap">
  SELECT u.id, u.email
  <include refid="UserBase"/>
</select>
```

Правила:

- `<include>` разворачивает фрагмент в месте подключения.
- Parser детектит циклы include (например, `A -> B -> A`) и бросает ошибку.
- Внутри `<sql>` используйте те же динамические теги, что и в statements (`if/choose/where/set/trim/foreach/bind`) и `<include>`.

---

## 📐 Синтаксис test

Используется в `<if test="...">` и `<when test="...">`.

### Идентификаторы

- Имена параметров метода: `email`, `status`
- Свойства объекта: `user.email`, `user.status`
- Краткая форма при одном объектном параметре: `email` = `user.email`
- Переменные `<bind>`: `pattern`
- Специальные: `fields.name` (для partial-update)

### Литералы

| Литерал | Пример |
|---------|--------|
| `null` | `test="email != null"` |
| `true` / `false` | `test="active == true"` |
| Числа | `test="count > 0"` |
| Строки | `test="status == 'active'"` |

### Операторы

| Оператор | Описание |
|----------|----------|
| `==`, `!=` | Равенство / неравенство |
| `>`, `>=`, `<`, `<=` | Сравнение |
| `and` | Логическое И |
| `or` | Логическое ИЛИ |
| `!` | Отрицание |
| `(`, `)` | Группировка |

### Примеры

```xml
<if test="email != null and email != ''">
<if test="status == 'active' or status == 'pending'">
<if test="!(deleted == true)">
<if test="count > 0 and count <= 100">
<if test="fields.email">  <!-- partial-update -->
```

### Ограничения test

- Нет функций: `length(name) > 0` запрещён
- Нет `${}` внутри test
- Ключевое слово `not` не поддерживается, для отрицания применяйте `!`
- Пустая строка: используйте `''` (две одинарные кавычки)

> 💡 Dotted path (`user.profile.id`) поддерживается и превращается в PHP-доступ `->`.
> Учитывайте, что если промежуточное значение `null`, выражение может упасть. Обычно это решается проверками вида
> `user.profile != null and user.profile.id != null`.

---

## 🔗 См. также

- [XML-маппинг (основы)](xml-mapping.md) — введение
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md) — все атрибуты
- [BindableQuery и Query Builder](bindable-query.md) — fluent builder с автоматическим bind merge через `${...}`
- [Безопасность](security.md) — textSubstitution и защита от инъекций
- [Главная](../index.md) — навигация
