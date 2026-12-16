# Batch-select и N+1

`batch="true"` для relation с `select` уменьшает количество запросов при загрузке связей.

## Что решает batch-select

Проблема при relation с обычным `select`:

- 1 запрос на основной список;
- + отдельные relation-запросы по каждому ключу.

С `batch="true"` mapper:

- собирает ключи relation;
- делает один batch-select (или несколько по `batchChunk`);
- распределяет результат по owner-объектам.

## Когда применять

`batch="true"` имеет смысл, когда relation грузится через `select`, и вы читаете список owner-объектов:

- Любые списки “100+ строк”, где у каждой строки есть связь (автор, счетчик, статус, справочник по id).
- Экран “таблица + колонка из связанной сущности”, где `JOIN` делать тяжело или неудобно.
- Сценарии, где `JOIN` размножает строки (один ко многим), и вы не хотите таскать дубликаты данных по сети.

Когда лучше не использовать:
- Когда связь почти всегда нужна и данных мало: проще и быстрее `JOIN`.
- Когда связь нужна редко: лучше `fetchProfile` или отдельный query-метод, чем “ленивые” догрузки в произвольном месте.

## Базовая настройка

Задайте типы результатов в интерфейсе. Здесь оба запроса возвращают списки. Класс `App\Post\Post` содержит поля `id`, `title` и `author` типа `?App\User\User`. У пользователя есть `id` и `username`.

```php
namespace App\Queries\Basic;

interface Queries
{
    public function posts(): array;
    public function findUsersByIds(array $ids): array;
}
```

```xml
<mapper namespace="App\Queries\Basic" classPrefix="Post" interface="App\Queries\Basic\Queries">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="user_id"/>
    <result property="username" column="username"/>
  </resultMap>

  <resultMap id="PostMap" type="App\Post\Post">
    <id property="id" column="id"/>
    <result property="title" column="title"/>
    <association property="author"
                 select="findUsersByIds"
                 column="user_id"
                 batch="true"/>
  </resultMap>

  <select id="posts" resultMap="PostMap">
    SELECT id, title, user_id FROM posts ORDER BY id
  </select>

  <select id="findUsersByIds" resultMap="UserMap">
    SELECT id AS user_id, username
    FROM users
    WHERE id IN
    <foreach collection="ids" item="id" open="(" close=")" separator=",">
      #{id}
    </foreach>
  </select>
</mapper>
```

`batch` работает и для `<association>`, и для `<collection>` (если relation задан через `select`).

## Требования parser

### Для связи с `batch="true"`

- `batch` допустим только для relation с `select`.
- `column` обязателен (`column="user_id"` или map `column="{...}"`).
- `lazy="true"` вместе с `batch="true"` запрещён.

### Для пакетного запроса

- `selectBatchId` (если указан) должен указывать на `<select>`.
- return type batch-select: `array|iterable` (или `mixed`).
- batch-select обязан иметь `resultMap`.
- Метод пакетной загрузки принимает только список ключей. Правило учитывает параметры, которые добавляют фильтры. Если для связи нужен арендатор, включите его в составной ключ и ограничьте выборку по всем его частям.
- если задан `batchParam`, batch-select должен использовать только этот параметр.
- если `batchParam` не задан, parser берёт единственный параметр batch-select автоматически.
- при наличии `interface` параметр batch-select должен быть `array|iterable`.

### Для ключевых колонок

Пакетный запрос должен вернуть все столбцы ключа из `column` под теми же именами, что и основной запрос. Укажите их в `resultMap` пакетного запроса. Для полей `embeddable` учитывается `columnPrefix`. Например, для `column="region"` при префиксе `owner_` итоговое имя столбца — `owner_region`.

### Форма элемента в `foreach`

При одном столбце маппер передаёт плоский список, например `[7, 9]`. Для `column="user_id"` и `column="{ids=user_id}"` с параметром `ids` используйте `item="id"` и `#{id}`. Попытка привязать `#{id.user_id}` приведёт к ошибке разбора.

## Составные ключи

При нескольких столбцах маппер передаёт список именованных массивов, например `[['id' => 7, 'tenantId' => 3]]`. Имена элементов задаёт левая часть каждой пары в `column`. Обращайтесь к ним по имени, например `#{key.tenantId}`. Парсер проверяет прямые привязки элементов в `foreach`, включая вложенные условия.

В следующем примере `id` пользователя уникален только внутри арендатора. Объявите оба поля идентификатора в `UserMap` и верните их в основном запросе. Для пакетной загрузки нужен отдельный `selectBatchId`.

Добавьте поле `tenantId` в `App\User\User`.

```php
namespace App\Queries\Scoped;

interface Queries
{
    public function posts(): array;
    public function findUserByIdAndTenant(int $id, int $tenantId): ?\App\User\User;
    public function findUsersByIdAndTenant(array $keys): array;
}
```

```xml
<mapper namespace="App\Queries\Scoped" classPrefix="Post" interface="App\Queries\Scoped\Queries">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="user_id"/>
    <id property="tenantId" column="tenant_id"/>
    <result property="username" column="username"/>
  </resultMap>

  <resultMap id="PostMap" type="App\Post\Post">
    <id property="id" column="id"/>
    <result property="title" column="title"/>
    <association property="author"
                 select="findUserByIdAndTenant"
                 selectBatchId="findUsersByIdAndTenant"
                 batch="true"
                 batchParam="keys"
                 column="{id=user_id, tenantId=tenant_id}"/>
  </resultMap>

  <select id="posts" resultMap="PostMap">
    SELECT id, title, user_id, tenant_id FROM posts ORDER BY id
  </select>

  <select id="findUserByIdAndTenant" resultMap="UserMap">
    SELECT u.id AS user_id, u.tenant_id AS tenant_id, u.username
    FROM users u
    WHERE u.id = #{id} AND u.tenant_id = #{tenantId}
  </select>

  <select id="findUsersByIdAndTenant" resultMap="UserMap">
    SELECT u.id AS user_id, u.tenant_id AS tenant_id, u.username
    FROM users u
    WHERE (u.id, u.tenant_id) IN
    <foreach collection="keys" item="key" open="(" close=")" separator=",">
      (#{key.id}, #{key.tenantId})
    </foreach>
  </select>
</mapper>
```

Метод `findUserByIdAndTenant` получает значения `id` и `tenantId` отдельно. Метод `findUsersByIdAndTenant` получает только `keys`.

## batchChunk

`batchChunk` ограничивает размер одного batch-вызова:

```xml
<association property="author"
             select="findUsersByIds"
             column="user_id"
             batch="true"
             batchChunk="200"/>
```

Правила:

- значение должно быть положительным целым;
- для select-batch работает и на `<association>`, и на `<collection>`;
- `batchChunk` без batch-операции (ни `batch="true"`, ни write-batch атрибутов) -> parse error.

## Как работает runtime

Общая схема для relation batch:

1. Во время гидрации owner-объектов mapper накапливает ключи relation.
2. Выполняет batch-select (с учётом `batchChunk`, если задан).
3. Группирует полученные child-объекты по relation key.
4. Назначает:
   - для `<association>` — первый элемент группы (или `null`);
   - для `<collection>` — всю группу (или пустую коллекцию).

Нюансы:

- компоненты составного ключа сравниваются в порядке параметров одиночного запроса. В строковых ключах сохраняются значимые ведущие нули.
- для `collectionClass` результат коллекции оборачивается через `CollectionHelper::build(...)`;
- при `backref` mapper проставляет обратную ссылку на owner.

## Заметки по безопасности

### N+1 и нагрузка

Batch-select решает N+1 по запросам, но не отменяет контроль объёма.
Если ключей очень много, один гигантский `IN (...)` может стать проблемой по:
- времени выполнения запроса;
- лимитам драйвера/БД;
- размеру SQL и плану выполнения.

Практика: почти всегда задавайте `batchChunk` (например `100..1000`) и измеряйте.

### Мульти-тенантность и scoping

Если данные разделены по tenant/scope, не используйте batch “только по id”.
Для этого и существует composite `column="{...}"` + `selectBatchId`: вы явно добавляете tenantId в ключ.

## Batch-операции для owned-коллекций (write-graph)

`batchChunk` и batch-атрибуты используются не только в relation-select, но и в write-graph для `ownership="owned"` + `<collection>`.

Доступные атрибуты:

- `insertBatch` / `insertBatchParam`
- `updateBatch` / `updateBatchParam`
- `deleteBatch` / `deleteBatchParam`
- `detachBatch` / `detachBatchParam`
- `batchChunk`

Пример:

```xml
<collection property="projects"
            resultMap="ProjectMap"
            columnPrefix="project_"
            ownership="owned"
            insertBatch="insertProjectsBatch"
            updateBatch="updateProjectsBatch"
            deleteBatch="deleteProjectsBatch"
            batchChunk="1000"/>
```

Ключевые ограничения:

- batch DML-атрибуты разрешены только для `ownership="owned"` + `<collection>`;
- укажите целевой `resultMap` на самой коллекции. Его можно использовать вместе с `select`, который возвращает тот же тип;
- `detachBatch` используется только с `deleteMode="detach"`.

Для `insertBatch` ключ каждого дочернего объекта должен быть известен до
вставки. Один возвращённый ключ нельзя распределить между строками.
Если у целевой карты или хотя бы одного варианта `discriminator` задано
`idStrategy="generated"`, используйте отдельную вставку для каждого объекта.
Маппер проверяет класс, наличие ID и смену ключа управляемого объекта до
отправки порции. Внутри одной порции вставки или обновления ID должны быть
уникальны. Для отката уже отправленных порций нужна общая транзакция.

После вставки маппер регистрирует каждый объект и его снимок. При обновлении
он исключает устаревший экземпляр с тем же ключом. Для простого `CASE` по ID
генератор определяет, какие поля можно пометить записанными. Например, здесь
в снимке изменится только `name`.

```xml
<update id="updateProjectsBatch">
  UPDATE projects
  <set>
    name = CASE id
    <foreach collection="items" item="project" separator=" ">
      WHEN #{project.id} THEN #{project.name}
    </foreach>
    END
  </set>
  WHERE id IN
  <foreach collection="items" item="project" open="(" close=")" separator=",">
    #{project.id}
  </foreach>
</update>
```

Для вычисления вроде `UPPER(#{project.name})`, дополнительного фильтра или
другой формы SQL маппер исключает затронутые объекты и снимки из сессии.
Перечитайте строки перед следующей правкой. Если в том же `flush()` ожидает
автоматическое обновление исключённого объекта, ORM прерывает запись,
чтобы сохранить результат вычисления. В стандартном транзакционном режиме
вся операция откатывается.

## Сравнение подходов

| Подход | Запросов на связи | Риск N+1 | Когда лучше |
|--------|-------------------|:--------:|-------------|
| `select` без batch | до N | Да | маленькие выборки |
| `select` + `batch="true"` | 1..ceil(N/chunk) | Нет | списки со связями |
| JOIN (`resultMap`) | 0 дополнительных | Нет | когда связь нужна всегда |
| `lazy="true"` | 0..N (по факту доступа) | Возможен | когда связь читается редко |

## См. также

- [Маппинг отношений](association-mapping.md)
- [Ленивая загрузка](lazy-loading.md)
- [Unit of Work](unit-of-work.md)
- [Главная](../index.md)
