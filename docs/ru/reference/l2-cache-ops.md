# 🧊 L2 Cache: ops, bootstrap и rollout

Практический reference для запуска, наблюдения и rollout L2 cache в Archetype.

Этот документ не дублирует XML-спецификацию и не заменяет CLI reference:
- общий обзор уровней cache: [Кэширование](caching.md)
- feature contract L2: [L2 cache](l2-cache.md)
- CLI surface: [CLI-команды](cli-reference.md)

Для benchmark/guard сценариев есть отдельный surface:
- локально: `php benchmarks/bench-l2.php`, `php benchmarks/bench-l2-compare.php`, `php benchmarks/perf-l2-guard.php --record|--smoke`
- в CI: workflow job `L2 Bench Smoke` автоматически гоняет counter-based smoke guard против Postgres/Redis/Memcached и smoke-прогон compare lane с Doctrine на `array` backend

---

## Что именно есть в L2

Archetype L2 состоит из четырёх region types:

1. `entity region`
2. `collection region`
3. `query region`
4. `timestamp region`

И трёх usage strategies:

1. `read_only`
2. `nonstrict_read_write`
3. `read_write`

Если в XML маппера включён хотя бы один cache-механизм (`cacheTtl`, entity cache или поддержанный collection cache), codegen добавляет интерфейс `\Archetype\Cache\L2CacheApi` к итоговому `...Mapper.php`.
Runtime/backend wiring при этом приходит извне через `\Archetype\Cache\L2CacheFactory`.

---

## Bootstrap contract для CLI

`bin/archetype l2-cache` не пытается угадывать DI-контейнер приложения. Вместо этого ему передаётся явный bootstrap:

```php
<?php
declare(strict_types=1);

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\L2CacheRuntime;
use Archetype\Cache\RegionsConfiguration;
use App\Mapper\UserMapperRegistry;
use App\Mapper\PostMapperRegistry;
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();
// ... register db clients ...

$factory = new ArrayL2CacheFactory(
    new RegionsConfiguration(
        defaultLifetime: 60,
        lifetimes: [
            'users.entity' => 300,
            'posts.comments' => 120,
            'users.list' => 30,
        ]
    )
);

$runtime = new L2CacheRuntime();
$runtime->register('users', UserMapperRegistry::create($clients, $factory));
$runtime->register('posts', PostMapperRegistry::create($clients, $factory));

return $runtime;
```

Допустимы два return shape:

1. `\Archetype\Cache\L2CacheRuntime`
2. один cache-enabled mapper, который implements `\Archetype\Cache\L2CacheApi`

Если bootstrap возвращает что-то ещё, `l2-cache` завершится ошибкой.

---

## Поддержанные backend-ы

### In-memory / dev

`Archetype\Cache\ArrayL2CacheFactory`

Когда использовать:
- локальная разработка
- unit/integration tests
- single-process runtime

Свойства:
- versioned region invalidation
- `ConcurrentRegion` для entity/collection
- `TimestampRegion`
- не shared между PHP processes

### Redis

`Archetype\Cache\RedisL2CacheFactory`

Когда использовать:
- shared L2 cache между PHP workers
- production/staging с несколькими processes/containers

Требования:
- `ext-redis`
- заранее сконфигурированный и авторизованный `\Redis` client

Пример:

```php
$redis = new Redis();
$redis->connect('redis', 6379, 1.0);
$redis->auth($_ENV['REDIS_PASSWORD']);

$factory = new \Archetype\Cache\RedisL2CacheFactory(
    $redis,
    new \Archetype\Cache\RegionsConfiguration(defaultLifetime: 60)
);
```

### Memcached

`Archetype\Cache\MemcachedL2CacheFactory`

Когда использовать:
- shared cache без persistence
- read-heavy scenarios с простым operational model

Требования:
- `ext-memcached`
- заранее сконфигурированный `\Memcached` client

Пример:

```php
$memcached = new Memcached();
$memcached->addServer('memcached', 11211);

$factory = new \Archetype\Cache\MemcachedL2CacheFactory(
    $memcached,
    new \Archetype\Cache\RegionsConfiguration(defaultLifetime: 60)
);
```

---

## Общая backend-модель

Все canonical backend-ы используют один и тот же runtime contract:

1. region invalidation через versioned namespace, а не через global flush
2. unified key-space (`entity` / `collection` / `query` / `timestamp` не пересекаются даже при одинаковом region name)
3. unified payload serialization для values
4. `ConcurrentRegion` только для entity/collection
5. query cache остаётся non-locking

Это важно операционно:
- `evictAll()` в L2 region не означает `FLUSHALL` / `flush_all` backend-а
- разные мапперы/region kinds не должны инвалидировать друг друга случайно
- переключение `Array -> Redis -> Memcached` не меняет generated cache semantics

---

## Что оператор может делать через CLI

```bash
php bin/archetype l2-cache --bootstrap var/l2-cache.php
php bin/archetype l2-cache --bootstrap var/l2-cache.php --list
php bin/archetype l2-cache --bootstrap var/l2-cache.php --mapper users --evict-query-region users.list
php bin/archetype l2-cache --bootstrap var/l2-cache.php --evict-entity-region App\\Entity\\User
php bin/archetype l2-cache --bootstrap var/l2-cache.php --evict-collection-region App\\Entity\\Post::comments
php bin/archetype l2-cache --bootstrap var/l2-cache.php --evict-all --json
```

CLI умеет:

1. summary declared regions + lifetimes + hit-rate
2. list selected runtime entries
3. manual eviction:
   - entity region by type
   - collection region by relation id
   - query region by name
   - all declared regions

---

## Rollout strategy

Рекомендуемый rollout:

1. Начать с query cache и `READ_ONLY` entity/collection cache на стабильных read-mostly данных.
2. Затем включать `NONSTRICT_READ_WRITE` там, где краткое stale-window приемлемо.
3. `READ_WRITE` оставлять только для тех entity/relations, где нужен lock-capable region и есть понятный write profile.
4. Включать cache явно по mapper metadata, а не глобальным “магическим” switch.
5. На rollout держать под рукой `l2-cache --evict-*` и per-region metrics.

Практически это означает:

1. задавайте `cacheUsage` и `cacheRegion` только там, где ожидаете реальную выгоду
2. не включайте L2 сразу на все `resultMap`/relations
3. сначала проверьте hit-rate, затем расширяйте coverage

### Release checklist

Перед выкладкой L2 в новую область:

1. прогоните `benchmarks/bench-l2.php` на том backend-е, который реально пойдёт в rollout
2. для entity hot-key path сравните `benchmarks/bench-l2-compare.php` с Doctrine lane, если это migration/competitive scenario
3. зафиксируйте expected regions/lifetimes через `bin/archetype l2-cache --bootstrap ... --list`
4. заранее подготовьте команды selective eviction для entity/collection/query regions, которые пойдут в первую волну rollout
5. убедитесь, что backend timeouts/auth/connect policy заданы в bootstrap явно, а не зависят от неявных defaults

### Rollback playbook

Если rollout даёт неожиданный stale-read churn или backend pressure:

1. selective rollback:
   - `bin/archetype l2-cache --bootstrap ... --evict-query-region users.list`
   - `bin/archetype l2-cache --bootstrap ... --evict-collection-region App\\Entity\\Post::comments`
   - `bin/archetype l2-cache --bootstrap ... --evict-entity-region App\\Entity\\User`
2. broad rollback:
   - `bin/archetype l2-cache --bootstrap ... --evict-all`
3. config rollback:
   - снять `cacheUsage`/`cacheRegion` с конкретного `resultMap` или relation и перегенерировать mapper
4. backend rollback:
   - временно переключить bootstrap на `ArrayL2CacheFactory` или передать `null`, если нужна полная остановка shared L2 без удаления generated code

Практическое правило:

1. сначала evict, потом убирайте metadata
2. сначала выключайте самые churn-heavy regions, а не весь L2 сразу
3. не делайте backend-wide destructive flush, если достаточно region-level eviction

---

## Distributed caveats

### L1 и L2 решают разные задачи

- `SharedIdentityMap` остаётся L1 внутри `MapperRegistry`
- L2 shared между mapper instances / workers только если backend shared (`Redis`/`Memcached`)

Если объект уже живёт в L1 текущего request, L2 на этот read path может вообще не понадобиться.

### Backend failure = best-effort cache, не отказ бизнес-операции

Generated mapper заворачивает L2 read/store/evict path в `try/catch (\Throwable)` и деградирует к DB / основному write flow.

Следствие:
- business read/write не должен падать только из-за L2 backend problem
- при отказе backend-а консистентность cache становится best-effort до восстановления backend-а

### Memcached/Redis client policy задаётся снаружи

Таймауты, auth, server list, retry/connect policy задаются при создании `\Redis` / `\Memcached` клиента в bootstrap.
CLI/runtime не подменяет эти политики.

### `evictAll()` не очищает весь backend

L2 region eviction реализован через region version bump.
Это intentional behavior:
- безопаснее для shared backend
- не затрагивает чужие namespace
- не требует destructive backend-wide flush

---

## Что мониторить

Минимальный operational набор:

1. aggregate hit-rate
2. per-region hit/miss ratio
3. `puts`, `evictions`, `regionEvictions`
4. unusual growth query regions
5. rollback/manual eviction events на rollout

Если у региона низкий hit-rate и высокий eviction churn, его обычно лучше выключить или пересмотреть lifetime/usage.

---

## Когда не надо включать L2

Не включайте L2 автоматически:

1. для highly-volatile data без read locality
2. для relation paths, где invalidation сложнее выгоды
3. для данных с чувствительными consistency требованиями, если вы не готовы к `READ_WRITE`
4. для mapper-ов, где L1 и query/result cache уже закрывают реальную нагрузку

---

## См. также

- [Кэширование](caching.md)
- [L2 cache](l2-cache.md)
- [CLI-команды](cli-reference.md)
- [Диагностика и валидация](diagnostics.md)
- [Оптимизация производительности](performance.md)
- [Reference index](README.md)
