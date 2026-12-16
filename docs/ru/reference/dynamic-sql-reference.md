# Динамический SQL — полный справочник

Условные конструкции, циклы, текстовая подстановка и локальные переменные в SQL-операторах.

При сборке SQL последовательность пробелов, табуляций и переносов строк
между словами сворачивается в один пробел. Внутри одинарных, двойных
и обратных кавычек пробелы сохраняются. Например, `SELECT   'a  b'`
превращается в `SELECT 'a  b'`. Правило общее для статического SQL из XML
и атрибутов и для динамических фрагментов. На стыке фрагментов указывайте
нужные пробелы явно. Сборщик не вставляет разделители между словами.
При прямом чтении XML и после `xml:merge` текст между соседними `<if>` или `<include>`
сохраняется. Если первое условие заканчивается на `#{id}`, а второе начинается с `AND`,
между ними нужен пробел. Внутри SQL-строки два пробела между включениями так и останутся двумя.

Записывайте `#{name}` и `${name}` вне кавычек. В строковых литералах, именах в кавычках, комментариях и строках PostgreSQL вида `$tag$...$tag$` похожий текст сохраняется как часть SQL. Допустимы имена и пути из двух частей, например `#{user.id}`. Пустые, незакрытые и некорректные плейсхолдеры вызывают ошибку при разборе.

Если к запросу добавляются фильтры, сортировка, пагинация или блокировка, задайте один SQL-оператор. Завершающая точка с запятой перед комментарием не отделяет добавленное условие от запроса. Точки с запятой в литералах и комментариях сохраняются.

Обычные комментарии по краям фрагмента не мешают `where` убрать начальный `AND` или `OR`, `set` убрать запятую, а `trim` применить правила удаления. Если после вычисления условий остался только такой комментарий, блок пропускается. Исполняемые комментарии MySQL и MariaDB учитываются как часть выражения.

## if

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
| `test` | Да | Логическое выражение |

Если `test` = `true`, содержимое включается в SQL. Иначе — пропускается.

## choose / when / otherwise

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

## where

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

## set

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

Если оба условия ложны, обычный `<set>` пропускается. В этом примере до
вызова метода нужно проверить, что передано хотя бы одно значение.
Запятая после последнего выбранного поля убирается автоматически.

### Маска полей для частичного обновления

Если метод принимает `array $fields`, перечислите допустимые поля
отдельными условиями внутри `<set>`.

```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
    <if test="fields.name">name = #{user.name},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

При прямом вызове `updateUser($user, $fields)` важен сам ключ.
Например, `['name' => false]` и
`['name' => null]` выбирают `name`. Значение для записи берётся из
`$user->name`. Порядок присваиваний задаёт XML. Лишние ключи пропускаются.
Если ни одно поле не выбрано, сгенерированный метод выбрасывает
`InvalidArgumentException` до отправки SQL.

В [UnitOfWork](unit-of-work.md) передавайте имена полей списком,
например `$uow->markDirty($user, ['name'])`. Для ассоциативного массива
`markDirty` пропускает значения `false`, а `null` отклоняет. Неизвестные
поля проверяются по списку разрешённых полей маппера. При автоматическом
отслеживании изменений `UnitOfWork` пропускает объекты без изменений.

Это правило действует для `<set>` из одних прямых проверок `fields.имя`
с текстом SQL и параметрами `#{...}`, вне `<foreach>` и без текстовой
подстановки. Скобки вокруг ссылки допустимы. Если внутри есть сравнение,
логическое выражение или вложенный динамический узел, работают обычные
условия по значениям. Например, `fields.title and fields.active` требует
двух истинных значений.

Для частичного обновления, указанного в `resultMap update="..."`,
используйте один такой `<set>`, текст SQL и при необходимости `<where>`.
Генератор сверяет ключи с `writeMap` или `resultMap`. Неизвестный ключ
или условие, при котором нельзя определить записанные поля, завершает
генерацию ошибкой. Так значение пропущенного поля не попадёт в снимок
как сохранённое. Для более сложных условий используйте отдельный метод SQL
вне графа записи. Для `markDirty` доступны только поля с присваиванием.
При [оптимистической блокировке](optimistic-locking.md) добавьте
ветку для указанного в `versionProperty` поля версии.

После обновления генератора пересоберите мапперы командой `vendor/bin/archetype codegen`
с параметрами своего проекта.

## trim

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

> `<where>` эквивалентен `<trim prefix="WHERE" prefixOverrides="AND|OR">`.
> `<set>` эквивалентен `<trim prefix="SET" suffixOverrides=",">`.

## foreach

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
| `collection` | Да | Имя параметра-коллекции (`array`/`iterable`) |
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

`item` и `index` должны иметь разные имена. Они видны в теле цикла и во вложенных блоках. Вложенный цикл может использовать значение внешнего элемента. Каждый проход получает собственные параметры SQL, даже если коллекции имеют одинаковые индексы. Выражение `empty` видит переменные внешнего блока.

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

У каждой итерации свои параметры. Например, `#{scope.bucket}` из аргумента метода и `#{scope__bucket}` из одноимённой локальной переменной остаются разными значениями, даже в одной строке SQL.

### empty — поведение при пустой коллекции

Если после вычисления условий в итерации остались только пробелы и обычные комментарии, она пропускается вместе с разделителем. Правило `empty` срабатывает, когда ни одна итерация не дала SQL.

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

Если в маппере настроены колонки арендатора или аудита, они заполняются для каждой строки `VALUES`.

```xml
<insert id="insertUsers">
  INSERT INTO users (email, name) VALUES
  <foreach collection="users" item="user" separator=",">
    (#{user.email}, #{user.name})
  </foreach>
</insert>
```

## bind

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
| `name` | Да | Имя переменной (лучше не пересекать с параметрами метода) |
| `value` | Да | Выражение |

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

> **Важно.** Объявляйте `<bind>` до первого обращения. Его значение доступно следующим узлам того же блока, включая условия `<if>` и `<when>`, и их вложенным блокам. Локальная переменная из ветви или цикла недоступна снаружи. Имя должно быть уникальным в запросе и не должно совпадать с именем аргумента метода.

## textSubstitution `${}`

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
- В режиме `raw` подзапрос `BindableQuery` передаёт значения через именованные параметры. Генератор разделяет параметры разных подзапросов и итераций. См. [BindableQuery и Query Builder](bindable-query.md).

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

## include / sql fragments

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

## Синтаксис test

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

### Примеры условий

В атрибуте XML знак `<` записывается как `&lt;`. Для составного условия используйте `and` и `or`.

```xml
<where>
  <if test="email != null and email != ''">AND email = #{email}</if>
  <if test="status == 'active' or status == 'pending'">AND status = #{status}</if>
  <if test="!(deleted == true)">AND deleted_at IS NULL</if>
  <if test="count > 0 and count &lt;= 100">AND item_count = #{count}</if>
</where>
```

Для [частичного обновления](../cookbook/partial-updates.md) используйте условие по маске полей.

```xml
<set>
  <if test="fields.email">email = #{user.email},</if>
</set>
```

### Ограничения test

- Нет функций: `length(name) > 0` запрещён
- Нет `${}` внутри test
- Ключевое слово `not` не поддерживается, для отрицания применяйте `!`
- Пустая строка: используйте `''` (две одинарные кавычки)

> Dotted path (`user.profile.id`) поддерживается и превращается в PHP-доступ `->`.
> Учитывайте, что если промежуточное значение `null`, выражение может упасть. Обычно это решается проверками вида
> `user.profile != null and user.profile.id != null`.

## См. также

- [XML-маппинг (основы)](xml-mapping.md) — введение
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md) — все атрибуты
- [BindableQuery и Query Builder](bindable-query.md) — fluent builder с автоматическим bind merge через `${...}`
- [Безопасность](security.md) — textSubstitution и защита от инъекций
- [Главная](../index.md) — навигация
