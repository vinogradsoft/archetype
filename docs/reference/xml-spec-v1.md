# Спецификация XML Mapper v1

Это текущая спецификация XML-формата маппера для генератора.
Она выросла из MVP-0 и отражает фактическое поведение кода.

## Цели
- Плоское мапирование result + `<association>/<collection>`.
- Скалярные параметры + коллекции для `<foreach>`.
- Базовый динамический SQL: `<if>`, `<choose>/<when>/<otherwise>`, `<where>`, `<set>`, `<trim>`, `<foreach>`.
- Вложенные `<association>/<collection>`.
- Для insert: lastInsertId, selectKey (AFTER) или returning (Postgres).

## Не цели (текущие ограничения)
- Динамические SQL-теги и опции за пределами базовых (например глубокие property‑пути, сложные выражения и т.п.).

## Структура документа
Корневой элемент:
```xml
<mapper namespace="App\User" name="User">
  ...
</mapper>
```

## XSD для IDE (опционально)
Для автодополнения в IDE можно подключить XSD (без участия runtime):

```xml
<mapper
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:noNamespaceSchemaLocation="../../resources/xsd/mapper-v1.xsd"
  namespace="App\User"
  interface="App\User\Repository">
  ...
</mapper>
```

Важно:
- XSD используется только для IDE-подсказок.
- `codegen`/`diagnostics` продолжают использовать parser-валидацию, а не XSD-валидацию.
- Путь в `xsi:noNamespaceSchemaLocation` подбирается под структуру вашего проекта.
- `DOCTYPE`/DTD запрещены (security hardening; предотвращение XXE-класса проблем).

Атрибуты:
- namespace (обязательно): PHP namespace для сгенерированных классов и привязки интерфейсов.
- interface (необязательно): полное имя интерфейса для проверки параметров методов (если указано, плейсхолдеры сверяются с сигнатурой).
- name (необязательно): префикс имени классов (`UserMapper`, `UserDataAccess` и т.п.). Если не указан, берется последний сегмент namespace.
- classPrefix (необязательно): алиас для `name`. Если указаны оба, они должны совпадать.
- readAccess (опционально): стратегия чтения свойств объекта при биндинге параметров (`getter|reflection|mixed`).
- writeAccess (опционально): стратегия записи полей resultMap (`setter|reflection|mixed`).
- assign (опционально): стратегия присваивания связей/ключей (`setter|reflection`).
- constructor (опционально): стратегия создания объекта (`auto|explicit|none`).
- textSubstitution (опционально): разрешение `${}` в SQL (`raw|identifier|none`).
- softDeleteColumn (опционально): колонка soft-delete политики (например `deleted_at` или `u.deleted_at`).
- globalFilter (опционально): SQL-фильтр, который автоматически добавляется к `<select>`.
  Используются только плейсхолдеры `#{...}`.
- tenantColumn (опционально): колонка tenant-scope policy (например `tenant_id` или `u.tenant_id`).
- tenantParam (опционально): имя scalar-параметра интерфейсного метода, используемого как значение tenant scope.
- secretConverter (опционально): mapper-level конвертер для полей с `secret="true"`.
- auditCreatedAtColumn (опционально): колонка, автоматически выставляемая в `CURRENT_TIMESTAMP` при `<insert>`.
- auditUpdatedAtColumn (опционально): колонка, автоматически выставляемая в `CURRENT_TIMESTAMP` при `<insert>/<update>`.
- auditCreatedByColumn (опционально): колонка, автоматически биндимая из `auditActorParam` при `<insert>`.
- auditUpdatedByColumn (опционально): колонка, автоматически биндимая из `auditActorParam` при `<insert>/<update>`.
- auditActorParam (опционально): имя scalar-параметра интерфейсного метода, используемого для `*_by` колонок.

Ограничение для name/classPrefix:
- допускаются только имена классов в стиле `^[A-Za-z_][A-Za-z0-9_]*$` (без `\`).
- `interface` (если задан) должен быть валидным именем класса/интерфейса (`Foo\Bar\Baz`).
- `softDeleteColumn` должен быть в формате `column` или `table.column`.
- `globalFilter` не может быть пустым, не может содержать `;`, `${}` и `:param`-плейсхолдеры.
- `tenantColumn` должен быть в формате `column` или `table.column`.
- `tenantColumn` и `tenantParam` должны быть заданы вместе.
- `tenantParam` — валидный идентификатор параметра (`^[A-Za-z_][A-Za-z0-9_]*$`).
- `secretConverter` должен быть валидным именем класса.
- audit-колонки должны быть в формате `column` или `table.column`.
- `auditActorParam` — валидный идентификатор параметра (`^[A-Za-z_][A-Za-z0-9_]*$`).
- `auditCreatedByColumn/auditUpdatedByColumn` требуют `auditActorParam`.
- `auditActorParam` не допускается без `auditCreatedByColumn/auditUpdatedByColumn`.

## resultMap
Плоское мапирование + базовые `<association>/<collection>`.

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="username" column="username"/>
  <result property="uuid" column="uuid" converter="App\\Converter\\UuidFromString"/>
  <result property="status" column="status" cast="enum:App\\UserStatus"/>
  <result property="score" column="score" cast="strict:int"/>
</resultMap>
```

Атрибуты:
- id (обязательно): уникальный id внутри маппера.
- type (обязательно): полное имя класса сущности.
- idStrategy (опционально): стратегия идентификатора `assigned|generated` (по умолчанию `assigned`).
- persistMissingId (опционально): политика `error|insert` (по умолчанию `error`),
  применяется только при `idStrategy="generated"`.
- insert (опционально): id `<insert>`‑оператора для этой сущности (для UoW/codegen).
- update (опционально): id `<update>`‑оператора для этой сущности (для UoW/codegen).
- delete (опционально): id `<delete>`‑оператора для этой сущности (для UoW/codegen).
  Допускается список через запятую (joined‑table inheritance); порядок важен.
- readAccess (опционально): переопределяет стратегию чтения свойств для этого resultMap.
- writeAccess (опционально): переопределяет стратегию записи полей для этого resultMap.
- assign (опционально): переопределяет стратегию присваивания связей/ключей для этого resultMap.
- constructor (опционально): переопределяет стратегию создания объекта для этого resultMap.

Дочерние элементы:
- `<constructor>` (опционально при `constructor="explicit"`), см. ниже.
- `<id>` и `<result>` с:
  - property (обязательно): имя свойства сущности.
  - column (обязательно): имя колонки в результате SQL.
  - converter (опционально): класс конвертера; вызывается `from(mixed $value): mixed` (или `to`, если `from` отсутствует).
  - secret (опционально): `true|false`, если `true` — применяет mapper-level `secretConverter`
    (если field-level `converter` не задан).
  - cast (опционально): `int|float|string|bool`,
    `strict:int|float|string|bool`,
    `class:Full\\ClassName`/`class:Full\\ClassName::method`,
    `enum:Full\\Enum`/`enum:Full\\Enum::method`.
  - readAccess (опционально): `getter|reflection`, переопределяет чтение для этого поля.
  - writeAccess (опционально): `setter|reflection`, переопределяет запись для этого поля.
  - assign (опционально): алиас для writeAccess (если оба заданы, должны совпадать).
  - getter (опционально): имя метода при `readAccess="getter"`.
  - setter (опционально): имя метода при `writeAccess="setter"`.

Правила:
- Дублирующиеся property или column не допускаются.
- Нет вложенных путей к свойствам (нет "user.id" или "user[id]").
- `converter` и `cast` взаимоисключающие.
- `secret="true"` без field-level `converter` требует `secretConverter` на уровне `<mapper>`.
- Преобразования применяются только если значение не `NULL`.
- `class:...` вызывает `new Class($value)`, `class:...::method` вызывает статический метод.
- `constructor="auto"` требует существующий класс с публичным конструктором; все параметры конструктора должны
  соответствовать `property` в `<id>/<result>` или `<embeddable>` (по имени), иначе генерация завершается ошибкой.
- `constructor="explicit"` требует `<constructor>` со списком аргументов в нужном порядке; каждый `property`
  должен быть в `<id>/<result>` или `<embeddable>`. Количество аргументов не может превышать число параметров конструктора, а
  отсутствующие параметры допускаются только если они опциональны.
- `insert/update/delete` (если заданы) должны ссылаться на существующие `<insert>/<update>/<delete>` в этом mapper.
- Если `insert/update/delete` заданы списком через запятую, операции выполняются в указанном порядке.
  Для `insert` первый оператор считается основным (генерация id/returning/lastInsertId).
- `insert/update/delete`‑операторы для write‑графа должны принимать параметры,
  выводимые из сущности: объект того же типа `resultMap` и/или скалярные параметры,
  чьи имена совпадают с `property` из `<id>/<result>`.
- `idStrategy="generated"` допускается только при одном `<id>`; значение id может отсутствовать до insert,
  генератор обязан установить его после insert (lastInsertId/selectKey/returning).
- `idStrategy="assigned"` требует ненулевого id до insert.
- Композитный ключ задаётся несколькими `<id>` и поддерживается только при `idStrategy="assigned"`.
- `persistMissingId="insert"` разрешает `persist()` без id: UoW трактует это как insert.
  Допускается только при `idStrategy="generated"` и требует `insert`‑statement.

### constructor (explicit)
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

Правила:
- `<constructor>` допускается только при `constructor="explicit"`.
- Порядок `<arg>` определяет порядок аргументов в вызове конструктора.
 - `property` должен быть именем поля из `<id>/<result>` или `<embeddable>`; дубликаты не допускаются.

### discriminator (STI)
```xml
<resultMap id="AnimalMap" type="App\\Animal">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <discriminator column="type" default="error">
    <case value="dog" resultMap="DogMap"/>
    <case value="cat" resultMap="CatMap"/>
  </discriminator>
</resultMap>
```

Атрибуты:
- column (обязательно): колонка‑дискриминатор.
- default (опционально): `error|base` (по умолчанию `error`).

Правила:
- `<discriminator>` допускается только в `resultMap`.
- `column` должен быть замаплен в этом `resultMap` через `<id>/<result>`.
- `resultMap` с `discriminator` обязан иметь хотя бы один `<id>`.
- `<case>`:
  - value (обязательно): значение дискриминатора (строка).
  - resultMap (обязательно): id целевого `resultMap`.
- Все `value` уникальны.
- `resultMap` в `<case>` должен существовать и не иметь собственного `<discriminator>`.
- `resultMap` в `<case>` обязан иметь тот же набор `<id>`‑полей, что и базовый.
- Для всех дочерних типов identity‑map использует базовый тип (единый identity scope).
- При `default="error"` неизвестное значение дискриминатора приводит к исключению.
- При `default="base"` возвращается объект базового типа.

### embeddable (в resultMap)
Встраиваемые value objects (композиты) с плоским набором колонок.

```xml
<resultMap id="ProductMap" type="App\\Product">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>
```

Атрибуты:
- property (обязательно): имя свойства в сущности.
- map (обязательно): id `embeddableMap`.
- columnPrefix (опционально): префикс для колонок embeddable‑карты.

Правила:
- `embeddableMap` должен существовать.
- `property` не должен конфликтовать с `<id>/<result>` или другими `<embeddable>`.
- Колонки embeddable‑карты учитываются в проверках уникальности (с учётом `columnPrefix`).
- Если `columnPrefix` не задан, имена колонок embeddable‑карты должны быть уникальны в resultMap.

Семантика:
- builder embeddable использует `columnPrefix` + `column` из `embeddableMap`.
- Если `embeddableMap` настроен с `nullIfAll/nullIfAny`, возможен `null` вместо объекта.
- Присваивание в сущность происходит по `writeAccess/assign` resultMap (setter/reflection).

### association / collection
Используются для базового мапинга join‑результатов в объект и список.

```xml
<resultMap id="PostMap" type="App\Post\Post">
  <id property="id" column="post_id"/>
  <result property="title" column="post_title"/>
  <association property="author" resultMap="UserMap" columnPrefix="user_"/>
  <collection property="comments" resultMap="CommentMap" columnPrefix="comment_"/>
</resultMap>
```

Атрибуты:
- property (обязательно): имя свойства в сущности.
- resultMap (опционально): id целевого resultMap.
- columnPrefix (необязательно): префикс для колонок целевого resultMap.
- select (опционально): id `<select>`‑оператора для вложенного запроса.
- column (обязательно при select): имя колонки (без префикса) или карта `{param=column, ...}`.
- batch (опционально, только при select): `true|false`, включает батчинг (один select на набор ключей).
- selectBatchId (опционально, только при batch): id `<select>` для батч‑запроса.
- batchParam (опционально, только при batch): имя параметра‑коллекции в batch‑select.
- batchChunk (опционально): размер чанка для batch‑select или owned batch‑операций.
- insertBatch (опционально, только для owned‑collection с resultMap): id `<insert>` для пакетной вставки детей.
- insertBatchParam (опционально, только при insertBatch): имя параметра‑коллекции в insert‑statement.
- deleteBatch (опционально, только для owned‑collection с resultMap): id `<delete>` для пакетного удаления детей.
- deleteBatchParam (опционально, только при deleteBatch): имя параметра‑коллекции в delete‑statement.
- updateBatch (опционально, только для owned‑collection с resultMap): id `<update>` для пакетного update детей.
- updateBatchParam (опционально, только при updateBatch): имя параметра‑коллекции в update‑statement.
- collectionClass (опционально, только для collection): класс коллекции для оборачивания массива (например `App\\Util\\ArrayList`).
- backref (опционально): имя свойства в дочернем объекте, куда записывается родитель.
- ownership (опционально): `owned|reference|link`, по умолчанию `reference`.
- deleteMode (опционально): `cascade|detach`, по умолчанию `cascade`, допускается только при `ownership="owned"`.
- detach (опционально): id `<update>/<delete>` для разрыва связи, допускается только при `deleteMode="detach"`.
- link (опционально): id `<insert>` для вставки строки связи, допускается только при `ownership="link"` (обязателен при `ownership="link"`).
- unlink (опционально): id `<update>/<delete>` для удаления/обнуления связи owner+child, допускается только при `ownership="link"`.
- unlinkByOwner (опционально): id `<update>/<delete>` для удаления/обнуления связи только по owner, допускается только при `ownership="link"`.
- orphanRemoval (опционально): `true|false`, по умолчанию `false`, допускается только для `<collection>` при `ownership="owned"`.
- orphanRemovalByOwner (опционально): id `<delete>` для удаления всех детей по owner id; допускается только при `orphanRemoval="true"` и `ownership="owned"`.
- insertOrder (опционально): `before|after`, по умолчанию `after`, допускается только при `ownership="owned"`.
- lazy (опционально): `true|false`, ленивое чтение через отдельный select.
- fetchProfile (опционально): имя профиля выборки (compile‑time).  
  Если указан — связь включается только при `--fetch-profile=<name>`; можно перечислять через запятую.

Правила:
- `resultMap` должен существовать.
- Вложенные association/collection разрешены; `columnPrefix` на каждом уровне конкатенируется
  (prefix родителя + prefix дочерней связи).
- `resultMap` и `select` взаимоисключающие.
- При `select` нельзя использовать `columnPrefix`.
- `batch` допускается только вместе с `select`.
- `selectBatchId` и `batchParam` допускаются только вместе с `batch="true"`.
- `batchChunk` допускается только при batch‑select или при наличии owned batch‑операции
  (`insertBatch/deleteBatch/updateBatch/detachBatch`).
- При использовании карты `column` задаётся в формате `{param=column, ...}`.
- `collectionClass` допускается только для `<collection>`.
- `lazy="true"` допускается только с `select`; `batch="true"` несовместим с `lazy="true"`.
- `lazy` требует `select` с `resultMap` (resultType не допускается).
- Для `lazy`‑коллекции требуется `collectionClass`.
- Для `lazy`‑связи целевой resultMap (из `select`) должен быть без association/collection.
- `deleteMode` допускается только при `ownership="owned"`.
- `detach` допускается только при `deleteMode="detach"`.
- `link/unlink/unlinkByOwner` допускаются только при `ownership="link"`.
- `link` обязателен при `ownership="link"`.
- Для `ownership="link"` требуется целевой resultMap (прямо в relation или через resultMap в `select`).
- `unlinkByOwner` не должен использовать параметры child; только owner и его свойства.
- `orphanRemoval` допускается только для `<collection>` при `ownership="owned"`.
- `orphanRemovalByOwner` допускается только для `<collection>` при `ownership="owned"` и требует `orphanRemoval="true"`.
- `insertOrder` допускается только при `ownership="owned"`.
- `insertBatch` допускается только для `<collection>` при `ownership="owned"`.
- `insertBatchParam` допускается только вместе с `insertBatch`.
- `insertBatch` допускается только с `resultMap` (не с `select`).
- `deleteBatch` допускается только для `<collection>` при `ownership="owned"`.
- `deleteBatchParam` допускается только вместе с `deleteBatch`.
- `deleteBatch` допускается только с `resultMap` (не с `select`).
- `deleteBatch` не допускается при `deleteMode="detach"`.
- `updateBatch` допускается только для `<collection>` при `ownership="owned"`.
- `updateBatchParam` допускается только вместе с `updateBatch`.
- `updateBatch` допускается только с `resultMap` (не с `select`).
- В одном resultMap `columnPrefix` не должен повторяться у разных association/collection (если задан).
- Если у `association/collection` нет `columnPrefix`, имена колонок целевого resultMap
  не должны пересекаться с колонками родительского resultMap.
- Эффективные имена колонок (prefix + column) должны быть уникальны по всему дереву связей.
- Если в resultMap есть association/collection, у родителя должен быть хотя бы один `<id>`.
- Для `<collection>` у целевого resultMap также должен быть хотя бы один `<id>` (для дедупликации).

Семантика:
- mapper группирует строки по `<id>` родителя.
- association/collection создается только если у целевого resultMap есть хотя бы одна ненулевая колонка,
  а все `<id>`‑колонки (если есть) не `NULL`.
- collection наполняется объектами, уникальность определяется по `<id>` целевого resultMap.
- `collectionClass` оборачивает массив в указанный класс коллекции.
- `backref` после загрузки записывает родителя в дочерний объект (через `assign`, с `set{Property}` при `setter`).
- Назначение связи также использует `assign` (`setter|reflection`) из resultMap/mapper.
- `lazy="true"` генерирует класс `{Property}Lazy`, объект/коллекция загружается при первом обращении к методам.
- Lazy‑класс наследуется от целевого класса/коллекции и создаётся без вызова конструктора (класс должен быть расширяемым).
- `ownership="owned"` помечает связь как часть агрегата; генератор строит каскад insert/delete без рантайм‑сортировки.
- `ownership="reference"` означает внешнюю ссылку без каскадов (используются только ключи/assignments).
- `ownership="link"` означает связь через отдельную таблицу; генератор использует `link/unlink/unlinkByOwner` без каскада на дочерние сущности.
- В `updateGraph` для `ownership="link"`: если задан `unlinkByOwner`, вызывается один раз перед `link`; иначе выполняются только `link`‑операции (additive).
- В `deleteGraph` для `ownership="link"`: `unlinkByOwner` (если задан) вызывается один раз; иначе `unlink` вызывается по загруженной связи.
- `deleteMode="detach"` означает, что при удалении родителя связь разрывается (обнуление FK/удаление join‑строк),
  а дочерние записи не удаляются.
- `detach` вызывает отдельный оператор для разрыва связи; оператор должен быть `<update>` или `<delete>`.
- Если `detach` использует параметры дочерней сущности, связь должна быть загружена.
- При параметрах child:
  - `<association>` вызывает оператор один раз с child.
  - `<collection>` вызывает оператор для каждого элемента.
- Без параметров child оператор вызывается один раз с параметрами owner.
- При пересечении имен свойств родителя и ребенка используй объектные параметры и `#{param.prop}`
  (например `#{user.id}`), чтобы избежать неоднозначности.
- Для параметров вида `user_id` можно задать `writeMap` у `detach`‑оператора,
  чтобы связать имя колонки с именем свойства (`column -> property`).
- `insertOrder="before"` вставляет owned‑связь до родителя; удаление выполняется в обратном порядке.
- `insertBatch` вызывает один batch‑insert для всей коллекции (без foreach по элементам);
  порядок вызова в insertGraph соответствует `insertOrder` (before → insertSelf → after).
- `deleteBatch` вызывает один batch‑delete для всей коллекции (без foreach по элементам);
  порядок вызова в deleteGraph соответствует обратному `insertOrder` (delete_before → deleteSelf → delete_after).
- `updateBatch` вызывает один batch‑update для всей коллекции (без foreach по элементам);
  порядок вызова в updateGraph соответствует `insertOrder` (before → updateSelf → after).

### association / collection с select
Используются для вложенных запросов вместо join.

```xml
<resultMap id="PostMap" type="App\Post\Post">
  <id property="id" column="post_id"/>
  <collection property="comments" select="findCommentsByPost" column="post_id"/>
</resultMap>
```

Batch‑select с chunking:
```xml
<association property="author"
             select="findUsersByIds"
             column="user_id"
             batch="true"
             batchChunk="200"/>
```

Правила:
- `select` должен ссылаться на `<select>` в этом же mapper.
- Без карты `column` `select` обязан иметь ровно один параметр.
- С картой `column` количество параметров `select` должно совпадать с числом пар, имена параметров должны совпадать.
- Для `association` результат `select` не должен быть `array/iterable`.
- Для `collection` результат `select` должен быть `array/iterable` (или `mixed`).
- При `batch="true"` используется batch‑select: `selectBatchId` (если задан) иначе `select`.
- Batch‑select обязан иметь ровно один параметр‑коллекцию; если задан `batchParam`, имя должно совпадать.
- При `batch="true"` результат batch‑select должен быть `array/iterable` (или `mixed`) и иметь `resultMap`.
- Batch‑select должен содержать все колонки из `column` или карты `column` в своём resultMap.
- При `batch="true"` с картой `column` и количеством параметров > 1 требуется `selectBatchId`.

Поведение:
- Значение берется из колонки `column` с учетом накопленного префикса.
- Для карты `column` значения берутся из колонок в карте; если хотя бы одно `NULL`, связь не грузится.
- Если значение `NULL`, то для association записывается `null`, для collection — `[]`.
- Для одинаковых ключей используется локальный кэш в рамках выполнения метода.
- Для select с resultMap и `<id>`‑колонками сгенерированный маппер использует
  identity map на уровне экземпляра (повторный select возвращает тот же объект).
- При `batch="true"` локальный кэш не используется: ключи собираются и запрос выполняется один раз.
- При `batch="true"` и `batchChunk` ключи режутся на чанки и выполняется несколько batch‑select.
- В `batch`‑режиме с картой `column` ключи передаются как массив `{param => value}` для каждого элемента.
- Для `association` в `batch`‑режиме берется первый объект из результата (или `null`).

## Unit of Work
Цель: минимальный runtime за счет генерации кода (без change‑tracking и без рантайм‑топологической сортировки).

Правила:
- Change‑tracking отключен по умолчанию; сущности регистрируются явно (`add`/`persist`/`remove`/`removeOrphans`).
- `flush()` выполняет операции в порядке `insert -> update -> orphanRemoval -> delete`; порядок внутри графа задается генератором.
- `persist()` регистрирует update для любой сущности; если есть `getId()` и id пустой — это ошибка,
  кроме случая `persistMissingId="insert"` при `idStrategy="generated"`.
- Нет неявного insert для detached; используйте `add` явно (если не включён `persistMissingId="insert"`).
- `idStrategy="generated"` допускает отсутствие id до insert; mapper обязан установить id и добавить сущность в identity map.
- `idStrategy="assigned"` требует id до insert (проверка на стороне генератора/маппера).
- `attach(entity)` регистрирует detached‑сущность в identity map; если по ключу уже есть другой объект — ошибка.
- `merge(entity)` возвращает управляемый экземпляр по ключу или регистрирует текущий.
- Для `orphanRemoval` UoW вызывает `mapper->removeOrphans(relation, items)`;
  внутри маппера это делегируется в `delete{Owner}{Relation}Orphans(iterable $items)`.
- `snapshot(entity)` сохраняет снимок полей сущности для opt‑in change‑tracking.
- `markDirty(entity, fields|null)` сравнивает с snapshot и может пропустить update; с fields обновление выполняется всегда.
  Если snapshot отсутствует — update выполняется.
- Если snapshot есть и маппер поддерживает partial‑update, `markDirty()` без fields вычисляет diff
  и вызывает update по полям (auto‑diff); если partial‑update не поддержан — выполняется полный update.
- Для snapshot должен быть сгенерирован метод `snapshot{Entity}(object $entity): array`.
- Для partial‑update UoW вызывает `update{Entity}Fields(entity, fields)` (или общий `updateFields`)
  и ожидает параметр `fields` в update‑statement (обычно используется в `<if test="fields.name">` внутри `<set>`).
- Для owned‑relations update выполняется через `updateGraph(entity, fields)`; внутри маппера
  используется `update{Entity}GraphFields`, чтобы сохранить порядок update‑graph.
- Если у маппера есть allowlist полей (см. `updateFieldsAllowlist`), `markDirty()` валидирует
  явные поля и пересекает auto‑diff со списком.
- При `optimisticLock="true"` и `versionProperty` сгенерированный маппер автоматически добавляет
  поле версии в `fields` (если оно отсутствует), поэтому вручную включать версию в список не нужно.

Пример (partial‑update):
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

```php
$uow->markDirty($user, ['email', 'name']);
$uow->flush();
```

## embeddableMap
Описание value object / композита (встраиваемой структуры).

```xml
<embeddableMap id="MoneyMap" type="App\\Money" constructor="explicit" nullIfAll="true">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" required="true" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

Атрибуты:
- id (обязательно): уникальный id внутри маппера.
- type (обязательно): класс value object.
- readAccess (опционально): стратегия чтения (как в resultMap).
- writeAccess (опционально): стратегия записи (как в resultMap).
- constructor (опционально): `auto|explicit|none` (как в resultMap).
- nullIfAll (опционально): если все поля `NULL`, вернуть `null` вместо объекта.
- nullIfAny (опционально): если хотя бы одно поле `NULL`, вернуть `null`.

Дочерние элементы:
- `<constructor>` (опционально при `constructor="explicit"`), как в resultMap.
- `<result>` с:
  - property (обязательно): имя свойства.
  - column (обязательно): имя колонки (без префикса).
  - converter / cast (опционально): как в resultMap.
  - secret (опционально): `true|false`, как в resultMap.
  - readAccess / writeAccess / assign / getter / setter (опционально): как в resultMap.
  - required (опционально): `true|false` (по умолчанию `false`) — требовать ненулевое значение.

Правила:
- `nullIfAll` и `nullIfAny` взаимоисключающие.
- `required="true"` проверяется после `nullIfAll/nullIfAny`.
- Дубли `property`/`column` недопустимы.
- `converter` и `cast` взаимоисключающие.
- `constructor="auto|explicit"` требует существующий публичный конструктор.

## propertyMap
Карты доступа к свойствам параметр‑объектов и value objects. Используются в `#{param.prop}`, `#{prop}` и в `<writeMap>`.

```xml
<propertyMap id="UserProps" type="App\User\User" access="auto">
  <property name="id" access="reflection"/>
  <property name="email" access="getter"/>
  <property name="status" access="property"/>
  <property name="createdAt" converter="App\Converter\DateTimeToUnix"/>
  <property name="uuid" cast="string"/>
</propertyMap>
```

Атрибуты:
- id (обязательно): уникальный id внутри маппера.
- type (обязательно): полное имя класса.
- access (опционально): стратегия доступа по умолчанию `auto|getter|property|reflection|method`.

Дочерние элементы:
- `<property>` с:
  - name (обязательно): имя свойства (без точек).
  - access (опционально): стратегия доступа для свойства.
  - method (обязательно при access="method"): имя метода без аргументов.
  - converter (опционально): имя класса конвертера; вызывается `to(mixed $value): mixed`.
  - secret (опционально): `true|false`, если `true` — применяет mapper-level `secretConverter`
    (если property-level `converter` не задан).
  - cast (опционально): `int|float|string|bool`,
    `strict:int|float|string|bool`,
    `class:Full\\ClassName`/`class:Full\\ClassName::method`,
    `enum:Full\\Enum`/`enum:Full\\Enum::method`.

Правила:
- `auto`: `getX()/isX()` → public property → reflection.
- `converter` и `cast` взаимоисключающие.
- `secret="true"` без property-level `converter` требует `secretConverter` на уровне `<mapper>`.
- Если `access` не указан у свойства, используется `access` карты.
- Если свойство не описано в `propertyMap`, используется `access` карты без `converter`/`cast`.
- Если `propertyMap` для типа не найден, используется `auto` без конвертеров, но при наличии
  `resultMap` для этого типа применяются его `readAccess`/field‑override (если не `mixed`).
- Для параметра‑массива читается ключ массива, `propertyMap`/конвертеры не применяются.
- `propertyMap` влияет на чтение свойств в `#{...}`, `<bind>` и `test`‑выражениях, но не на запись.
- При `access="getter|property|method"` отсутствие доступного метода/свойства приводит к runtime‑ошибке.
- `<propertyMap>` допускается только на верхнем уровне внутри `<mapper>`.
- `class:...` вызывает `new Class($value)`, `class:...::method` вызывает статический метод.

## writeMap
Карта свойств для операций записи.
Используется в `<insert>/<update>/<delete>` через атрибут `writeMap`.
SQL из `writeMap` не генерируется; карта используется только для доступа/конвертации значений.

```xml
<writeMap id="UserWrite" type="App\User\User" propertyMap="UserProps">
  <field property="id" column="id" write="never"/>
  <field property="email" column="email"/>
  <field property="status" column="status" write="update"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_" write="both"/>
</writeMap>
```

Атрибуты:
- id (обязательно): уникальный id внутри маппера.
- type (обязательно): класс объекта для записи.
- propertyMap (опционально): id `propertyMap` для доступа/конвертации свойств.

Дочерние элементы:
- `<field>` с:
  - property (обязательно): имя свойства.
  - column (обязательно): имя колонки.
  - write (опционально): `insert|update|both|never`, по умолчанию `both`.
- `<embeddable>` с:
  - property (обязательно): имя свойства в сущности.
  - map (обязательно): id `embeddableMap`.
  - columnPrefix (опционально): префикс для колонок embeddable‑карты.
  - write (опционально): `insert|update|both|never`, по умолчанию `both`.

Правила:
- `writeMap` привязывается к параметру метода типа `type`; если таких параметров несколько,
  оператор должен указать `writeParam`.
- Дубли property или column в пределах `writeMap` не допускаются.
- Поля `writeMap` и `write`‑режимы не влияют на SQL; для обычных операторов
  это декларация/валидация, а для write‑graph используются для маппинга параметров.
- Для partial‑update allowlist берётся из `writeMap` (поля с `write="update|both"`),
  если update‑оператор использует `writeMap`; иначе allowlist формируется из resultMap без id.
- `propertyMap` у `writeMap` используется только для чтения/конвертации параметра `writeParam`.
- `writeMap` не валидирует список плейсхолдеров `#{...}` в SQL.
- Для сгенерированных write‑graph методов `writeMap` может использоваться для маппинга параметров
  по имени колонки: если параметр совпадает с `column`, берется значение свойства `property`.
- `<embeddable>` разворачивает колонки из `embeddableMap` с учётом `columnPrefix`.
  `write`‑режим применяется ко всем полям embeddable‑карты.
- `<writeMap>` допускается только на верхнем уровне внутри `<mapper>`.

## criteria
Декларативные фильтры/сортировки/лимиты поверх SQL. Генерирует класс‑билдер критериев
в namespace маппера.

```xml
<criteria id="UserCriteria" resultMap="UserMap">
  <field name="id" column="id" ops="eq,in"/>
  <field name="email" column="email" ops="eq,like"/>
  <field name="status" column="status" ops="eq,in,isNull,isNotNull"/>
  <sort name="id" column="id"/>
  <sort name="email" column="email"/>
</criteria>
```

Атрибуты:
- id (обязательно): имя класса критериев (будет сгенерирован как `namespace\Id`).
- resultMap (обязательно): id resultMap, к которому относятся поля/сортировки.

Дочерние элементы:
- `<field>`:
  - name (обязательно): имя поля для API (например `id` → `whereIdEq()`).
  - column (обязательно): колонка/identifier-expression в SQL (allowlist; не arbitrary SQL).
  - ops (обязательно): список операций через запятую.
- `<sort>`:
  - name (обязательно): имя сортировки.
  - column (обязательно): колонка/identifier-expression для `ORDER BY` (allowlist; не arbitrary SQL).

Операции ops:
`eq, ne, gt, gte, lt, lte, like, in, between, isNull, isNotNull`.

Правила:
- `criteria` допускается только на верхнем уровне внутри `<mapper>`.
- `resultMap` у критериев должен существовать.
- `criteria` используется только с `<select>` и требует `resultMap`.
- В интерфейсе метод с `criteria` должен иметь параметр типа `namespace\CriteriaId`.
- `criteria` применяется после формирования SQL (включая динамический SQL),
  затем добавляется `lock` (если указан).

Семантика:
- Генерируется builder‑класс с методами `where<Field><Op>()`,
  `orderBy<Sort>Asc/Desc()`, `limit()`, `offset()`, `apply()`.
- Критерии объединяются через `AND`.

## projection
Декларативный SELECT‑лист и агрегаты с безопасной подстановкой.
Генерирует класс‑билдер проекции в namespace маппера.

```xml
<projection id="UserStatsProjection" resultMap="UserStatMap">
  <field name="status" column="status"/>
  <count name="total" column="id"/>
</projection>
```

Атрибуты:
- id (обязательно): имя класса проекции (будет сгенерирован как `namespace\Id`).
- resultMap (опционально): id resultMap, который должен соответствовать выходным колонкам.

Дочерние элементы:
- `<field>`:
  - name (обязательно): алиас результата и имя поля для API (например `status` → `selectStatus()`).
  - column (обязательно): identifier-expression в SQL (allowlist; не arbitrary SQL).
- агрегаты: `<count>`, `<sum>`, `<min>`, `<max>`, `<avg>`:
  - name (обязательно): имя алиаса (и метода `select<Name>()`).
  - column (обязательно): аргумент агрегатной функции (allowlist; можно `*` для count).

Правила:
- `projection` допускается только на верхнем уровне внутри `<mapper>`.
- Если указан `resultMap`, то:
  - он должен существовать;
  - имена `<field name>` и агрегатов должны быть замаплены в этот resultMap.
- Проекция используется только с `<select>` и требует параметр‑объект
  типа `namespace\ProjectionId` в сигнатуре метода.

Семантика:
- Генерируется builder‑класс с методами `select<Field>()`, `select<Aggregate>()`,
  `groupBy<Field>()`, `apply()`.
- `apply()` заменяет плейсхолдеры в SQL:
  - `/*projection*/` → SELECT‑лист
  - `/*groupBy*/` → `GROUP BY ...` или пустая строка
- Если выбраны и поля, и агрегаты, но не задан ни один `groupBy*` → ошибка.

## pagination
Декларативная пагинация (offset или keyset) поверх SQL. Генерирует класс‑билдер
пагинации в namespace маппера.

```xml
<pagination id="UserPage"/>

<pagination id="UserKeyset" mode="keyset">
  <field name="createdAt" column="created_at" dir="desc"/>
  <field name="id" column="id" dir="desc"/>
</pagination>
```

Атрибуты:
- id (обязательно): имя класса пагинации (будет сгенерирован как `namespace\Id`).
- mode (опционально): `offset` (по умолчанию) или `keyset`.

Правила:
- `pagination` допускается только на верхнем уровне внутри `<mapper>`.
- Используется только с `<select>`.
- В интерфейсе метод с `pagination` должен иметь параметр типа `namespace\PaginationId`.
- Для `mode="keyset"` требуется минимум один `<field>`.

Дочерние элементы (только для `mode="keyset"`):
- `<field>`:
  - name (обязательно): имя cursor‑поля и метода `after<Name>()`.
  - column (обязательно): колонка/identifier-expression для сравнения (allowlist; не arbitrary SQL).
  - dir (опционально): `asc` или `desc`, по умолчанию `asc`.

Семантика:
- Генерируется builder‑класс с методами `page()`, `limit()`, `offset()`, `apply()`.
- Для keyset также генерируются `after()` и `after<Field>()` (cursor).
- `apply()` добавляет `LIMIT`/`OFFSET` в конец SQL (если они ещё не заданы).
- Для keyset `apply()` строит `WHERE` и `ORDER BY` по полям, указанным в pagination.
- Пагинация применяется после `projection`/`criteria` и до `lock`.

## Операторы
Поддерживаемые теги:
- `<sql>`
- `<select>`
- `<insert>`
- `<update>`
- `<delete>`

Общие атрибуты:
- id (обязательно): id оператора; должен совпадать с именем метода в интерфейсе/репозитории.
- client (необязательно): имя клиента в ClientRegistry; по умолчанию "default".
- textSubstitution (опционально): разрешение `${}` для этого оператора (`raw|identifier|none`).

### Атрибуты <select>
- resultMap (опционально): id resultMap для маппинга строк в сущности.
- resultType (опционально): тип результата для скалярных/array select.
- lock (опционально): `update|share` — добавляет `FOR UPDATE` или `FOR SHARE` в конец SQL.
  Требует транзакции на уровне БД и поддерживается не всеми SQL-движками.
- lockWait (опционально): `nowait|skip_locked` — добавляет `NOWAIT` или `SKIP LOCKED`
  к `FOR UPDATE`/`FOR SHARE`. Требует `lock`.
- criteria (опционально): id `<criteria>` для фильтра/сортировки/limit/offset.
  Допускается только вместе с `resultMap`.
- projection (опционально): id `<projection>` для безопасного SELECT‑листа/агрегатов.
- pagination (опционально): id `<pagination>` для limit/offset или keyset.
- stream (опционально): `true|false`; при `true` DataAccess использует `selectStream()`,
  а метод репозитория должен возвращать `iterable` (или `mixed`).
- readOnly (опционально): `true|false`; отключает identity map/snapshot при гидрации.
- noIdentity (опционально): `true|false`; принудительно отключает identity map/snapshot.
- cacheTtl (опционально): положительное целое в секундах; включает in-memory TTL кеш результата
  для конкретного select (opt-in).
- softDelete (опционально): `true|false`; включает/выключает mapper-level soft delete для этого select.
- withDeletedParam (опционально): имя bool-параметра метода; когда `true` — soft delete условие не добавляется.
- applyGlobalFilter (опционально): `true|false`; включает/выключает mapper-level `globalFilter` (по умолчанию `true`).
- globalFilter (опционально): дополнительный фильтр на уровне select, добавляется вместе с mapper-level
  фильтром (если `applyGlobalFilter="true"`).
- applyTenantScope (опционально): `true|false`; включает/выключает mapper-level tenant policy
  (`tenantColumn/tenantParam`) для конкретного statement (по умолчанию `true`).

Ограничения:
- `stream="true"` нельзя сочетать с `resultType="array"`.
- `cacheTtl` нельзя сочетать с `stream="true"` или `lock`.
- `stream/readOnly/noIdentity` не поддерживаются для `resultMap` с relations
  (`association/collection`): для таких карт нужен обычный (буферизованный) путь.
- `softDelete="true"` требует `softDeleteColumn` на уровне `<mapper>`.
- `withDeletedParam` требует активный soft-delete policy на этом select.
- `withDeletedParam` должен ссылаться на параметр типа `bool`.
- `globalFilter` на уровне select подчиняется тем же ограничениям, что и mapper-level `globalFilter`.
- В `globalFilter` поддерживаются `#{param}` и `#{object.property}` (глубина пути только 1).
- При `applyGlobalFilter="false"` mapper-level `globalFilter` не применяется.
- При `applyTenantScope="false"` mapper-level tenant policy не применяется.
- Для select с top-level `UNION/INTERSECT/EXCEPT` auto-appended фильтры не поддерживаются
  (`policyScopeParam`, `globalFilter`, `softDelete`, `tenantScope`): фильтруй каждую ветку явно.

Пример policy:
```xml
<mapper
  namespace="App\User"
  interface="App\User\Repository"
  softDeleteColumn="deleted_at"
  globalFilter="tenant_id = #{scope.tenantId}"
>
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
  </resultMap>

  <select id="findUsers" resultMap="UserMap" withDeletedParam="withDeleted">
    SELECT id, email FROM users
  </select>

  <select id="findUsersNoGlobalFilter" resultMap="UserMap" applyGlobalFilter="false">
    SELECT id, email FROM users
  </select>

  <select id="findUsersNoSoftDelete" resultMap="UserMap" softDelete="false">
    SELECT id, email FROM users
  </select>
</mapper>
```

### Tenant policy
Mapper-level tenant policy добавляет tenant scope в CRUD‑операции без дублирования SQL.

- Для `<select>/<update>/<delete>`:
  - автоматически добавляется `WHERE ... AND tenantColumn = :tenantParam`.
- Для `<insert>`:
  - автоматически добавляются `tenantColumn` в список колонок и `:tenantParam` в список values.

Ограничения:
- `tenantColumn` и `tenantParam` должны быть заданы вместе на уровне `<mapper>`.
- `tenantParam` должен существовать в сигнатуре метода и быть scalar‑типом.
- На уровне statement можно отключить политику через `applyTenantScope="false"`.

Пример:
```xml
<mapper
  namespace="App\User"
  interface="App\User\Repository"
  tenantColumn="tenant_id"
  tenantParam="tenantId"
>
  <select id="findUsers" resultType="array">
    SELECT id, email FROM users
  </select>

  <select id="findUsersNoTenant" resultType="array" applyTenantScope="false">
    SELECT id, email FROM users
  </select>

  <insert id="insertUser">
    INSERT INTO users (id, email) VALUES (#{id}, #{email})
  </insert>
</mapper>
```

### Audit policy
Mapper-level audit policy добавляет колонки/бинды в write‑операции без дублирования SQL в каждом statement.

- Для `<insert>`:
  - `auditCreatedAtColumn`/`auditUpdatedAtColumn` -> `CURRENT_TIMESTAMP`
  - `auditCreatedByColumn`/`auditUpdatedByColumn` -> `:auditActorParam`
- Для `<update>`:
  - `auditUpdatedAtColumn` -> `CURRENT_TIMESTAMP`
  - `auditUpdatedByColumn` -> `:auditActorParam`

Ограничения:
- `auditActorParam` должен существовать в сигнатуре метода и быть scalar‑типом.
- policy применяется только к `<insert>/<update>`.

Пример:
```xml
<mapper
  namespace="App\User"
  interface="App\User\Repository"
  auditCreatedAtColumn="created_at"
  auditUpdatedAtColumn="updated_at"
  auditCreatedByColumn="created_by"
  auditUpdatedByColumn="updated_by"
  auditActorParam="actorId"
>
  <insert id="insertUser">
    INSERT INTO users (id, email) VALUES (#{id}, #{email})
  </insert>

  <update id="updateUser">
    UPDATE users SET email = #{email} WHERE id = #{id}
  </update>
</mapper>
```

### Параметры
- Используй плейсхолдеры `#{name}`, `#{param.prop}` (глубина 1) и краткую форму `#{prop}` при ровно одном объектном параметре.
- `${name}` / `${param.prop}` допускаются только при `textSubstitution` (см. ниже); это сырая подстановка текста.
- Каждое имя плейсхолдера должно совпадать с именем параметра метода; для `param.prop` свойство должно быть доступно по правилам `propertyMap` (если задан) или `auto`.
- Для плейсхолдеров поддерживаемые типы: int, float, string, bool, null; для объектов допускаются преобразования через `converter`/`cast`.
- Краткая форма `#{prop}` запрещена при нескольких объектных параметрах или конфликте с именем параметра.
- Для `collection` в `<foreach>`: array или iterable.
- Nullable допускается только как ?T или T|null.
- Union из нескольких типов запрещены; объектные параметры допускаются только для доступа к свойствам и должны иметь тип класса (или `object`).

### textSubstitution
`${}` — это подстановка текста в SQL до выполнения запроса (не bind).
Включается через `textSubstitution` у `<mapper>` или конкретного оператора.
Значение у оператора перекрывает значение `mapper`.
Применяется и к SQL внутри `<selectKey>` и `empty` у `<foreach>`.

Режимы:
- raw: подставляет строку как есть (опасно, используй только с whitelist).
- identifier: разрешает только идентификаторы/списки и безопасные выражения
  (`col`, `table.col`, `lower(col)`, `col AS alias`, `col DESC NULLS LAST`, `col1, col2 ASC`).
  В runtime действуют fail-fast лимиты (длина и глубина вложенности), чтобы не допускать parser-level DoS.
- none: запрещено (по умолчанию).

Пример:
```xml
<select id="findUsers" resultType="array" textSubstitution="identifier">
  SELECT * FROM users ORDER BY ${orderBy}
</select>
```

Полезные safe‑helpers (PHP):
```php
use Archetype\Codegen\Runtime\SqlHelper;

$orderBy = SqlHelper::orderBy(['created_at DESC', 'id']);
$cols = SqlHelper::selectList(['id', 'email']);

// user input -> allowlist key -> safe fragment
$sortKey = 'newest'; // например из query param после валидации
$orderBySafe = SqlHelper::identifierFromAllowlist($sortKey, [
  'newest' => 'created_at DESC',
  'name' => 'name ASC',
  'id' => 'id ASC',
], 'orderBy');
```
Эти функции валидируют идентификаторы так же, как режим `identifier`.
Для multi-sort ключей есть `SqlHelper::identifierListFromAllowlist([...], $map, 'orderBy')`.
При ошибке валидации message не включает raw значение целиком (чтобы не раздувать/не инжектить логи).

## SQL-фрагменты
Фрагменты объявляются через `<sql>` и вставляются через `<include>`.

```xml
<sql id="UserColumns">id, username, uuid</sql>

<select id="getUser" resultMap="UserMap">
  SELECT <include refid="UserColumns"/>
  FROM users
  WHERE id = #{id}
</select>
```

Правила:
- `<sql>` допускается только на верхнем уровне внутри `<mapper>`.
- Атрибуты `<sql>`: только `id`.
- `<include>` допускается внутри `<select>/<insert>/<update>/<delete>` и внутри `<sql>`.
- Атрибуты `<include>`: только `refid`.
- Циклические ссылки между `<sql>` запрещены.
- `<include>` может ссылаться на фрагмент, который сам содержит `<include>` (вложенные фрагменты разрешены).

Форматирование:
- Перед разбором плейсхолдеров SQL нормализуется: последовательности пробельных символов
  вне кавычек заменяются на один пробел, а строки обрезаются по краям.
- Содержимое строковых литералов в одинарных/двойных кавычках и идентификаторов в backtick
  не изменяется.

## Динамический SQL
Поддерживаются теги: `<if>`, `<choose>/<when>/<otherwise>`, `<where>`, `<set>`, `<trim>`, `<foreach>`, `<bind>`.

Пример:
```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, username, uuid
  FROM users
  <where>
    <if test="username != null and username != ''">
      AND username = #{username}
    </if>
    <if test="uuid != null">
      AND uuid = #{uuid}
    </if>
  </where>
</select>
```

Правила:
- Динамические теги допускаются внутри `<select>/<insert>/<update>/<delete>` и внутри `<sql>`.
- `<if>` требует атрибут `test`.
- `<choose>` требует хотя бы один `<when>`; `<otherwise>` — максимум один.
- `<where>` добавляет `WHERE` только если тело не пустое и удаляет ведущие `AND/OR`.
- `<set>` добавляет `SET` только если тело не пустое и удаляет ведущие/хвостовые запятые.
- `<trim>` удаляет указанные префиксы/суффиксы и добавляет prefix/suffix.
- `<foreach>` разворачивает коллекцию в SQL (например, для `IN (...)`).
- `<bind>` создаёт локальную переменную для использования в плейсхолдерах `#{...}`.
- SQL собирается на рантайме и затем нормализуется по тем же правилам пробелов.

Синтаксис `test` (минимальный):
- Идентификаторы — имена параметров метода, а также `param.prop` и краткая форма `prop` при ровно одном объектном параметре.
- Литералы: `null`, `true`, `false`, числа, строки в одинарных кавычках (`''` для пустой).
- Операторы: `==`, `!=`, `>`, `>=`, `<`, `<=`, `and`, `or`, `!`, скобки.
- Не поддерживаются глубокие property‑пути (`user.profile.id`), функции и `${...}`.
Доступ к свойствам использует те же правила, что и плейсхолдеры (`propertyMap`/`auto`).

### <trim>
Атрибуты:
- prefix (опционально): префикс, добавляется только если тело не пустое.
- suffix (опционально): суффикс, добавляется только если тело не пустое.
- prefixOverrides (опционально): список строк через `|`, удаляемых слева (регистронезависимо).
- suffixOverrides (опционально): список строк через `|`, удаляемых справа (регистронезависимо).

Правила:
- Сначала выполняются prefix/suffix overrides, затем добавляются prefix/suffix.
- Пример: prefixOverrides="AND|OR".
- `prefix/suffix/prefixOverrides/suffixOverrides` являются literal SQL токенами:
  placeholder-синтаксис `#{...}`/`${...}` в этих атрибутах не поддерживается (fail-fast).

### <foreach>
Атрибуты:
- collection (обязательно): имя параметра‑коллекции (тип `array` или `iterable`).
- item (опционально): имя элемента, по умолчанию `item`.
- index (опционально): имя индекса.
- key/value (опционально): алиасы для index/item (для map‑key/value).
- open/close/separator (опционально): обертка и разделитель.
- empty (опционально): поведение при пустой коллекции.

Правила:
- Внутри `<foreach>` доступны плейсхолдеры `#{item}` и `#{index}` (если указан).
- Допускаются плейсхолдеры `#{item.key}` (доступ к полям элемента), только для `item/value`.
- При использовании `#{item.key}` элемент коллекции должен быть массивом с соответствующим ключом
  или объектом, доступным по правилам `propertyMap`.
- `collection` считается использованным параметром даже без плейсхолдеров.
- `separator` не тримится: пробелы сохраняются. Для конструкций типа `CASE ... WHEN`
  используйте `separator=" "` чтобы не склеивать фрагменты.
- `open/close/separator` являются literal SQL токенами:
  placeholder-синтаксис `#{...}`/`${...}` в этих атрибутах не поддерживается (fail-fast).
- `empty`:
  - `skip` (по умолчанию) — ничего не добавляет.
  - `error` — выбрасывает исключение на рантайме.
  - `null` — вставляет `NULL` (с учетом open/close).
  - любое другое значение вставляется как сырой SQL фрагмент (без open/close), допускаются `#{param}` и `${param}` (если включён `textSubstitution`).
  - при `ARCHETYPE_MAPPER_FOREACH_EMPTY_BIND_ONLY=1` placeholder `${...}` в `empty` запрещён (fail-fast), использовать только `#{...}` и literal SQL.
- `empty`‑SQL может ссылаться только на параметры метода (не на локальные `item/index`).

Пример `empty` с биндами:
```xml
<foreach collection="ids" item="id" open="(" close=")" separator="," empty="(#{fallbackId})">
  #{id}
</foreach>
```

### <bind>
Атрибуты:
- name (обязательно): имя переменной.
- value (обязательно): выражение для вычисления значения.

Выражение `value`:
- поддерживает конкатенацию терминов через `+` или `.`.
- термин: строковый литерал в `'...'` (для `'` используйте `''`), число, `null`, `true`, `false`,
  идентификатор параметра/свойства или вызов функции `trim(...)` / `upper(...)`.
- идентификаторы — имена параметров метода, `param.prop`/`prop` или ранее объявленных `<bind>`.

Правила:
- имя `name` должно быть валидным идентификатором и не совпадать с параметром метода.
- bind не добавляет SQL‑текст, только значение для `#{name}`.
- bind должен быть объявлен до первого использования в SQL или в другом bind.
- В `value` допускаются `param.prop` и `prop` по тем же правилам, что и для плейсхолдеров.

Пример:
```xml
<select id="findUsers" resultMap="UserMap">
  <bind name="base" value="trim(username)"/>
  <bind name="pattern" value="'%' + upper(base) + '%'"/>
  SELECT id, username, uuid
  FROM users
  WHERE username LIKE #{pattern}
</select>
```

### Общие атрибуты для statement
Применяются к `<select>`, `<insert>`, `<update>`, `<delete>`.

Атрибуты:
- id (обязательно): имя statement.
- client (опционально): имя клиента (default — `default`).
- profile (опционально): SQL‑профиль (compile‑time).
- textSubstitution (опционально): режим `${}` (см. раздел про textSubstitution).

Правила:
- Можно иметь несколько statement с одним `id`, если у них разные `profile`.
- При генерации выбирается statement с активным профилем (`--profile`), иначе используется fallback без `profile`.
- Если активный профиль задан, но statement с этим профилем отсутствует и нет fallback — это ошибка.

### select
```xml
<select id="getUser" resultMap="UserMap" client="default">
  SELECT id, username, uuid
  FROM users
  WHERE id = #{id}
</select>
```

Атрибуты:
- resultMap (опционально): id resultMap (обязательно, если нет resultType).
- resultType (опционально): тип результата (`int`, `float`, `string`, `bool`, `array`).

Правила:
- resultType и resultMap взаимоисключающие.
- resultType="array" означает raw‑rows; return type должен быть array/iterable, `mixed` допускается (warning).
- Скалярный resultType допускает return type: тот же скаляр, array/iterable (список скаляров) или `mixed` (warning).
- При resultMap return type должен быть: тип resultMap, array/iterable (список сущностей) или `mixed` (warning).
- return type `mixed` для resultMap/скалярного resultType возвращает один результат, для resultType="array" — список строк.

Форма результата:
- Определяется типом возврата метода (одна сущность или коллекция).
- Если return type = array или iterable, возвращается список сущностей/скаляров/строк (пустой массив при отсутствии строк).
- Nullable влияет только на одиночный результат (не на коллекции).
- Если return type nullable (например, ?User), при отсутствии строк возвращается null.
- Иначе при отсутствии строк выбрасывается исключение.
- Если resultType — скаляр, возвращается скаляр или список скаляров (в зависимости от return type).
- Если resultType="array", возвращается список raw‑строк (ассоциативные массивы).

### insert
```xml
<insert id="insertUser" client="default">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})
</insert>
```

Форма результата:
- По умолчанию возвращается lastInsertId из Client::insert().
- return type управляет форматом:
  - `int|string` → lastInsertId (каст).
  - `bool` → `rowCount > 0`.
  - `mixed|array|iterable` → сырой результат клиента (ассоциативный массив).
  - `void` → ничего.
  - `null` → `null`.
- При `returning="*"` и `assignToParam` результат гидрируется в параметр; если return type не `void`,
  возвращается этот параметр.

Атрибуты для insert (шорткат без `<selectKey>`):
```xml
<insert id="insertUser" keyFromParam="uuid" keyProperty="uuid">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})
</insert>
```

Вариант Upsert (PostgreSQL):
```xml
<insert id="upsertUser" upsert="pg" upsertConflict="id" upsertUpdate="email,name">
  INSERT INTO users (id, email, name)
  VALUES (#{id}, #{email}, #{name})
</insert>
```

Вариант Upsert (MySQL/MariaDB):
```xml
<insert id="upsertUser" upsert="mysql" upsertConflict="id" upsertUpdate="email,name">
  INSERT INTO users (id, email, name)
  VALUES (#{id}, #{email}, #{name})
</insert>
```

Вариант bulk insert без UoW:
```xml
<insert id="insertUsersBulk" bulkParam="users">
  INSERT INTO users (id, email)
  VALUES (#{id}, #{email})
</insert>
```

Вариант с lastInsertId:
```xml
<insert id="insertUser" keyProperty="id">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})
</insert>
```

Вариант с RETURNING (Postgres):
```xml
<insert id="insertUser" keyProperty="id" returning="id">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})
</insert>
```

Вариант с RETURNING * и resultMap:
```xml
<insert id="insertUser" resultMap="UserMap" returning="*">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})
</insert>
```

Вариант с RETURNING * и записью в параметр:
```xml
<insert id="insertUser" resultMap="UserMap" returning="*" assignToParam="user">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})
</insert>
```

Вариант с RETURNING * без resultMap (raw row):
```xml
<insert id="insertUser" returning="*">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})
</insert>
```

Правила:
- `keyFromParam` берет значение из параметра метода.
- Если `keyFromParam` не указан и задан `keyProperty`, используется `lastInsertId`.
- `returning` добавляет `RETURNING <expr>` к insert SQL.
- `keyProperty` (опционально) задает свойство объекта, куда пишется ключ (через `assign`, т.е. `set{Property}` или reflection).
- При `keyProperty` объектный параметр не должен использоваться в SQL‑плейсхолдерах.
- `writeMap` (опционально) задает карту свойств для параметра объекта типа `writeMap.type`.
- `writeParam` (опционально) указывает параметр для `writeMap`, если есть несколько параметров типа `writeMap.type`.
- `bulkParam` (опционально): параметр `array|iterable` для bulk DML (выполнение по элементам коллекции).
- `bulkChunk` (опционально): положительное число; зарезервировано для chunk‑режима bulk (требует `bulkParam`).
- `upsert` (опционально): диалект upsert (`pg|postgres|postgresql|mysql|mariadb`).
- `upsertConflict` (опционально, только с `upsert`): список conflict‑колонок через запятую.
- `upsertUpdate` (опционально, только с `upsert`): список update‑колонок через запятую.
- `keyFromParam`/`keyProperty`/`returning` нельзя использовать, если внутри `<insert>` есть `<selectKey>`.
- `returning` нельзя комбинировать с `keyFromParam`.
- `returning` можно комбинировать с `keyProperty`, если `returning` не `*`.
- `returning` принимает одно значение (например, `id` или `table.id`) либо `*`.
- Для `returning` (скаляр) тип возврата: `int|string` или `mixed` (берётся первое поле первой строки).
- return type `mixed` для `returning="*"` допускается, но не рекомендуется (warning).
- `returning="*"`:
  - с `resultMap` возвращает сущность/коллекцию по правилам select (для `mixed` — одиночный объект);
  - без `resultMap` возвращает сырой массив (row) или список строк (для `mixed` — первая строка).
- `resultMap` для insert разрешен только при `returning="*"`.
- `returning="*"` нельзя комбинировать с `keyProperty`.
- `assignToParam` допускается только при `returning="*"` и `resultMap`, записывает результат в указанный параметр‑объект.
- При `assignToParam` return type не может быть `array`/`iterable`.
- При `assignToParam` return type должен быть `void`, тип параметра или `mixed`.
- `bulkParam` нельзя комбинировать с `returning`, `selectKey`, `keyProperty`, `keyFromParam`, `assignToParam`.
- `bulkParam` и `upsert` поддерживаются только для статического SQL (без dynamic SQL и text substitution).
- `upsert` нельзя использовать, если SQL уже содержит `ON CONFLICT`/`ON DUPLICATE KEY`.
- Для `upsert="pg"`:
  - `upsertUpdate` пустой => `DO NOTHING`.
  - `upsertUpdate` задан => `DO UPDATE SET ... EXCLUDED.col`.
- Для `upsert="mysql"`:
  - `upsertUpdate` пустой => no-op update по первой conflict‑колонке.
  - `upsertUpdate` задан => `ON DUPLICATE KEY UPDATE col = VALUES(col)`.

Raw‑mode (returning="*" без resultMap):
- Возврат типа `array` или `mixed` => первая строка (assoc array).
- Возврат типа `iterable` => список строк (array<array>).
- Если тип допускает null и строк нет — возвращается null, иначе выбрасывается исключение.

#### selectKey
Разрешен только внутри `<insert>` и только `order="AFTER"`.
Возвращает скалярное значение из отдельного SELECT или из параметра.

```xml
<insert id="insertUser">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})

  <selectKey order="AFTER" resultType="int" keyProperty="id">
    SELECT LAST_INSERT_ID()
  </selectKey>
</insert>
```

Вариант для UUID (ключ генерится в приложении):
```xml
<insert id="insertUser">
  INSERT INTO users (username, uuid)
  VALUES (#{username}, #{uuid})

  <selectKey order="AFTER" resultType="string" keyProperty="uuid" keyFromParam="uuid"/>
</insert>
```

Правила:
- `<selectKey>` допускается только внутри `<insert>`.
- Атрибуты `<selectKey>`: `order`, `resultType`, `keyProperty`, `keyFromParam`.
- `order` поддерживается только `AFTER`.
- `resultType` (опционально) поддерживает только `int` или `string` и должен совпадать с типом возврата метода.
- Тип возврата метода для selectKey: `int|string` или `mixed`.
- SQL внутри `<selectKey>` может использовать `<include>`.
- `keyFromParam` (опционально) берет значение из параметра метода; в этом случае тело `<selectKey>` должно быть пустым.
  - `keyFromParam` должен ссылаться на скалярный параметр метода.
- `keyProperty` (опционально) задает имя свойства, в которое записывается ключ через `assign`
  (через `set{Property}` при `assign="setter"`, иначе reflection).
  - Разрешены формы `property` или `param.property`.
  - При `property` целевой параметр выбирается, если в методе ровно один объектный параметр.
  - Если объектных параметров несколько, нужно использовать форму `param.property`.
  - Объектный параметр не должен использоваться в SQL-плейсхолдерах.
  - Объектный параметр должен иметь тип класса (или `object`), чтобы его можно было выбрать.
  - Дополнительные объектные параметры допускаются, но скалярные должны быть использованы в SQL.
 - `keyFromParam`/`keyProperty` требуют mapper interface (для проверки параметров).

### update
```xml
<update id="renameUser" client="default">
  UPDATE users SET username = #{username} WHERE id = #{id}
</update>
```

Атрибуты:
- writeMap (опционально): id `writeMap` для параметра объекта.
- writeParam (опционально): имя параметра для `writeMap`, если есть несколько параметров типа `writeMap.type`.
- bulkParam (опционально): параметр `array|iterable` для bulk update без UoW.
- bulkChunk (опционально): положительное число; требует `bulkParam`.
- optimisticLock (опционально): `true|false`. Если `true`, сгенерированный write‑graph
  будет проверять `rowCount` и бросать `OptimisticLockException` при `0`.
  SQL должен сам включать проверку версии (например, `WHERE id = ? AND version = ?`).
- versionProperty (опционально): имя свойства версии, которое будет увеличено в объекте
  после успешного update (например, `version = version + 1`). Требует `optimisticLock="true"`.
  Для partial‑update поле версии автоматически добавляется в `fields`.

Пример optimistic lock:
```xml
<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  SET name = #{user.name}, version = #{user.version} + 1
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

Форма результата:
- rowCount из Client::update().
- return type управляет форматом:
  - `int` → rowCount.
  - `bool` → `rowCount > 0`.
  - `mixed|array|iterable` → сырой результат клиента.
  - `void` → ничего.
  - `null` → `null`.

### delete
```xml
<delete id="deleteUser" client="default">
  DELETE FROM users WHERE id = #{id}
</delete>
```

Атрибуты:
- writeMap (опционально): id `writeMap` для параметра объекта.
- writeParam (опционально): имя параметра для `writeMap`, если есть несколько параметров типа `writeMap.type`.
- bulkParam (опционально): параметр `array|iterable` для bulk delete без UoW.
- bulkChunk (опционально): положительное число; требует `bulkParam`.

Форма результата:
- rowCount из Client::delete().
- return type управляет форматом:
  - `int` → rowCount.
  - `bool` → `rowCount > 0`.
  - `mixed|array|iterable` → сырой результат клиента.
  - `void` → ничего.
  - `null` → `null`.

## Ошибки валидации
Генерация должна падать, если:
- select без resultMap и resultType.
- resultMap id не найден.
- propertyMap id не найден.
- writeMap id не найден.
- Плейсхолдер не соответствует имени параметра метода или доступному свойству объекта.
- `<include>` ссылается на неизвестный `<sql>` id.
- Обнаружен цикл в `<include>`.
- Обнаружен цикл в resultMap/association/collection.
- Обнаружены коллизии эффективных имен колонок в дереве resultMap.
- Повторяется `columnPrefix` у sibling‑relations в одном resultMap.
- У association/collection одновременно указаны `resultMap` и `select` или не указано ничего.
- `select` в association/collection указан без `column`.
- `batch` указан без `select`.
- `selectBatchId`/`batchParam` указаны без `batch="true"`.
- `batchChunk` указан без batch‑select и без owned batch‑операций.
- `lazy="true"` использован без `select`, без `resultMap` у select, или target resultMap содержит relations.
- Неверный формат карты `column` или дублируется параметр.
- `select` в association/collection ссылается на неизвестный оператор или не `<select>`.
- `select` в association/collection без карты `column` имеет количество параметров отличное от 1.
- Карта `column` не совпадает с параметрами `select` или содержит неизвестный параметр.
- `batch` с картой `column` и количеством параметров > 1 без `selectBatchId`.
- `select` для association возвращает `array/iterable`, а для collection не возвращает `array/iterable`.
- `detach` используется без `deleteMode="detach"` или `ownership="owned"`.
- `detach` ссылается на неизвестный оператор или оператор не `<update>/<delete>`.
- `bulkChunk` указан без `bulkParam`.
- `bulkParam` используется с dynamic SQL/text substitution.
- `bulk`‑placeholder не ссылается на параметр метода или поле элемента `bulkParam`.
- `upsertConflict/upsertUpdate` указаны без `upsert`.
- `upsert` использован с dynamic SQL или с уже существующим conflict clause в SQL.
- Обнаружен цикл в owned‑relations.
- `batch`‑select не возвращает `array/iterable` или не имеет `resultMap`.
- `batch`‑select не содержит колонку из `column`/карты `column` в своём resultMap.
- `batch`‑select имеет количество параметров отличное от 1 или не совпадает с `batchParam`.
- `batch`‑select имеет параметр с типом не `array/iterable` в интерфейсе.
- `updateBatch` указан без `resultMap` или вместе с `select`.
- `updateBatch` указан не для `<collection>` или без `ownership="owned"`.
- `updateBatchParam` указан без `updateBatch`.
- `updateBatch` ссылается на неизвестный оператор или оператор не `<update>`.
- `updateBatch` имеет количество параметров отличное от 1 или не совпадает с `updateBatchParam`.
- `updateBatch` имеет параметр с типом не `array/iterable` в интерфейсе.
- `insertBatch` указан без `resultMap` или вместе с `select`.
- `insertBatch` указан не для `<collection>` или без `ownership="owned"`.
- `insertBatchParam` указан без `insertBatch`.
- `insertBatch` ссылается на неизвестный оператор или оператор не `<insert>`.
- `insertBatch` имеет количество параметров отличное от 1 или не совпадает с `insertBatchParam`.
- `insertBatch` имеет параметр с типом не `array/iterable` в интерфейсе.
- `deleteBatch` указан без `resultMap` или вместе с `select`.
- `deleteBatch` указан не для `<collection>` или без `ownership="owned"`.
- `deleteBatchParam` указан без `deleteBatch`.
- `deleteBatch` ссылается на неизвестный оператор или оператор не `<delete>`.
- `deleteBatch` имеет количество параметров отличное от 1 или не совпадает с `deleteBatchParam`.
- `deleteBatch` имеет параметр с типом не `array/iterable` в интерфейсе.
- `deleteBatch` указан при `deleteMode="detach"`.
- Есть неподдерживаемый тег или атрибут.
- Дублируется property или column в resultMap.
- В resultMap одновременно указаны `converter` и `cast`.
- `secret="true"` указан без mapper-level `secretConverter` и без field/property-level `converter`.
- В resultMap указан неподдерживаемый `cast`.
- Дублируется property в propertyMap.
- Дублируется property или column в writeMap.
- В propertyMap указан `access="method"` без `method`.
- В propertyMap одновременно указаны `converter` и `cast`.
- В propertyMap указан неподдерживаемый `cast`.
- writeMap ссылается на неизвестный propertyMap.
- writeMap не может быть привязан к параметру метода (нет параметра нужного типа).
- writeMap неоднозначен (несколько параметров нужного типа) и не указан `writeParam`.
- `writeParam` указан, но параметр не найден или не совпадает по типу с `writeMap.type`.
- `writeParam` указан без `writeMap`.
- `<if>` без `test` или с некорректным `test`.
- `<choose>` без `<when>` или с несколькими `<otherwise>`.
- `test` ссылается на неизвестный параметр или свойство.
- `<foreach>` без `collection` или с некорректным идентификатором `item/index`.
- `collection` в `<foreach>` не соответствует параметру метода или имеет неподдерживаемый тип.
- `<foreach>` использует одновременно `item` и `value` или `index` и `key`.
- `#{...}`/`${...}` используются в static dynamic-атрибутах
  (`trim.prefix/suffix/prefixOverrides/suffixOverrides`, `foreach.open/close/separator`).
- Плейсхолдер с property‑путем имеет глубину > 1.
- `#{param.prop}` использован для неизвестного или скалярного параметра.
- `#{item.prop}` используется вне `<foreach>`.
- `#{prop}` используется при неоднозначности (несколько объектных параметров или конфликт с именем параметра).
- `globalFilter` пустой, содержит `;`, использует `${}` или использует `:param` вместо `#{param}`.
- `globalFilter` использует property-путь глубже одного уровня.
- Top-level `UNION/INTERSECT/EXCEPT` используется вместе с auto-appended filters
  (`policyScopeParam`, `globalFilter`, `softDelete`, `tenantScope`) в `<select>`.
- `tenantColumn` и `tenantParam` заданы не вместе.
- `tenantParam` ссылается на неизвестный или не-scalar параметр метода.
- `withDeletedParam` указан, но soft-delete policy для select не активен.
- `withDeletedParam` ссылается на неизвестный или не-`bool` параметр.
- `softDelete="true"` указан в select без mapper-level `softDeleteColumn`.
- `auditCreatedByColumn/auditUpdatedByColumn` указаны без `auditActorParam`.
- `auditActorParam` указан без `auditCreatedByColumn/auditUpdatedByColumn`.
- `auditActorParam` ссылается на неизвестный или не-scalar параметр метода.
- `${}` используется без textSubstitution (включая SQL в `<selectKey>` и `empty` у `<foreach>`).
- `<selectKey>` используется вне `<insert>`.
- `<selectKey>` с order отличным от AFTER.
- `<selectKey>` resultType не поддерживается или не совпадает с return type метода.
- `<selectKey keyFromParam>` задан, но тело `<selectKey>` не пустое.
- `<selectKey keyFromParam>` ссылается на неизвестный или нескалярный параметр.
- `keyFromParam`/`keyProperty` указаны на `<insert>` вместе с `<selectKey>`.
- `returning` используется вне `<insert>` или вместе с `<selectKey>`.
- `returning` используется вместе с `keyFromParam`.
- `returning` имеет некорректный формат или SQL уже содержит RETURNING.
- `resultMap` указан у `<insert>` без `returning="*"`.
- `returning="*"` указан вместе с `keyProperty`.
- `assignToParam` используется без `returning="*"` или без `resultMap`.
- `assignToParam` ссылается на неизвестный или не объектный параметр.
- `assignToParam` задан, но return type не `void`, не тип параметра и не `mixed`.
- `returning="*"` без resultMap, но тип возврата не `array`/`iterable`/`mixed`.
- `keyProperty` указан, но его невозможно разрешить (нет объектного параметра или неоднозначность).

## Ожидания от генератора
- Выходная раскладка - PSR-0.
- Сущности простые; гидраторы устанавливают свойства через bound-closures.
