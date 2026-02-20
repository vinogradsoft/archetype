# 💾 Кэширование

Statement cache, Identity Map и OPcache — встроенные механизмы кэширования.

---

## 📋 Содержание

1. [Statement cache](#-statement-cache)
2. [Identity Map как кэш](#-identity-map-как-кэш)
3. [OPcache для сгенерированного кода](#-opcache-для-сгенерированного-кода)

---

## 🗃️ Statement cache

PDO-клиент кэширует подготовленные `PDOStatement` для повторного использования. Это исключает повторный `prepare()` для одинаковых запросов.

### Настройка

```php
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
    'statement_cache_size' => 256,  // Количество кэшированных statement
]);
```

### Параметры

| Параметр | Тип | По умолчанию | Описание |
|----------|-----|:---:|----------|
| `statement_cache_size` | int | 128 | Максимальное количество кэшированных statement |
| `statement_cache` | bool | true | Включить/выключить кэш |

### Как работает

1. При первом выполнении запроса вызывается `PDO::prepare($sql)`
2. Результат (`PDOStatement`) сохраняется в кэш по ключу SQL-строки
3. При повторном выполнении того же SQL — берётся из кэша
4. Если кэш переполнен — вытесняется самый редко используемый statement

### Отключение

```php
$clients->registerPdoPg('default', [
    // ...
    'statement_cache' => false,
]);
```

Или задать нулевой размер:

```php
'statement_cache_size' => 0,
```

### Когда увеличивать

- Приложение использует много разных SQL-запросов
- Длительные процессы (workers, демоны)
- Высокая нагрузка на БД (экономия на `prepare`)

---

## 🗺️ Identity Map как кэш

[SharedIdentityMap](identity-map.md) работает как кэш первого уровня — если сущность уже загружена, повторный SELECT возвращает тот же объект без повторной гидрации.

```php
$user = $mapper->getUser(1);  // SELECT + гидрация + кэш
$same = $mapper->getUser(1);  // Из Identity Map (без SQL)
```

### Область действия

Identity Map живёт в пределах `MapperRegistry`. Для HTTP-приложений рекомендуется создавать новый `MapperRegistry` на каждый запрос.

### Очистка

```php
$mapperRegistry->getIdentityMap()->clear();
```

---

## ⚡ OPcache для сгенерированного кода

Сгенерированные классы — обычные PHP-файлы. OPcache кэширует их скомпилированный байткод.

### Рекомендуемая настройка

```ini
opcache.enable=1
opcache.validate_timestamps=0    ; В production не проверять файлы
opcache.max_accelerated_files=10000
opcache.memory_consumption=128
```

### Preloading (PHP 8.4+)

Для максимальной производительности — preload сгенерированных файлов:

```php
// preload.php
$dir = __DIR__ . '/var/generated';
$files = glob($dir . '/**/*.php');
foreach ($files as $file) {
    opcache_compile_file($file);
}
```

```ini
opcache.preload=/path/to/preload.php
opcache.preload_user=www-data
```

> 💡 При `validate_timestamps=0` после перегенерации кода нужно перезапустить PHP-FPM.

---

## 🔗 См. также

- [Identity Map](identity-map.md) — SharedIdentityMap
- [Установка](installation.md) — настройка OPcache
- [Оптимизация производительности](performance.md) — общие рекомендации
- [Главная](../index.md) — навигация
