# 📌 Ограничения

Что Archetype не поддерживает, известные ограничения и обходные пути.

---

## 📋 Содержание

1. [Архитектурные ограничения](#-архитектурные-ограничения)
2. [XML и маппинг](#-xml-и-маппинг)
3. [Запросы и SQL](#-запросы-и-sql)
4. [Unit of Work](#-unit-of-work)
5. [Производительность](#-производительность)

---

## 🏗️ Архитектурные ограничения

### Нет маппинга через аннотации/атрибуты

Archetype использует только XML для описания маппинга. PHP-атрибуты или doc-комментарии не поддерживаются.

**Почему:** XML позволяет полностью отделить маппинг от доменных классов, обеспечивая чистоту сущностей.

### Требуется этап генерации кода

Каждое изменение XML-маппера требует повторного запуска `codegen`. Это отличается от ORM с runtime-reflection.

**Обходной путь:** настройте file watcher или добавьте codegen в CI pipeline.

### Нет автоматической генерации схемы из сущностей

Archetype не создаёт таблицы по PHP-классам. Вы пишете SQL-миграции вручную.

**Почему:** Полный контроль над схемой важнее для production-приложений.

**Есть:** `schema export` и `schema diff` для сравнения схем и генерации миграций.

---

## 📝 XML и маппинг

### Нет вложенных discriminator

Discriminator в дочернем resultMap не поддерживается:

```xml
<!-- НЕ ПОДДЕРЖИВАЕТСЯ -->
<resultMap id="AnimalMap" type="App\Animal">
  <discriminator column="type">
    <case value="dog" resultMap="DogMap"/>  <!-- DogMap не может иметь свой discriminator -->
  </discriminator>
</resultMap>
```

### Один resultMap — один discriminator

Один resultMap не может использоваться в нескольких discriminator одновременно.

### converter и cast взаимоисключающие

Нельзя указать оба атрибута на одном элементе:

```xml
<!-- ОШИБКА -->
<result property="price" column="price" cast="int" converter="App\Converter\Price"/>
```

### nullIfAll и nullIfAny взаимоисключающие

В `<embeddableMap>` нельзя указать оба:

```xml
<!-- ОШИБКА -->
<embeddableMap id="MoneyMap" type="App\Money" nullIfAll="true" nullIfAny="true"/>
```

---

## 🔎 Запросы и SQL

### Нет Query Builder

Archetype не предоставляет fluent API для построения произвольных SQL-запросов. Запросы пишутся в XML.

**Альтернатива:** динамический SQL (`<if>`, `<choose>`, `<foreach>`) и Criteria для типовых фильтров.

### Динамический SQL не валидируется полностью

`diagnostics` не может полностью проверить SQL с `<if>`, `<foreach>` и другими динамическими элементами — выдаёт warning.

### textSubstitution не работает с prepared statements

`${...}` вставляется в SQL **до** prepare. Это означает:

- Каждая уникальная подстановка создаёт новый prepared statement
- Statement cache менее эффективен при частых изменениях

### Только PostgreSQL и MySQL

Поддерживаются:
- PostgreSQL (через `pdo_pgsql`)
- MySQL/MariaDB (через `pdo_mysql`)

Другие СУБД (SQLite, Oracle, SQL Server) не поддерживаются.

---

## 🔄 Unit of Work

### Нет прозрачного dirty-tracking без API UoW

UoW не перехватывает изменения сущности “сам по себе” (без вызовов API).
Нужно явно вызвать:
- `add()` — для новых сущностей
- `persist()` — для обновления
- `remove()` — для удаления
- Или `snapshot()` + `markDirty()` для opt-in auto-diff

### Нет каскадных операций для reference-связей

Каскады (insert/update/delete) работают только для `ownership="owned"`. Для `reference` нужно управлять связанными сущностями вручную.

### Порядок flush фиксирован

```
1. INSERT (в порядке add)
2. UPDATE (в порядке persist)
3. DELETE (в порядке remove)
```

Для межагрегатных зависимостей используйте `AggregateOrder`.

---

## ⚡ Производительность

### Lazy loading и public-свойства

Lazy-прокси перехватывает только вызовы методов. Прямой доступ к public-свойствам **не перехватывается**:

```php
// Не сработает — свойство прочитается без загрузки
echo $user->profile->bio;

// Сработает — метод вызовет __lazyLoad()
echo $user->profile->getBio();
```

### Statement cache — LRU

При переполнении кэша вытесняются наименее используемые statement. Для приложений с сотнями уникальных запросов рекомендуется увеличить `statement_cache_size`.

### Identity Map — нет TTL

Identity Map не имеет срока жизни записей. В долгоживущих процессах может расти неограниченно.

**Решение:** периодически вызывать `$identityMap->clear()`.

---

## 🔗 См. также

- [Архитектура](architecture.md) — принципы проектирования
- [Ленивая загрузка](lazy-loading.md) — ограничения прокси
- [Кэширование](caching.md) — statement cache
- [Главная](../index.md) — навигация
