# XML-маппинг (основы)

Декларативное описание SQL-запросов и маппинга данных на PHP-сущности.

> Для простых CRUD-запросов также доступен [маппинг через PHP-атрибуты](attribute-mapping.md) — без XML.

## Структура XML-маппера

Каждый маппер — это XML-файл с корневым элементом `<mapper>`:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\User" interface="App\User\Repository" name="User">

  <!-- Маппинг полей -->
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id" cast="int"/>
    <result property="name" column="name"/>
  </resultMap>

  <!-- SQL-операции -->
  <select id="getUser" resultMap="UserMap">
    SELECT id, name FROM users WHERE id = #{id}
  </select>

  <insert id="insertUser">
    INSERT INTO users (name) VALUES (#{name})
  </insert>

</mapper>
```

### Атрибуты `<mapper>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `namespace` | Да | PHP namespace для сгенерированных классов |
| `interface` | | FQCN интерфейса, реализацию которого сгенерирует Archetype |
| `name` | | Префикс имён классов (по умолчанию — последний сегмент namespace) |
| `classPrefix` | | Алиас для `name` |
| `readAccess` | | Стратегия чтения свойств: `getter`, `reflection`, `mixed` |
| `writeAccess` | | Стратегия записи полей: `setter`, `reflection`, `mixed` |
| `assign` | | Стратегия присваивания связей/ключей: `setter`, `reflection` |
| `constructor` | | Стратегия создания объекта: `auto`, `explicit`, `none` |
| `textSubstitution` | | Режим подстановки `${}`: `raw`, `identifier`, `none` |
| `softDeleteColumn` | | Колонка soft-delete policy (обычно `deleted_at`) |
| `globalFilter` | | SQL-фильтр, автоматически добавляемый к `select` |
| `tenantColumn` | | Колонка tenant-scope policy |
| `tenantParam` | | Имя scalar-параметра метода для tenant scope |
| `secretConverter` | | Mapper-level converter для `secret="true"` |
| `auditCreatedAtColumn` | | Автозаполнение `CURRENT_TIMESTAMP` при `insert` |
| `auditUpdatedAtColumn` | | Автозаполнение `CURRENT_TIMESTAMP` при `insert/update` |
| `auditCreatedByColumn` | | Автозаполнение `:auditActorParam` при `insert` |
| `auditUpdatedByColumn` | | Автозаполнение `:auditActorParam` при `insert/update` |
| `auditActorParam` | | Имя scalar-параметра метода для `*_by` колонок |

> **Важно.** `tenantColumn` и `tenantParam` задаются только вместе.

## resultMap — маппинг полей

`<resultMap>` описывает, как строки результата SQL превращаются в PHP-объекты:

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="name" column="name"/>
  <result property="status" column="status" cast="enum:App\User\UserStatus"/>
  <result property="createdAt" column="created_at" converter="App\Converter\DateTimeFromString"/>
</resultMap>
```

### Атрибуты `<resultMap>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `id` | Да | Уникальный идентификатор в маппере |
| `type` | Да | FQCN класса сущности |
| `idStrategy` | | `assigned` (по умолчанию) или `generated` |
| `insert` | | ID `<insert>` оператора для UoW |
| `update` | | ID `<update>` оператора для UoW |
| `delete` | | ID `<delete>` оператора для UoW |
| `cacheUsage` | | `read_only`, `nonstrict_read_write`, `read_write` - включает entity L2 cache |
| `cacheRegion` | | Имя entity region; требует `cacheUsage`, по умолчанию = `type` |
| `readAccess` | | Переопределение стратегии чтения |
| `writeAccess` | | Переопределение стратегии записи |
| `constructor` | | Переопределение стратегии конструктора |

### Стратегии ID (idStrategy)

| Значение | Описание |
|----------|----------|
| `assigned` | ID задаётся приложением до вставки (UUID, slug, ...) |
| `generated` | ID генерируется БД (SERIAL, AUTO_INCREMENT) |

При `idStrategy="generated"` оставьте ID пустым до вызова `insertGraph()`.
Первый `<insert>` должен предоставить скалярный ключ либо заполнить объект
через `returning="*"` и `assignToParam` с тем же `resultMap`. Парсер проверяет
этот контракт. Если при выполнении БД пропустит строку и ключа не будет,
запись графа завершится исключением. Прямой метод вставки со скалярным
результатом может вернуть `null`, если это разрешено сигнатурой.

### Дочерние элементы

#### `<id>` — первичный ключ

```xml
<id property="id" column="id"/>
```

#### `<result>` — обычное поле

```xml
<result property="email" column="email"/>
<result property="status" column="status" cast="enum:App\UserStatus"/>
```

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `property` | Да | Имя свойства в сущности |
| `column` | Да | Имя колонки в результате SQL |
| `cast` | | Каст типа (см. раздел «Касты и конвертеры») |
| `converter` | | Класс конвертера |
| `readAccess` | | Стратегия чтения для этого поля |
| `writeAccess` | | Стратегия записи для этого поля |
| `getter` | | Имя метода при `readAccess="getter"` |
| `setter` | | Имя метода при `writeAccess="setter"` |

> **Важно:** `converter` и `cast` взаимоисключающие — нельзя указывать оба.

## select — чтение данных

```xml
<select id="getUser" resultMap="UserMap">
  SELECT id, email, name
  FROM users
  WHERE id = #{id}
</select>
```

### Атрибуты `<select>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `id` | Да | Имя метода в интерфейсе |
| `resultMap` | | ID resultMap для маппинга строк в объекты |
| `resultType` | | Тип для скалярных/raw запросов: `int`, `float`, `string`, `bool`, `array` |
| `client` | | Имя клиента (по умолчанию `default`) |
| `lock` | | `update` или `share` — [блокировка строк](pessimistic-locking.md) внутри транзакции выбранного клиента |
| `lockWait` | | `nowait` или `skip_locked`, требует `lock` |
| `stream` | | Потоковая выборка (`iterable`/`mixed` в return type) |
| `readOnly` | | Отключает identity map/snapshot при гидрации |
| `noIdentity` | | Принудительно отключает identity map/snapshot |
| `cacheTtl` | | TTL result cache (положительное число секунд) |
| `cacheRegion` | | Имя query region; требует `cacheTtl`, по умолчанию = namespace маппера |
| `cacheMode` | | `normal`, `get`, `put`, `refresh`; требует `cacheTtl` |
| `criteria` | | ID критериев для фильтрации |
| `projection` | | ID проекции для SELECT-листа |
| `pagination` | | ID пагинации |
| `softDelete` | | Вкл/выкл mapper-level soft-delete policy |
| `withDeletedParam` | | Bool-параметр: `true` отключает soft-delete фильтр |
| `policyScopeParam` | | Параметр с `PolicyScopeProvider` |
| `globalFilter` | | Дополнительный policy-фильтр на statement |
| `applyGlobalFilter` | | Применять ли mapper-level `globalFilter` (по умолчанию `true`) |
| `applyTenantScope` | | Применять ли mapper-level tenant scope (по умолчанию `true`) |
| `profile` | | SQL-профиль (compile-time) |
| `textSubstitution` | | Переопределение режима `${}` для statement |

> `resultMap` и `resultType` взаимоисключающие.

### Ограничения для `<select>`

- `stream="true"` нельзя использовать с `resultType="array"`.
- `cacheTtl` нельзя комбинировать с `stream` и `lock`.
- `cacheRegion` и `cacheMode` требуют `cacheTtl`.
- `stream/readOnly/noIdentity` не поддерживаются для `resultMap` с relations.
- `withDeletedParam` требует активной soft-delete policy и `bool`-параметр метода.

Для полного L2 contract по `cacheUsage`, query regions и runtime API см. [L2 cache](l2-cache.md).

### Примеры

**Один объект:**
```xml
<!-- Метод: getUser(int $id): User -->
<select id="getUser" resultMap="UserMap">
  SELECT id, email, name FROM users WHERE id = #{id}
</select>
```

**Список объектов:**
```xml
<!-- Метод: getAllUsers(): array -->
<select id="getAllUsers" resultMap="UserMap">
  SELECT id, email, name FROM users ORDER BY id
</select>
```

**Скалярное значение:**
```xml
<!-- Метод: countUsers(): int -->
<select id="countUsers" resultType="int">
  SELECT COUNT(*) FROM users
</select>
```

**Raw-запрос:**
```xml
<!-- Метод: getUserStats(): array -->
<select id="getUserStats" resultType="array">
  SELECT status, COUNT(*) as cnt FROM users GROUP BY status
</select>
```

### Форма результата

Тип результата определяется return type метода в интерфейсе:

| Return type | Результат |
|-------------|-----------|
| `User` | Один объект (исключение если не найден) |
| `?User` | Один объект или `null` |
| `array` | Список объектов/скаляров/строк |
| `iterable` | Список |
| `int` | Скалярное значение |
| `mixed` | Один объект/значение |

## insert — создание записей

```xml
<insert id="insertUser" keyProperty="id">
  INSERT INTO users (email, name)
  VALUES (#{user.email}, #{user.name})
</insert>
```

### Атрибуты `<insert>`

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода |
| `client` | Имя клиента (по умолчанию `default`) |
| `keyProperty` | Свойство, куда записать сгенерированный ID |
| `keyFromParam` | Взять значение ключа из параметра метода |
| `returning` | Выражение для `RETURNING` (PostgreSQL) |
| `resultMap` | ID resultMap (для `returning="*"`) |
| `assignToParam` | Записать результат `RETURNING *` в параметр |
| `writeMap` | ID writeMap для параметров |
| `writeParam` | Имя параметра для `writeMap` |
| `bulkParam` | Параметр `array` или `iterable` для bulk DML |
| `upsert` | Диалект upsert `pg` или `mysql` |
| `upsertConflict` | Список conflict-колонок (только с `upsert`) |
| `upsertUpdate` | Список update-колонок (только с `upsert`) |

### Варианты получения ID

Если метод возвращает `int` или `string`, он получает ключ вставленной строки. Для PostgreSQL укажите `returning="id"`. Вызов без источника ключа завершится ошибкой до записи. У PostgreSQL `LASTVAL()` относится ко всему соединению и может вернуть значение из другой таблицы.

Если ключ имеет вид `001` или выходит за диапазон `int` в PHP, укажите тип `string`.
Маппер отклоняет преобразование, которое меняет значение ключа. Для `keyFromParam`
проверка происходит до отправки SQL. Значение из `RETURNING`, `selectKey` или
`lastInsertId()` можно проверить только после выполнения запроса. Если ошибка
получения или присваивания ключа должна отменить вставку, используйте транзакцию.

Для `ON CONFLICT DO NOTHING` можно объявить `?int` или `?string`. При пропуске строки метод вернёт `null` и сохранит текущее значение `keyProperty`. Метод с обязательным ключом выбросит исключение. Если важен только факт записи, используйте `bool` без настройки ключа.

**lastInsertId (MySQL, SQLite):**
```xml
<insert id="insertUser" keyProperty="id">
  INSERT INTO users (email, name) VALUES (#{user.email}, #{user.name})
</insert>
```

**RETURNING (PostgreSQL):**
```xml
<insert id="insertUser" keyProperty="id" returning="id">
  INSERT INTO users (email, name) VALUES (#{user.email}, #{user.name})
</insert>
```

**Assigned ID (UUID и т.п.):**
```xml
<insert id="insertUser" keyFromParam="uuid" keyProperty="uuid">
  INSERT INTO users (uuid, email) VALUES (#{uuid}, #{user.email})
</insert>
```

**RETURNING * с resultMap:**
```xml
<insert id="insertUser" resultMap="UserMap" returning="*" assignToParam="user">
  INSERT INTO users (email, name) VALUES (#{user.email}, #{user.name})
</insert>
```

**Upsert (PostgreSQL):**
```xml
<insert id="upsertUser" upsert="pg" upsertConflict="id" upsertUpdate="email,name" returning="id">
  INSERT INTO users (id, email, name)
  VALUES (#{user.id}, #{user.email}, #{user.name})
</insert>
```

**Bulk insert:**
```xml
<insert id="insertUsersBulk" bulkParam="users">
  INSERT INTO users (id, email) VALUES (#{users.id}, #{users.email})
</insert>
```

### Ограничения для `<insert>`

- Для присваивания ключа укажите параметр конкретного класса без `null` в типе. Для `assignToParam` класс должен совпадать с классом `resultMap`.
- Используйте изменяемое свойство экземпляра. Для ключа без хранимого свойства задайте доступ через публичные геттер и сеттер. Сеттер должен уметь вернуть исходное значение, в том числе `null`, если его допускает геттер.
- `bulkParam` не совместим с `returning`, `selectKey`, `keyProperty`, `keyFromParam`, `assignToParam`.
- `bulkParam` и `upsert` доступны только для статического SQL (без dynamic SQL и `${...}`).
- `upsertConflict/upsertUpdate` нельзя задавать без `upsert`.
- `upsert` не допускается, если SQL уже содержит `ON CONFLICT` или `ON DUPLICATE KEY`.

### selectKey

Альтернативный способ получения ID через отдельный SELECT:

```xml
<insert id="insertUser">
  INSERT INTO users (email, name) VALUES (#{user.email}, #{user.name})

  <selectKey order="AFTER" resultType="int" keyProperty="id">
    SELECT LAST_INSERT_ID()
  </selectKey>
</insert>
```

## update — обновление записей

```xml
<update id="updateUser">
  UPDATE users
  SET email = #{user.email}, name = #{user.name}
  WHERE id = #{user.id}
</update>
```

### Атрибуты `<update>`

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода |
| `client` | Имя клиента |
| `writeMap` | ID writeMap для параметров |
| `writeParam` | Имя параметра для `writeMap` |
| `bulkParam` | Параметр `array` или `iterable` для bulk update |
| `optimisticLock` | `true` — проверять rowCount и бросать исключение при 0 |
| `versionProperty` | Имя свойства версии (инкрементируется после update) |

### Оптимистичная блокировка

```xml
<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  SET name = #{user.name}, version = #{user.version} + 1
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

> **Важно.** `versionProperty` допускается только вместе с `optimisticLock="true"`.

### Return type

| Return type | Результат |
|-------------|-----------|
| `void` | Ничего |
| `int` | rowCount |
| `bool` | rowCount > 0 |

## delete — удаление записей

```xml
<delete id="deleteUser">
  DELETE FROM users WHERE id = #{id}
</delete>
```

### Атрибуты `<delete>`

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода |
| `client` | Имя клиента |
| `writeMap` | ID writeMap для параметров |
| `writeParam` | Имя параметра для `writeMap` |
| `bulkParam` | Параметр `array` или `iterable` для bulk delete |

### Return type

| Return type | Результат |
|-------------|-----------|
| `void` | Ничего |
| `int` | rowCount |
| `bool` | rowCount > 0 |

### Ограничения для `<update>/<delete>`

- `writeParam` требует `writeMap`.
- `bulkParam` не поддерживается в dynamic SQL и с `${...}`.

## Плейсхолдеры `#{...}`

Archetype использует prepared statements. Плейсхолдеры `#{...}` заменяются
на параметры привязки (bind values):

### Скалярные параметры

```xml
<!-- Метод: getUser(int $id): User -->
<select id="getUser" resultMap="UserMap">
  SELECT * FROM users WHERE id = #{id}
</select>
```

### Свойства объекта

```xml
<!-- Метод: insertUser(User $user): void -->
<insert id="insertUser">
  INSERT INTO users (email, name) VALUES (#{user.email}, #{user.name})
</insert>
```

### Краткая форма

Если у метода **ровно один** объектный параметр, можно использовать свойства напрямую:

```xml
<!-- Метод: insertUser(User $user): void -->
<!-- #{email} эквивалентно #{user.email} -->
<insert id="insertUser">
  INSERT INTO users (email, name) VALUES (#{email}, #{name})
</insert>
```

> **Важно:** Краткая форма запрещена, если у метода несколько объектных параметров
> или имя свойства совпадает с именем параметра.

### Поддерживаемые типы

| Тип | Описание |
|-----|----------|
| `int`, `float`, `string`, `bool` | Автоматическое определение PDO-типа |
| `null` | PDO::PARAM_NULL |
| `array` | Для `<foreach>` |
| Объект | Доступ к свойствам через `#{param.prop}` |

## SQL-фрагменты (sql/include)

Переиспользуйте части SQL через `<sql>` и `<include>`:

```xml
<sql id="UserColumns">id, email, name</sql>

<select id="getUser" resultMap="UserMap">
  SELECT <include refid="UserColumns"/>
  FROM users
  WHERE id = #{id}
</select>

<select id="getAllUsers" resultMap="UserMap">
  SELECT <include refid="UserColumns"/>
  FROM users
  ORDER BY id
</select>
```

> `<include>` может ссылаться на `<sql>`, который содержит вложенные `<include>`.
> Циклические ссылки запрещены.

## Policy-фильтры и scope

Policy-атрибуты позволяют автоматически добавлять фильтры в `select` и служебные значения в DML.

### Soft-delete policy

```xml
<mapper namespace="App\User" softDeleteColumn="deleted_at">
  <select id="findUsers" resultMap="UserMap" withDeletedParam="withDeleted">
    SELECT id, email, deleted_at FROM users
  </select>
</mapper>
```

- По умолчанию к select добавляется `deleted_at IS NULL`.
- При `withDeleted=true` фильтр не добавляется.
- `softDelete="false"` отключает policy на конкретном select.

### Global filter и tenant scope

```xml
<mapper namespace="App\User"
        globalFilter="status &lt;&gt; 'archived'"
        tenantColumn="tenant_id"
        tenantParam="tenantId">
  <select id="findUsers" resultMap="UserMap">
    SELECT id, email, tenant_id FROM users
  </select>
</mapper>
```

- `globalFilter` можно дополнить на уровне select (`globalFilter="..."`).
- `applyGlobalFilter="false"` и `applyTenantScope="false"` отключают mapper-level policy на statement.

### Audit и secret policy

```xml
<mapper namespace="App\User"
        secretConverter="App\Security\SecretStringConverter"
        auditCreatedAtColumn="created_at"
        auditUpdatedAtColumn="updated_at"
        auditCreatedByColumn="created_by"
        auditUpdatedByColumn="updated_by"
        auditActorParam="actorId">
  <insert id="insertUser">INSERT INTO users (name) VALUES (#{name})</insert>
</mapper>
```

- `audit*` колонки добавляются автоматически для `insert/update`.
- `secret="true"` для поля требует `secretConverter` (если не задан field-level `converter`).

## Касты и конвертеры

### Касты (cast)

Встроенные преобразования типов:

| Каст | Описание |
|------|----------|
| `int` | Приведение к int |
| `float` | Приведение к float |
| `string` | Приведение к string |
| `bool` | Приведение к bool |
| `strict:int` | Строгое приведение (ошибка при потере данных) |
| `strict:float` | Строгое приведение |
| `strict:string` | Строгое приведение |
| `strict:bool` | Строгое приведение |
| `enum:App\UserStatus` | Создание enum из значения |
| `enum:App\UserStatus::method` | Enum через статический метод |
| `class:App\Money` | `new App\Money($value)` |
| `class:App\Money::fromDb` | Вызов статического метода |

### Примеры кастов

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="score" column="score" cast="int"/>
  <result property="rating" column="rating" cast="strict:float"/>
  <result property="status" column="status" cast="enum:App\User\UserStatus"/>
  <result property="money" column="amount" cast="class:App\Money"/>
</resultMap>
```

### Конвертеры (converter)

Класс-конвертер для сложных преобразований. Должен реализовать метод `from()`:

```php
class DateTimeFromString
{
    public function from(mixed $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value);
    }
}
```

```xml
<result property="createdAt" column="created_at" converter="App\Converter\DateTimeFromString"/>
```

> Если метод `from()` отсутствует, используется метод `to()`.

## Стратегии доступа

### Запись полей (writeAccess)

Как Archetype устанавливает значения в сущности при SELECT:

| Стратегия | Описание |
|-----------|----------|
| `reflection` | Через bound closure (без рефлексии в рантайме) |
| `setter` | Через `set{Property}()` метод |
| `mixed` | setter если есть, иначе reflection |

### Чтение полей (readAccess)

Как Archetype читает значения из сущности при INSERT/UPDATE:

| Стратегия | Описание |
|-----------|----------|
| `reflection` | Через bound closure |
| `getter` | Через `get{Property}()` / `is{Property}()` метод |
| `mixed` | getter если есть, иначе reflection |

### Конструктор (constructor)

| Стратегия | Описание |
|-----------|----------|
| `auto` | Вызывает конструктор; параметры матчатся по именам из resultMap |
| `explicit` | Аргументы задаются через `<constructor>` |
| `none` | Объект создаётся без вызова конструктора |

Пример `explicit`:

```xml
<resultMap id="UserMap" type="App\User\User" constructor="explicit">
  <constructor>
    <arg property="id"/>
    <arg property="email"/>
  </constructor>
  <id property="id" column="id"/>
  <result property="email" column="email"/>
</resultMap>
```

## Типовые рецепты (копируй и адаптируй)

Короткие примеры для частых задач. Для полного описания атрибутов — см. ссылки в каждом рецепте.

### SELECT с фильтром и пагинацией

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, email, name
  FROM users
  WHERE status = #{status}
  ORDER BY id
  LIMIT #{limit} OFFSET #{offset}
</select>
```

### INSERT с получением ID (PostgreSQL)

```xml
<insert id="insertUser" keyProperty="id" returning="id">
  INSERT INTO users (email, name)
  VALUES (#{user.email}, #{user.name})
</insert>
```

Для MySQL (lastInsertId):

```xml
<insert id="insertUser" keyProperty="id">
  INSERT INTO users (email, name)
  VALUES (#{user.email}, #{user.name})
</insert>
```

### Частичный UPDATE (только переданные поля)

```xml
<update id="updateUser">
  UPDATE users
  <set>
    <if test="user.email != null">email = #{user.email},</if>
    <if test="user.name != null">name = #{user.name},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

Подробнее: [Частичные обновления](../cookbook/partial-updates.md), [Динамический SQL](dynamic-sql-reference.md).

### Soft delete

```xml
<mapper namespace="App\User" softDeleteColumn="deleted_at">
  <update id="deleteUser">
    UPDATE users SET deleted_at = CURRENT_TIMESTAMP WHERE id = #{id}
  </update>

  <!-- SELECT автоматически получит фильтр deleted_at IS NULL -->
  <select id="findUsers" resultMap="UserMap">
    SELECT id, email FROM users ORDER BY id
  </select>
</mapper>
```

Подробнее: [Soft deletes](../cookbook/soft-deletes.md).

### Multi-tenancy

```xml
<mapper namespace="App\Product"
        tenantColumn="tenant_id"
        tenantParam="tenantId">
  <!-- INSERT автоматически получит tenant_id = :tenantId -->
  <!-- SELECT автоматически получит WHERE tenant_id = :tenantId -->
  <select id="findProducts" resultMap="ProductMap">
    SELECT id, name, price FROM products ORDER BY name
  </select>
</mapper>
```

Подробнее: [Multi-tenancy](../cookbook/multi-tenancy.md).

### Bulk insert

Для `bulkParam="users"` ссылайтесь на поля текущего элемента через `#{users.id}`. Отдельные параметры метода, например `#{tenantId}`, одинаковы для всех строк. В SQL требуется хотя бы одно поле элемента.

```xml
<insert id="insertUsers" bulkParam="users">
  INSERT INTO users (id, email, name)
  VALUES (#{users.id}, #{users.email}, #{users.name})
</insert>
```

Подробнее: [Пакетные операции](../tutorials/batch-operations.md).

## Подробнее

Для продвинутых тем маппинга см.:

| Раздел | Описание |
|--------|----------|
| [Маппинг отношений](association-mapping.md) | association, collection, ownership |
| [Наследование](inheritance-mapping.md) | STI, JTI, TPC |
| [Embeddables](embeddables.md) | Value Objects |
| [Динамический SQL](dynamic-sql-reference.md) | if, choose, where, set, foreach, bind |
| [XML-маппинг (полная спецификация)](xml-mapping-reference.md) | Все атрибуты и правила |

## См. также

- [Быстрый старт](../tutorials/getting-started.md) — первые шаги
- [Первое CRUD-приложение](../tutorials/first-crud.md) — полный пример
- [Архитектура](architecture.md) — как устроен Archetype
- [Unit of Work](unit-of-work.md) — управление персистентностью
- [Главная](../index.md) — навигация по документации
