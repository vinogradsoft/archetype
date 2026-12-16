# XML-маппинг — полная спецификация

Полный справочник по всем элементам и атрибутам XML-маппера Archetype.

## mapper — корневой элемент

```xml
<mapper namespace="App\User"
        interface="App\User\Repository"
        name="User"
        readAccess="reflection"
        writeAccess="reflection"
        constructor="auto"
        textSubstitution="none">
  <select id="countUsers" resultType="int">SELECT COUNT(*) FROM users</select>
</mapper>
```

| Атрибут | Обязательный | Значения | Описание |
|---------|:---:|----------|----------|
| `namespace` | Да | PHP namespace | Namespace сгенерированных классов |
| `interface` | | FQCN | Интерфейс для генерации Repository |
| `name` | | `^[A-Za-z_]\w*$` | Префикс классов (по умолчанию — последний сегмент namespace) |
| `classPrefix` | | `^[A-Za-z_]\w*$` | Алиас для `name` |
| `readAccess` | | `getter\|reflection\|mixed` | Стратегия чтения свойств для bind |
| `writeAccess` | | `setter\|reflection\|mixed` | Стратегия записи полей при гидрации |
| `assign` | | `setter\|reflection` | Стратегия присваивания связей/ключей |
| `constructor` | | `auto\|explicit\|none` | Стратегия создания объекта |
| `textSubstitution` | | `raw\|identifier\|none` | Режим `${}` подстановки |
| `softDeleteColumn` | | `column` или `table.column` | Колонка soft-delete policy |
| `globalFilter` | | SQL выражение | Фильтр, автоматически добавляемый к `<select>` |
| `tenantColumn` | | `column` или `table.column` | Колонка tenant scope policy |
| `tenantParam` | | `^[A-Za-z_]\w*$` | Имя scalar-параметра метода для tenant scope |
| `secretConverter` | | FQCN | Mapper-level converter для `secret="true"` |
| `auditCreatedAtColumn` | | `column` или `table.column` | Автозаполнение `CURRENT_TIMESTAMP` при `<insert>` |
| `auditUpdatedAtColumn` | | `column` или `table.column` | Автозаполнение `CURRENT_TIMESTAMP` при `<insert>/<update>` |
| `auditCreatedByColumn` | | `column` или `table.column` | Автозаполнение из `auditActorParam` при `<insert>` |
| `auditUpdatedByColumn` | | `column` или `table.column` | Автозаполнение из `auditActorParam` при `<insert>/<update>` |
| `auditActorParam` | | `^[A-Za-z_]\w*$` | Имя scalar-параметра метода для `*_by` колонок |

> **Важно.** `tenantColumn` и `tenantParam` должны быть заданы вместе.

Генератор сохраняет значения параметров интерфейса по умолчанию. Ссылки на `self::` и `parent::` разрешаются в классе или интерфейсе, объявившем метод. Можно использовать доступные константы и варианты `enum`. Приватная константа и создание объекта через `new` в значении по умолчанию не поддерживаются. Для такого объекта передавайте аргумент явно или создавайте его в вызывающем коде.

## resultMap

```xml
<resultMap id="UserMap" type="App\User\User"
           idStrategy="generated"
           persistMissingId="insert"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="status" column="status" cast="enum:App\UserStatus"/>
</resultMap>
```

### Атрибуты resultMap

| Атрибут | Обязательный | Значения | Описание |
|---------|:---:|----------|----------|
| `id` | Да | string | Уникальный ID в маппере |
| `type` | Да | FQCN | Класс сущности |
| `idStrategy` | | `assigned\|generated` | Стратегия ID (по умолчанию `assigned`) |
| `persistMissingId` | | `error\|insert` | Политика persist без ID (только при `generated`) |
| `insert` | | string | ID `<insert>` оператора |
| `update` | | string | ID `<update>` оператора (список через `,`) |
| `delete` | | string | ID `<delete>` оператора (список через `,`) |
| `cacheUsage` | | `read_only\|nonstrict_read_write\|read_write` | Задаёт стратегию L2 для явного поиска по ключу |
| `cacheRegion` | | string | Имя entity region; требует `cacheUsage`, по умолчанию = `type` |
| `readAccess` | | `getter\|reflection\|mixed` | Переопределение чтения |
| `writeAccess` | | `setter\|reflection\|mixed` | Переопределение записи |
| `assign` | | `setter\|reflection` | Переопределение присваивания |
| `constructor` | | `auto\|explicit\|none` | Переопределение конструктора |

### Атрибуты id / result

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `property` | Да | Имя свойства в сущности |
| `column` | Да | Имя колонки в SQL-результате |
| `cast` | | Каст типа |
| `converter` | | Класс конвертера (метод `from()`) |
| `secret` | | `true\|false`; при `true` использует field-level `converter` или mapper-level `secretConverter` |
| `readAccess` | | `getter\|reflection` |
| `writeAccess` | | `setter\|reflection` |
| `assign` | | Алиас для `writeAccess` |
| `getter` | | Имя метода при `readAccess="getter"` |
| `setter` | | Имя метода при `writeAccess="setter"` |

### Значения cast

| Cast | Описание |
|------|----------|
| `int`, `float`, `string`, `bool` | Простое приведение |
| `strict:int`, `strict:float`, `strict:string`, `strict:bool` | Строгое (ошибка при потере данных) |
| `enum:FQCN` | `FQCN::from($value)` |
| `enum:FQCN::method` | `FQCN::method($value)` |
| `class:FQCN` | `new FQCN($value)` |
| `class:FQCN::method` | `FQCN::method($value)` |

> **Важно.** `converter` и `cast` взаимоисключающие. Преобразования не применяются к `NULL`.

## constructor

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

| Стратегия | Описание |
|-----------|----------|
| `auto` | Все параметры конструктора матчатся по `property` из `<id>/<result>/<embeddable>` |
| `explicit` | Порядок задаётся через `<constructor><arg property="..."/></constructor>` |
| `none` | Объект создаётся без вызова конструктора |

## discriminator

`<discriminator>` используется для STI, JTI и TPC. Для STI это прямой маппинг из одной таблицы, для JTI/TPC — выбор дочернего `resultMap`, где уже задаются нужные DML-цепочки.

```xml
<resultMap id="AnimalMap" type="App\Animal">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <discriminator column="type" default="error">
    <case value="dog" resultMap="DogMap"/>
    <case value="cat" resultMap="CatMap"/>
  </discriminator>
</resultMap>

<resultMap id="DogMap" type="App\Dog">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="breed" column="breed"/>
</resultMap>
```

| Атрибут | Описание |
|---------|----------|
| `column` | Колонка-дискриминатор (должна быть в `<id>/<result>` этого resultMap) |
| `default` | `error` (`RuntimeException` при неизвестном значении) или `base` (объект базового типа) |

### Нюансы стратегий (STI/JTI/TPC)

| Стратегия | SELECT | `insert/update/delete` в дочернем `resultMap` | Порядок выполнения |
|-----------|--------|-----------------------------------------------|--------------------|
| STI | Одна таблица | Обычно по одному statement на операцию | Не критичен (один statement) |
| JTI | `JOIN` базовой и дочерней таблиц | Часто список IDs через `,` | Выполняется строго слева направо; обычно `insert`: base → child, `delete`: child → base |
| TPC | `UNION ALL` по таблицам типов | Обычно по одному statement на тип | Если указан список IDs, тоже выполняется слева направо |

> Порядок statement задаётся самим списком в атрибуте и не переставляется рантаймом. Подробные примеры JTI/TPC: [Наследование](inheritance-mapping.md).

## embeddableMap

Value object / композит:

```xml
<embeddableMap id="MoneyMap" type="App\Money"
               constructor="explicit"
               nullIfAll="true">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Уникальный ID |
| `type` | Класс value object |
| `nullIfAll` | Если все поля `NULL` → вернуть `null` |
| `nullIfAny` | Если хотя бы одно поле `NULL` → вернуть `null` |
| `constructor` | `auto\|explicit\|none` |
| `readAccess`, `writeAccess` | Как в resultMap |

## embeddable в resultMap

```xml
<resultMap id="ProductMap" type="App\Product">
  <id property="id" column="id"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>
```

| Атрибут | Описание |
|---------|----------|
| `property` | Имя свойства в сущности |
| `map` | ID `embeddableMap` |
| `columnPrefix` | Префикс для колонок (опционально) |

## propertyMap

Карта доступа к свойствам для `#{param.prop}`:

```xml
<propertyMap id="UserProps" type="App\User\User" access="auto">
  <property name="id" access="reflection"/>
  <property name="email" access="getter"/>
  <property name="createdAt" converter="App\Converter\DateTimeToUnix"/>
  <property name="uuid" cast="string"/>
</propertyMap>
```

| access | Описание |
|--------|----------|
| `auto` | getter → public property → reflection |
| `getter` | `get{Name}()` / `is{Name}()` |
| `property` | Публичное свойство |
| `reflection` | Через bound closure |
| `method` | Произвольный метод (требует атрибут `method`) |

## writeMap

Карта свойств для операций записи:

```xml
<writeMap id="UserWrite" type="App\User\User" propertyMap="UserProps">
  <field property="id" column="id" write="never"/>
  <field property="email" column="email" write="both"/>
  <field property="status" column="status" write="update"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_" write="both"/>
</writeMap>
```

| write | Описание |
|-------|----------|
| `insert` | Только при INSERT |
| `update` | Только при UPDATE |
| `both` | INSERT и UPDATE (по умолчанию) |
| `never` | Игнорируется |

## sql / include

```xml
<sql id="UserColumns">id, email, name</sql>

<select id="getUser" resultMap="UserMap">
  SELECT <include refid="UserColumns"/>
  FROM users WHERE id = #{id}
</select>
```

- `<sql>` — только на верхнем уровне внутри `<mapper>`
- `<include>` — внутри statements и `<sql>`
- Циклические ссылки запрещены
- Вложенные include разрешены

## select

```xml
<select id="getUser" resultMap="UserMap" client="default"
        lock="update" lockWait="nowait"
        criteria="UserCriteria" pagination="UserPage">
  SELECT id, email, name FROM users WHERE id = #{id}
</select>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода (обязательно) |
| `resultMap` | ID resultMap |
| `resultType` | `int\|float\|string\|bool\|array` |
| `client` | Имя клиента (по умолчанию `default`) |
| `lock` | `update\|share` — [блокировка строк](pessimistic-locking.md) в транзакции выбранного клиента |
| `lockWait` | `nowait\|skip_locked` (требует `lock`) |
| `stream` | `true\|false`; потоковая выборка |
| `readOnly` | `true\|false`; отключает identity map/snapshot |
| `lookup` | `primaryKey` включает [поиск в Identity Map перед SQL](identity-map.md#поиск-по-первичному-ключу) по полному ключу. Требует `resultMap` и типизированный интерфейс |
| `noIdentity` | `true\|false`; принудительно отключает identity map/snapshot |
| `cacheTtl` | Положительное целое; включает TTL result cache |
| `cacheRegion` | Имя query region; требует `cacheTtl` |
| `cacheMode` | `normal\|get\|put\|refresh`; требует `cacheTtl`, задаёт режим query cache |
| `criteria` | ID `<criteria>` |
| `projection` | ID `<projection>` |
| `pagination` | ID `<pagination>` |
| `softDelete` | `true\|false`; вкл/выкл soft-delete policy для select |
| `withDeletedParam` | Имя bool-параметра; `true` отключает soft-delete фильтр |
| `policyScopeParam` | Имя параметра с `PolicyScopeProvider` |
| `globalFilter` | Дополнительный фильтр на уровне select |
| `applyGlobalFilter` | `true\|false`; применять ли mapper-level `globalFilter` |
| `applyTenantScope` | `true\|false`; применять ли mapper-level tenant scope |
| `profile` | SQL-профиль (compile-time) |
| `textSubstitution` | Режим `${}` |

Ограничения:
- `stream="true"` нельзя сочетать с `resultType="array"`.
- `cacheTtl` нельзя сочетать с `stream="true"` или `lock`.
- Для `lock` откройте транзакцию до вызова маппера. Блокирующий запрос нельзя использовать с `lookup="primaryKey"` или как загрузчик кешируемой коллекции.
- `stream/readOnly/noIdentity` не поддерживаются для `resultMap` с relations.
- `withDeletedParam` требует soft-delete policy на select и bool-параметр метода.
- Для top-level `UNION/INTERSECT/EXCEPT` policy-фильтры (`tenantScope/softDelete/policyScope/globalFilter`) не добавляются автоматически.

### Сброс кеша после записи

У `insert`, `update` и `delete` по умолчанию включён сброс всех регионов запросов текущего маппера. Для точечного сброса задайте `cacheEvictRegions="users.list, users.detail"`. Указывать можно только регионы, которые используются в `select` с `cacheTtl` в этом маппере. Параметр `cacheEvict="false"` отключает сброс и несовместим с `cacheEvictRegions`. См. [кеш запросов](l2-cache.md#границы-видимости).

## insert

```xml
<insert id="insertUser" keyProperty="id" returning="id"
        writeMap="UserWrite" writeParam="user">
  INSERT INTO users (email, name) VALUES (#{user.email}, #{user.name})
</insert>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода (обязательно) |
| `client` | Имя клиента |
| `keyProperty` | Свойство для записи сгенерированного ID |
| `keyFromParam` | Взять ключ из параметра метода |
| `returning` | Выражение RETURNING (PostgreSQL) или `*` |
| `resultMap` | ID resultMap (только при `returning="*"`) |
| `assignToParam` | Записать результат RETURNING в параметр |
| `writeMap` | ID writeMap |
| `writeParam` | Имя параметра для writeMap |
| `bulkParam` | Параметр `array` или `iterable` для bulk insert |
| `upsert` | Диалект upsert `pg` или `mysql` |
| `upsertConflict` | Список conflict-колонок через запятую (только с `upsert`) |
| `upsertUpdate` | Список update-колонок через запятую (только с `upsert`) |

Ограничения:
- `bulkParam` нельзя комбинировать с `returning`, `selectKey`, `keyProperty`, `keyFromParam`, `assignToParam`.
- `bulkParam` и `upsert` поддерживаются только для статического SQL (без dynamic SQL и `${...}`).
- `upsertConflict/upsertUpdate` без `upsert` — ошибка.
- `upsert` нельзя использовать, если SQL уже содержит `ON CONFLICT`/`ON DUPLICATE KEY`.
- `upsert="pg"` + пустой `upsertUpdate` => `DO NOTHING`.
- Для получения ключа из `ON CONFLICT DO UPDATE` укажите `returning="id"`. При `DO NOTHING` пропущенная строка даёт `null` для метода с необязательным ключом.
- `upsert="mysql"` + пустой `upsertUpdate` => no-op update по первой conflict-колонке.

## selectKey

```xml
<insert id="insertUser">
  INSERT INTO users (email) VALUES (#{user.email})
  <selectKey order="AFTER" resultType="int" keyProperty="id">
    SELECT LAST_INSERT_ID()
  </selectKey>
</insert>
```

| Атрибут | Описание |
|---------|----------|
| `order` | Только `AFTER` |
| `resultType` | `int\|string` |
| `keyProperty` | Свойство для записи ключа |
| `keyFromParam` | Взять из параметра (тело пустое) |

## update

```xml
<update id="updateUser" optimisticLock="true" versionProperty="version"
        writeMap="UserWrite">
  UPDATE users SET name = #{user.name}, version = #{user.version} + 1
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода (обязательно) |
| `client` | Имя клиента |
| `writeMap` | ID writeMap |
| `writeParam` | Имя параметра для writeMap |
| `bulkParam` | Параметр `array` или `iterable` для bulk update |
| `optimisticLock` | `true` — проверять rowCount, бросать исключение при 0 |
| `versionProperty` | Свойство версии (инкрементируется после update) |

## delete

```xml
<delete id="deleteUser" writeMap="UserWrite">
  DELETE FROM users WHERE id = #{id}
</delete>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода (обязательно) |
| `client` | Имя клиента |
| `writeMap` | ID writeMap |
| `writeParam` | Имя параметра для writeMap |
| `bulkParam` | Параметр `array` или `iterable` для bulk delete |

Ограничения для `<update>/<delete>`:
- `writeParam` без `writeMap` — ошибка.
- `bulkParam` не поддерживается с dynamic SQL и `${...}`.
- Для `update`: `versionProperty` требует `optimisticLock="true"`.

## Общие правила

Для `bulkParam="rows"` обязателен хотя бы один плейсхолдер вида `#{rows.id}`. Каждый элемент коллекции передаёт поля для одной операции. Параметры вроде `#{tenantId}` относятся ко всему вызову. Подробности приведены в [руководстве по пакетным операциям](../tutorials/batch-operations.md).

### Плейсхолдеры

- `#{name}` — скалярный параметр (bind value)
- `#{param.prop}` — свойство объекта (глубина = 1)
- `#{prop}` — краткая форма при одном объектном параметре
- `${name}` — текстовая подстановка (требует `textSubstitution`)

### Нормализация SQL

- Последовательности пробелов → один пробел
- Строковые литералы в кавычках не изменяются
- Применяется после сборки динамического SQL

### Валидация

Генератор отвергает XML при:
- Дублирование property/column в resultMap
- Ссылка на несуществующий resultMap/sql/statement
- Циклические include или owned-связи
- Несовпадение параметров с плейсхолдерами
- `converter` + `cast` одновременно
- `secret="true"` без field-level `converter` и без mapper-level `secretConverter`
- `tenantColumn` и `tenantParam` заданы не вместе
- `auditCreatedByColumn/auditUpdatedByColumn` без `auditActorParam` (и наоборот)
- `globalFilter` пустой, содержит `;`, `${...}` или `:param` вместо `#{param}`
- `resultMap` + `resultType` в одном select
- `stream="true"` с `resultType="array"`
- `cacheTtl` с `stream` или `lock`
- `cacheRegion` или `cacheMode` без `cacheTtl`
- `stream/readOnly/noIdentity` для `resultMap` с relations
- `withDeletedParam` без soft-delete policy или с не-bool параметром
- `policyScopeParam` ссылается на параметр без `PolicyScopeProvider`
- `bulkParam` с dynamic SQL или `${...}`
- `upsertConflict/upsertUpdate` без `upsert`
- `upsert` с dynamic SQL или с уже присутствующим conflict clause
- Неподдерживаемые теги или атрибуты

## См. также

- [XML-маппинг (основы)](xml-mapping.md) — введение с примерами
- [Маппинг отношений](association-mapping.md) — association/collection
- [L2 cache](l2-cache.md) — entity/query/collection cache contract
- [Динамический SQL](dynamic-sql-reference.md) — if, where, foreach
- [Главная](../index.md) — навигация
