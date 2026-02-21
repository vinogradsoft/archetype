# 💾 Кэширование

В Archetype есть несколько уровней кэширования с разной областью жизни:

1. PDO statement cache (на уровне клиента БД).
2. Result cache (`cacheTtl`) для `<select>` (на уровне сгенерированного DataAccess).
3. Identity Map (на уровне `MapperRegistry`).
4. OPcache (на уровне PHP runtime).

---

## 📋 Содержание

1. [PDO statement cache](#-pdo-statement-cache)
2. [Result cache (`cacheTtl`)](#-result-cache-cachettl)
3. [Identity Map как L1-кэш](#-identity-map-как-l1-кэш)
4. [OPcache для сгенерированного кода](#-opcache-для-сгенерированного-кода)

---

## 🗃️ PDO statement cache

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

- Ключ cache: SQL-строка.
- При попадании в cache используется уже подготовленный statement.
- Вытеснение происходит по internal usage-счётчику (least-used).

Отключение:

```php
$clients->registerPdoPg('default', [
    // ...
    'statement_cache' => false,
]);
```

или

```php
'statement_cache_size' => 0,
```

---

## ⚡ Result cache (`cacheTtl`)

Result cache включается на уровне конкретного `<select>`:

```xml
<select id="findActiveUsers" resultMap="UserMap" cacheTtl="30">
  SELECT id, name, email FROM users WHERE active = true
</select>
```

`cacheTtl`:
- положительное целое число (секунды);
- кеширует итоговый массив rows по ключу `(sql + bind)`.

### Ограничения парсера

`cacheTtl` нельзя сочетать с:
- `stream="true"`;
- `lock="..."` / `lockWait="..."`.

### Область жизни

- Кэш хранится в сгенерированном DataAccess-классе в памяти PHP-процесса.
- Это не Redis и не общий process-wide кэш между разными экземплярами.
- Обычно живёт столько, сколько живёт экземпляр маппера/DataAccess.

### Инвалидация

Если у маппера включён хотя бы один `cacheTtl`, то после любого DML statement этого маппера (`insert/update/delete`, включая bulk) result cache очищается целиком.

Важно:
- инвалидация локальна для конкретного DataAccess маппера;
- кэш другого маппера не очищается автоматически.

---

## 🗺️ Identity Map как L1-кэш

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

---

## 🚀 OPcache для сгенерированного кода

Сгенерированные классы Archetype - обычные PHP-файлы, OPcache ускоряет их загрузку.

```ini
opcache.enable=1
opcache.validate_timestamps=0
opcache.max_accelerated_files=10000
opcache.memory_consumption=128
```

Для production при `opcache.validate_timestamps=0` после перегенерации кода перезапускайте PHP-FPM.

---

## 🔗 См. также

- [Identity Map](identity-map.md)
- [Расширенная конфигурация](configuration.md)
- [Оптимизация производительности](performance.md)
- [Главная](../index.md)
