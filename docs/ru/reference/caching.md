# Кэширование

В Archetype есть несколько уровней кэширования с разной областью жизни:

1. PDO statement cache (на уровне клиента БД).
2. Query/result cache (`cacheTtl`) для `<select>`.
3. L2 cache (`entity` / `collection` / `query` / `timestamp` regions).
4. Identity Map (на уровне `MapperRegistry`).
5. OPcache (на уровне PHP runtime).

## Когда применять

- PDO statement cache: почти всегда (это “дешёвый” буст для повторяющихся запросов).
- Query/result cache (`cacheTtl`): дорогие SELECT, которые часто повторяются. Без `L2CacheFactory` он локальный, с `L2CacheFactory` становится shared query region.
- L2 cache: shared read-mostly entity/collection/query paths, где нужен reuse между mapper instances / workers и явный region contract.
- Identity Map: по умолчанию внутри одного `MapperRegistry` (обычно один HTTP-request).
- OPcache: production-окружение.

## PDO statement cache

`PdoClient` кеширует подготовленные `PDOStatement` по SQL-строке, чтобы не делать повторный `prepare()`.

### Настройка

```php
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
    'statement_cache_size' => 256,
]);
```

### Параметры

| Параметр | Тип | По умолчанию | Описание |
|----------|-----|:---:|----------|
| `statement_cache_size` | `int` | `128` | Размер cache (`>= 0`) |
| `statement_cache` | `bool` | `true` | Быстрый флаг on/off |

### Поведение

- Ключ кеша включает SQL и для `pdo_mysql` учитывает [типы параметров](configuration.md#pdo-параметры).
  В кеше остаются только свободные выражения.
- Один и тот же [набор именованных ключей](configuration.md#pdo-параметры)
  можно передавать в разном порядке. Клиент привязывает значения заново.
- При переполнении первым вытесняется выражение, которое раньше остальных
  вернулось в [кеш клиента](performance.md#1-statement-cache-pdo-client).

Отключение:

```php
$clients->registerPdoPg('default', [
    // ...
    'statement_cache' => false,
]);
```

или

```php
$params['statement_cache_size'] = 0;
$clients->registerPdoPg('default', $params);
```

## Query/result cache (`cacheTtl`)

Query/result cache включается на уровне конкретного `<select>`:

```xml
<select id="findActiveUsers" resultMap="UserMap" cacheTtl="30">
  SELECT id, name, email FROM users WHERE active = true
</select>
```

`cacheTtl`:
- положительное целое число (секунды);
- кеширует строки по имени клиента, региону, SQL и значениям параметров.

### Ограничения парсера

`cacheTtl` нельзя сочетать с:
- `stream="true"`;
- `lock="..."` / `lockWait="..."`.

Если на `<select>` дополнительно указаны:

- `cacheRegion`, то переопределяется имя query region;
- `cacheMode`, то меняется режим `normal|get|put|refresh`.

### Область жизни и режим работы

Без `L2CacheFactory` кеш живёт в экземпляре `DataAccess`. Чтобы переиспользовать результаты между мапперами, передайте общую фабрику. Для нескольких процессов нужно общее хранилище, например Redis или Memcached.

Во время транзакции запросы этого клиента обходят кеш даже в режиме `refresh`. Уже загруженные объекты по-прежнему могут вернуться из Identity Map.

### Инвалидация

По умолчанию запись сбрасывает все регионы запросов маппера. `cacheEvictRegions="users.list, users.detail"` ограничивает сброс перечисленными регионами. Их нужно объявить через `cacheTtl` в том же маппере. `cacheEvict="false"` отключает автоматический сброс для этой операции.

При открытой транзакции изменения кеша вступают в силу после внешнего коммита. Вне транзакции успешные элементы `bulkParam` могут сохраниться до ошибки на следующем элементе. В этом случае ORM сбрасывает кеш и передаёт ошибку вызывающему коду. Если вся пачка должна записаться атомарно, выполняйте её в [транзакции](transactions.md) на одном соединении.

Подробности о сроках хранения, метках и точках сохранения приведены в [справочнике L2](l2-cache.md).

## Заметки по безопасности

- Query/result cache живёт дольше одного SQL-вызова: локально в памяти `DataAccess` или в shared backend-е, если передан `L2CacheFactory`. Для персональных/секретных данных включайте его только когда scope действительно входит в SQL/bind contract.
- Ключ cache зависит от итогового `sql` и `bind`. Это значит:
  - если вы добавляете ограничения доступа через policy/tenant scope (SQL и/или bind), они автоматически участвуют в ключе;
  - если вы случайно “забыли” фильтры доступа в запросе, кэш это не исправит и может закрепить ошибку.
- Не используйте `cacheTtl` для запросов с `FOR UPDATE/SHARE`: это запрещено парсером, чтобы кэш не ломал семантику блокировок.

## L2 cache

Archetype поддерживает generated L2 cache с явной region model и каноническим runtime API.

Главное:

- если в XML маппера включён хотя бы один cache-механизм (`cacheTtl`, entity cache или поддержанный collection cache), codegen добавляет интерфейс `\Archetype\Cache\L2CacheApi` к итоговому `...Mapper.php`;
- backend wiring приходит через `\Archetype\Cache\L2CacheFactory`;
- built-in factories: `ArrayL2CacheFactory`, `RedisL2CacheFactory`, `MemcachedL2CacheFactory`;
- query cache через `cacheTtl` тоже входит в этот L2 surface, если mapper создан с `L2CacheFactory`;
- public API умеет explicit `contains/evict` по entity/collection и query-region eviction/listing;
- backend failure не должен ломать основной read/write flow: generated code деградирует к DB / write path.

Подробный contract, XML-примеры, `cacheUsage`, lifetime policy, runtime API и ограничения собраны отдельно:
[L2 cache](l2-cache.md).

За bootstrap, CLI eviction, rollout и distributed caveats отвечает:
[L2 Cache: ops, bootstrap и rollout](l2-cache-ops.md).

## Identity Map как L1-кэш

`SharedIdentityMap` возвращает тот же объект по тому же ключу сущности внутри одного `MapperRegistry`.

```php
$user = $mapper->getUser(1);  // SQL + hydration
$same = $mapper->getUser(1);  // тот же объект из Identity Map
```

Рекомендация для HTTP:
- создавайте новый `MapperRegistry` на каждый запрос.

Очистка:

```php
$mapperRegistry->getIdentityMap()->clear();
```

## OPcache для сгенерированного кода

Сгенерированные классы Archetype - обычные PHP-файлы, OPcache ускоряет их загрузку.

```ini
opcache.enable=1
opcache.validate_timestamps=0
opcache.max_accelerated_files=10000
opcache.memory_consumption=128
```

Для production при `opcache.validate_timestamps=0` после перегенерации кода перезапускайте PHP-FPM.

## См. также

- [Identity Map](identity-map.md)
- [L2 cache](l2-cache.md)
- [L2 Cache: ops, bootstrap и rollout](l2-cache-ops.md)
- [Расширенная конфигурация](configuration.md)
- [Оптимизация производительности](performance.md)
- [Главная](../index.md)
