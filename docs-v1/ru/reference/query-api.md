# 🔎 Criteria, Projection, Pagination

Декларативные фильтры, агрегаты и пагинация поверх SQL-запросов с генерацией типизированных билдеров.

---

## 📋 Содержание

1. [Criteria — фильтрация и сортировка](#-criteria--фильтрация-и-сортировка)
2. [Projection — SELECT-лист и агрегаты](#-projection--select-лист-и-агрегаты)
3. [Pagination — постраничная навигация](#-pagination--постраничная-навигация)
4. [Порядок применения](#-порядок-применения)

---

## 🔍 Criteria — фильтрация и сортировка

### XML-описание

```xml
<criteria id="UserCriteria" resultMap="UserMap">
  <field name="id" column="id" ops="eq,in"/>
  <field name="email" column="email" ops="eq,like"/>
  <field name="status" column="status" ops="eq,in,isNull,isNotNull"/>
  <sort name="id" column="id"/>
  <sort name="email" column="email"/>
</criteria>
```

### Атрибуты criteria

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `id` | ✅ | Имя сгенерированного класса |
| `resultMap` | ✅ | ID resultMap для проверки полей |

### field

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `name` | ✅ | Имя поля для API |
| `column` | ✅ | Колонка в SQL |
| `ops` | ✅ | Список операций через запятую |

### Доступные операции (ops)

| Операция | Сгенерированный метод | SQL |
|----------|----------------------|-----|
| `eq` | `whereIdEq($value)` | `id = ?` |
| `ne` | `whereIdNe($value)` | `id != ?` |
| `gt` | `whereIdGt($value)` | `id > ?` |
| `gte` | `whereIdGte($value)` | `id >= ?` |
| `lt` | `whereIdLt($value)` | `id < ?` |
| `lte` | `whereIdLte($value)` | `id <= ?` |
| `like` | `whereEmailLike($value)` | `email LIKE ?` |
| `in` | `whereIdIn($values)` | `id IN (?, ?, ...)` |
| `between` | `whereIdBetween($from, $to)` | `id BETWEEN ? AND ?` |
| `isNull` | `whereStatusIsNull()` | `status IS NULL` |
| `isNotNull` | `whereStatusIsNotNull()` | `status IS NOT NULL` |

### sort

| Атрибут | Описание |
|---------|----------|
| `name` | Имя сортировки |
| `column` | Колонка для `ORDER BY` |

Сгенерированные методы: `orderByIdAsc()`, `orderByIdDesc()`.

### Использование в select

```xml
<select id="findUsers" resultMap="UserMap" criteria="UserCriteria">
  SELECT id, email, name, status FROM users
</select>
```

Интерфейс:

```php
interface Repository
{
    /** @return User[] */
    public function findUsers(UserCriteria $criteria): array;
}
```

Использование:

```php
$criteria = new UserCriteria();
$criteria->whereStatusEq('active');
$criteria->whereEmailLike('%@example.com');
$criteria->orderByIdDesc();
$criteria->limit(10);
$criteria->offset(20);

$users = $userMapper->findUsers($criteria);
```

> 💡 Критерии объединяются через `AND`.

---

## 📊 Projection — SELECT-лист и агрегаты

### XML-описание

```xml
<projection id="UserStatsProjection" resultMap="UserStatMap">
  <field name="status" column="status"/>
  <count name="total" column="id"/>
  <sum name="totalScore" column="score"/>
  <avg name="avgScore" column="score"/>
  <min name="minScore" column="score"/>
  <max name="maxScore" column="score"/>
</projection>
```

### Атрибуты projection

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `id` | ✅ | Имя сгенерированного класса |
| `resultMap` | | ID resultMap для проверки колонок |

### Элементы

| Элемент | Атрибуты | Сгенерированный метод |
|---------|----------|----------------------|
| `<field>` | `name`, `column` | `selectStatus()` |
| `<count>` | `name`, `column` | `selectTotal()` — `COUNT(id)` |
| `<sum>` | `name`, `column` | `selectTotalScore()` — `SUM(score)` |
| `<avg>` | `name`, `column` | `selectAvgScore()` — `AVG(score)` |
| `<min>` | `name`, `column` | `selectMinScore()` — `MIN(score)` |
| `<max>` | `name`, `column` | `selectMaxScore()` — `MAX(score)` |

### Использование в select

```xml
<select id="getUserStats" resultMap="UserStatMap" projection="UserStatsProjection">
  SELECT /*projection*/
  FROM users
  /*groupBy*/
</select>
```

```php
$proj = new UserStatsProjection();
$proj->selectStatus();
$proj->selectTotal();
$proj->groupByStatus();

$stats = $userMapper->getUserStats($proj);
```

**Плейсхолдеры:**
- `/*projection*/` → заменяется на SELECT-лист
- `/*groupBy*/` → заменяется на `GROUP BY ...` или пустую строку

> ⚠️ Если выбраны и поля, и агрегаты, но ни один `groupBy*` не вызван → ошибка.

---

## 📄 Pagination — постраничная навигация

### Offset-пагинация

```xml
<pagination id="UserPage"/>
```

```php
interface Repository
{
    /** @return User[] */
    public function listUsers(UserPage $page): array;
}
```

```php
$page = new UserPage();
$page->limit(25);
$page->offset(50); // Страница 3

$users = $userMapper->listUsers($page);
```

### Keyset-пагинация

Более эффективная для больших таблиц:

```xml
<pagination id="UserKeyset" mode="keyset">
  <field name="createdAt" column="created_at" dir="desc"/>
  <field name="id" column="id" dir="desc"/>
</pagination>
```

| Атрибут | Описание |
|---------|----------|
| `mode` | `offset` (по умолчанию) или `keyset` |

Для `keyset` — дочерние `<field>`:

| Атрибут | Описание |
|---------|----------|
| `name` | Имя cursor-поля и метода `after{Name}()` |
| `column` | Колонка/выражение для сравнения |
| `dir` | `asc` или `desc` (по умолчанию `asc`) |

```php
$page = new UserKeyset();
$page->limit(25);
$page->afterCreatedAt('2025-01-01 00:00:00');
$page->afterId(1000);

$users = $userMapper->listUsers($page);
```

**Как работает keyset:**
- `apply()` строит `WHERE (created_at, id) < (?, ?)` и `ORDER BY created_at DESC, id DESC`
- Нет `OFFSET` — работает быстро на любом объёме данных

---

## 📐 Порядок применения

При комбинации criteria, projection и pagination:

```
1. SQL (включая динамический SQL)
2. Projection (подстановка /*projection*/ и /*groupBy*/)
3. Criteria (добавление WHERE и ORDER BY)
4. Pagination (добавление LIMIT/OFFSET или keyset-фильтр)
5. Lock (FOR UPDATE / FOR SHARE)
```

### Конфликты `limit/offset` (явное правило)

- Если исходный SQL уже содержит `LIMIT`/`OFFSET`, ни Criteria, ни Pagination их не перезаписывают.
- Если `limit/offset` заданы и в Criteria, и в Pagination, приоритет у Criteria: он применяется раньше, а Pagination видит уже добавленные части и пропускает их.
- Это не считается ошибкой: команда не падает и валидация не ругается.
- Для предсказуемости в одном запросе задавайте `limit/offset` в одном месте (либо Criteria, либо Pagination).

---

## 🔗 См. также

- [XML-маппинг (основы)](xml-mapping.md) — структура маппера
- [Динамический SQL](dynamic-sql-reference.md) — if, where, foreach
- [Главная](../index.md) — навигация
