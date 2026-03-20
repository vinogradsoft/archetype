# 🧊 L2 cache

Archetype рассматривает second-level cache как generated contract, а не как runtime-эвристику.
Parser и codegen заранее фиксируют region names, key shape и invalidation path, а runtime только исполняет уже принятые решения.

Эта страница описывает сам feature contract: XML-атрибуты, runtime API, стратегии, ограничения и diagnostics.
За bootstrap, CLI, rollout и distributed caveats отвечает отдельный guide:
[L2 Cache: ops, bootstrap и rollout](l2-cache-ops.md).

---

## Коротко

- Shared L2 (между PHP-процессами) появляется только если вы передаёте `L2CacheFactory` с shared backend-ом (Redis/Memcached) при создании маппера.
- `cacheTtl` даёт query cache: без `L2CacheFactory` он локальный в `DataAccess`, с `L2CacheFactory` переезжает в shared `query region` + `timestamp region`.
- `cacheUsage` на `<resultMap>` включает entity cache, `cacheUsage` на `<collection select="...">` включает collection cache.
- Если в XML маппера включён хоть один cache-механизм, codegen добавляет `\Archetype\Cache\L2CacheApi` к итоговому `...Mapper.php`: можно вывести declared regions и вручную сделать eviction.

## 📋 Содержание

1. [Что входит в L2](#-что-входит-в-l2)
2. [Когда использовать](#-когда-использовать)
3. [Query cache через `cacheTtl`](#-query-cache-через-cachettl)
4. [Entity cache на `resultMap`](#-entity-cache-на-resultmap)
5. [Collection cache на relation](#-collection-cache-на-relation)
6. [Стратегии `cacheUsage`](#-стратегии-cacheusage)
7. [Lifetime и backend wiring](#-lifetime-и-backend-wiring)
8. [Runtime API и diagnostics](#-runtime-api-и-diagnostics)
9. [Fail-fast правила и ограничения](#-fail-fast-правила-и-ограничения)

---

## 🚀 Быстрый старт

1. Включите cache в XML:
   - query cache: добавьте `cacheTtl` на нужный `<select>`;
   - entity cache: добавьте `cacheUsage` на `resultMap` (обязательно должен быть хотя бы один `<id>`);
   - collection cache: добавьте `cacheUsage` на `<collection select="...">`.
2. Перегенерируйте код.
3. Если нужен shared backend, создавайте маппер с `L2CacheFactory`:

```php
$factory = new \Archetype\Cache\RedisL2CacheFactory(
    $redis,
    new \Archetype\Cache\RegionsConfiguration(defaultLifetime: 60),
);

$logger = new \Archetype\Cache\StatisticsCacheLogger();
$mapper = \App\Mapper\UserRegistry::create($clients, $factory, $logger);
```

Мини-проверка: вызовите `queryCacheRegions()/entityCacheRegions()/collectionCacheRegions()` или используйте CLI `bin/archetype l2-cache` из [ops guide](l2-cache-ops.md).

---

## 🧱 Что входит в L2

В Archetype L2 состоит из четырёх region kinds:

1. `entity region`
2. `collection region`
3. `query region`
4. `timestamp region`

И трёх usage strategies:

1. `read_only`
2. `nonstrict_read_write`
3. `read_write`

Практически это выглядит так:

| Слой | Как включается | Что кеширует | Shared между worker-ами |
|------|----------------|--------------|--------------------------|
| Query cache | `<select cacheTtl="...">` | результат select по `(region + sql + bind)` | да, если передан `L2CacheFactory`; иначе локально в `DataAccess` |
| Entity cache | `<resultMap cacheUsage="...">` | entity rows по canonical id key | да, если backend shared |
| Collection cache | `<collection select="..." cacheUsage="...">` | canonical `ids[] + meta` по relation key | да, если backend shared |
| Identity Map (L1) | автоматически | PHP-объекты внутри одного `MapperRegistry` | нет |

Важно:

- `cacheTtl` не образует “вторую” отдельную фичу рядом с L2. При наличии `L2CacheFactory` тот же query cache начинает работать через shared `query region` + `timestamp region`.
- если в XML маппера включён хотя бы один cache-механизм (`cacheTtl`, entity cache на `resultMap` или поддержанный collection cache), codegen добавляет интерфейс `\Archetype\Cache\L2CacheApi` к итоговому `...Mapper.php`.
- это единый public API для introspection, diagnostics и ручного eviction: какие именно методы реально полезны, зависит от того, какой cache включён в этом маппере.
- L1 (`SharedIdentityMap`) и L2 решают разные задачи и не заменяют друг друга.

Термины:

- `region` - именованный “сегмент” кэша (lifetime/evict считаются на уровне region).
- `shared backend` - один storage на несколько PHP-процессов (обычно Redis/Memcached). `Array` backend не shared.
- `evict` - инвалидация: удаление key или region-level invalidation (в зависимости от kind/strategy).

---

## ✅ Когда использовать

Используйте L2, когда:

- есть read-mostly hot path, который повторяется между request/job/worker;
- нужен reuse не только внутри одного `MapperRegistry`, но и между процессами;
- cache contract можно выразить явно через `resultMap`, relation `select` и known query regions;
- устраивает explicit region model и selective eviction вместо “магического” глобального cache.

Не включайте L2 автоматически:

- для highly-volatile данных без read locality;
- для relation paths, где invalidation сложнее выгоды;
- для данных с жёсткими consistency требованиями, если вы не готовы к `read_write`;
- если реальную нагрузку уже закрывают L1 и локальный query cache.

Компромиссы:

- плюсы: меньше повторных read-ов, reuse между worker-ами, explicit manual eviction, per-region lifetime;
- минусы: нужно явно проектировать regions/strategies, следить за stale-window и не прятать плохой read-model за кэш.

---

## ⚡ Query cache через `cacheTtl`

Query cache включается на уровне конкретного `<select>`:

```xml
<select id="findUsersCached"
        resultType="array"
        cacheTtl="30"
        cacheRegion="users.list"
        cacheMode="normal">
  SELECT id, username, uuid
  FROM users
  WHERE username = #{username}
</select>

<update id="renameUser" cacheEvictRegions="users.list">
  UPDATE users
  SET username = #{username}
  WHERE id = #{id}
</update>
```

Что важно:

- `cacheTtl` обязателен; без него `cacheRegion` и `cacheMode` запрещены.
- если `cacheRegion` не задан, по умолчанию берётся namespace маппера.
- `cacheTtl` нельзя сочетать с `stream="true"` и `lock="..."`.
- `cacheEvictRegions` может ссылаться только на query regions, реально объявленные в этом маппере.
- `cacheEvict="false"` отключает automatic invalidation для конкретного DML statement.

`cacheMode` поддерживает четыре режима:

| Режим | Поведение |
|------|-----------|
| `normal` | читать из cache и писать обратно свежий результат |
| `get` | только читать из cache, не записывать свежий результат |
| `put` | не читать из cache, но записывать свежий результат |
| `refresh` | форсировать DB read и обновить cache entry |

Parser нормализует алиасы вроде `MODE_GET` и case/hyphen-варианты, но в документации используйте канонические lower-case значения.

Dual-mode поведение:

- без `L2CacheFactory` query cache остаётся локальным внутри generated `DataAccess`;
- с `L2CacheFactory` тот же `cacheTtl` переключается на `query region` и использует `timestamp region` для invalidation;
- при backend failure read path деградирует к DB, а write path не должен ломать commit.

Lifetime для query region:

- сначала Archetype спрашивает `L2CacheFactory->getRegionsConfiguration()->getLifetime($region)`;
- если explicit region lifetime не задан или равен `0`, используется statement-level `cacheTtl`.

---

## 👤 Entity cache на `resultMap`

Entity cache объявляется на `resultMap`:

```xml
<resultMap
    id="UserMap"
    type="App\Entity\User"
    insert="insertUser"
    update="updateUser"
    delete="deleteUser"
    cacheUsage="nonstrict_read_write"
    cacheRegion="users.entity"
>
  <id property="id" column="id"/>
  <result property="name" column="name"/>
</resultMap>
```

Правила:

- `cacheUsage` задаёт стратегию: `read_only`, `nonstrict_read_write`, `read_write`.
- `cacheRegion` опционален; если его нет, parser использует FQCN из `type`.
- cached `resultMap` обязан иметь хотя бы один `<id>`.
- single-column id в runtime API можно передавать как scalar.
- composite id нужно передавать как associative array по canonical id column names.

Runtime semantics:

- generated safe by-id read path делает read-through в entity region;
- при miss идёт DB fallback, затем cache put;
- write path синхронизирует или evict-ит entity entry после commit в зависимости от `cacheUsage`;
- optimistic locking и post-commit semantics уже встроены в generated flow, а не оставлены на ручной пользовательский код.

Lifetime для entity cache берётся из `RegionsConfiguration`.
XML-атрибута TTL на `resultMap` нет.

---

## 📚 Collection cache на relation

Канонический relation-cache surface в Archetype сейчас представлен cached collection paths.
Он объявляется на relation с `select="..."`:

```xml
<resultMap
    id="CommentMap"
    type="App\Entity\Comment"
    cacheUsage="nonstrict_read_write"
    cacheRegion="comments.entity"
>
  <id property="id" column="id"/>
  <result property="postId" column="post_id"/>
  <result property="body" column="body"/>
</resultMap>

<resultMap id="PostMap" type="App\Entity\Post">
  <id property="id" column="post_id"/>
  <result property="title" column="post_title"/>
  <collection
      property="comments"
      select="findCommentsByPost"
      column="post_id"
      cacheUsage="read_only"
      cacheRegion="posts.comments"
  />
</resultMap>

<select id="findCommentsByPost" resultMap="CommentMap">
  SELECT id, post_id, body
  FROM comments
  WHERE post_id = #{postId}
  ORDER BY id
</select>
```

Что важно:

- `cacheRegion` опционален; если его нет, parser использует `OwnerType.property`.
- public/runtime relation id для API и CLI имеет вид `OwnerType::property`.
- `containsCollection()` и `evictCollection()` принимают params по canonical именам select-параметров, а generated mapper сам нормализует их в declared `paramOrder`.
- eager, batch и lazy collection load path умеют работать с cached collection contract.

Contract target resultMap:

- target `resultMap` может содержать nested relations, только если они сами выражены через `select="..."`;
- row-joined nested target relations (`resultMap`/`columnPrefix` fanout внутри cached target) reject-ятся parser/codegen-ом заранее;
- collection entry хранит canonical `ids[] + meta`, а не full rows; дальнейшая гидрация идёт через entity L2 и/или deterministic static by-id `<select>` plan.

Write/invalidation contract:

- planner вычисляет support shape до emission, а не “впервые посреди рендера”;
- unsupported mutation/invalidation shapes reject-ятся на codegen-time;
- write path не должен тихо деградировать в ad-hoc relation eviction, если контракт нельзя восстановить детерминированно.

Практическая рекомендация:

- кешируйте collection relations только там, где relation key и invalidation path можно восстановить явно и стабильно.

---

## 🧭 Стратегии `cacheUsage`

| Стратегия | Когда использовать | Нюанс |
|-----------|--------------------|-------|
| `read_only` | почти неизменяемые справочники и reference data | минимальная стратегия, без lock-capable semantics |
| `nonstrict_read_write` | read-mostly данные, где допустимо короткое stale-window | проще и дешевле, чем `read_write` |
| `read_write` | реально конкурентные write-сценарии с повышенными требованиями к консистентности | entity/collection region обязан implement `ConcurrentRegion` |

Built-in `ArrayL2CacheFactory`, `RedisL2CacheFactory` и `MemcachedL2CacheFactory` дают канонические region реализации для этих стратегий:

- `entity` и `collection` используют concurrent-capable region types;
- `query` остаётся non-locking;
- `timestamp` отвечает только за query-region invalidation.

---

## ⏱️ Lifetime и backend wiring

Все L2 lifetime-решения сходятся в `\Archetype\Cache\RegionsConfiguration`:

```php
use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use App\Mapper\UserRegistry;

$factory = new ArrayL2CacheFactory(
    new RegionsConfiguration(
        defaultLifetime: 60,
        lifetimes: [
            'users.entity' => 300,
            'posts.comments' => 120,
            'users.list' => 30,
        ],
    ),
);

$logger = new StatisticsCacheLogger();
$mapper = UserRegistry::create($clients, $factory, $logger);
```

Lifetime policy:

- query cache: explicit lifetime из `RegionsConfiguration(region)`, иначе fallback на `cacheTtl`;
- entity cache: lifetime только из `RegionsConfiguration`;
- collection cache: lifetime только из `RegionsConfiguration`;
- `defaultLifetime=0` означает “без TTL-expire, пока region/version не инвалидирован”.

Built-in backend factories:

- `\Archetype\Cache\ArrayL2CacheFactory`
- `\Archetype\Cache\RedisL2CacheFactory`
- `\Archetype\Cache\MemcachedL2CacheFactory`

Operational bootstrap, multi-mapper runtime и rollout strategy описаны в [ops guide](l2-cache-ops.md).

---

## 🛠️ Runtime API и diagnostics

Если codegen увидел в XML этого маппера хотя бы один cache-механизм, итоговый `...Mapper.php` implements `\Archetype\Cache\L2CacheApi`.
Это один общий public surface, а не три разных интерфейса под query/entity/collection cache.

Примеры:

- query-only mapper: рабочими будут query-методы, а entity/collection-методы вернут пустой результат;
- entity-only mapper: рабочими будут entity-методы, а query/collection-часть останется пустой;
- mapper с несколькими cache-видами даст один объединённый API.

Пример использования:

```php
if ($mapper instanceof \Archetype\Cache\L2CacheApi) {
    $mapper->containsEntity(App\Entity\User::class, 1);
    $mapper->evictEntityRegion(App\Entity\User::class);

    $mapper->containsCollection(App\Entity\Post::class . '::comments', ['postId' => 42]);
    $mapper->evictCollection(App\Entity\Post::class . '::comments', ['postId' => 42]);

    $mapper->queryCacheRegions();
    $mapper->evictQueryRegions(['users.list']);
    $mapper->evictAllRegions();
}
```

API surface разделён на три части:

- entity: `containsEntity()`, `evictEntity()`, `evictEntityRegion()`, `entityCacheRegions()`;
- collection: `containsCollection()`, `evictCollection()`, `evictCollectionRegion()`, `collectionCacheRegions()`;
- query: `queryCacheRegions()`, `evictQueryRegions()`, `evictAllRegions()`.

Для diagnostics:

```php
$summary = (new \Archetype\Cache\L2CacheDiagnostics(
    $mapper,
    $factory,
    $logger,
))->summary();
```

`L2CacheDiagnostics` агрегирует:

- declared regions и их `kinds`;
- configured lifetime и факт explicit override;
- totals/per-region counters: `hits`, `misses`, `puts`, `evictions`, `regionEvictions`;
- `hitRate`.

Если нужно объединить несколько mapper-ов в один runtime surface, используйте `\Archetype\Cache\L2CacheRuntime`.
Именно на этом контракте работает CLI-команда `php bin/archetype l2-cache ...`.

---

## ⚠️ Fail-fast правила и ограничения

Archetype намеренно режет слабые или двусмысленные L2-shapes заранее:

- `cacheRegion` без `cacheUsage` на `resultMap`/relation запрещён;
- `cacheRegion` и `cacheMode` на `<select>` запрещены без `cacheTtl`;
- cached `resultMap` без `<id>` запрещён;
- cached collection contract рассчитан на `collection select` path, а не на row-joined nested fanout;
- `read_write` требует `ConcurrentRegion` для entity/collection region;
- backend failure обрабатывается как `no-retry + degrade`: read path уходит в DB fallback, write path не должен ронять бизнес-операцию.

Отдельно помните:

- L1 и L2 могут одновременно вернуть данные из разных слоёв жизни; stale object в текущем `MapperRegistry` не лечится region eviction-ом задним числом.
- L2 не должен маскировать плохую модель чтения. Если запрос не детерминирован, лучше оставить его без cache, чем добавлять “примерно подходящий” region.

---

## 🔗 См. также

- [Кэширование](caching.md)
- [L2 Cache: ops, bootstrap и rollout](l2-cache-ops.md)
- [CLI-команды](cli-reference.md)
- [Маппинг отношений](association-mapping.md)
- [Identity Map](identity-map.md)
- [Главная](../index.md)
