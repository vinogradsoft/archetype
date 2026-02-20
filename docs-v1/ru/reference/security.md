# 🛡️ Безопасность

Подготовленные запросы, безопасные подстановки и рекомендации по защите данных.

---

## 📋 Содержание

1. [Prepared statements](#-prepared-statements)
2. [textSubstitution и режимы](#-textsubstitution-и-режимы)
3. [SqlHelper](#-sqlhelper)
4. [Рекомендации](#-рекомендации)

---

## 🔐 Prepared statements

Archetype использует prepared statements (`PDO::prepare()`) для **всех** SQL-запросов. Плейсхолдеры `#{...}` компилируются в именованные параметры PDO:

```xml
<select id="getUser" resultMap="UserMap">
  SELECT id, name FROM users WHERE id = #{id}
</select>
```

Генерируемый SQL:
```php
$stmt = $pdo->prepare('SELECT id, name FROM users WHERE id = :id');
$stmt->execute(['id' => $id]);
```

Параметры **никогда** не встраиваются в строку запроса — SQL-инъекция через `#{...}` невозможна.

### emulate_prepares

По умолчанию Archetype устанавливает `PDO::ATTR_EMULATE_PREPARES = false`:

```php
$clients->registerPdoPg('default', [
    // ...
    'emulate_prepares' => false,  // по умолчанию
]);
```

При `false` (native prepare) параметры передаются отдельно от SQL на уровне протокола БД — максимальная защита.

---

## 📝 textSubstitution и режимы

`textSubstitution` (`${...}`) — механизм **прямой подстановки** текста в SQL. Используется для динамических имён таблиц, колонок, ORDER BY.

> ⚠️ В отличие от `#{...}`, значения `${...}` **встраиваются напрямую** в SQL-строку. Это потенциальный вектор инъекции при неправильном использовании.

### Режимы

Атрибут `textSubstitution` на уровне `<mapper>` или statement задаёт уровень защиты:

| Режим | Описание | Безопасность |
|-------|----------|:---:|
| `none` | Подстановка запрещена (по умолчанию) | Максимальная |
| `identifier` | Только валидные SQL-идентификаторы | Высокая |
| `raw` | Без проверки (любой текст) | Ваша ответственность |

### none (по умолчанию)

Текстовая подстановка отключена. Попытка использовать `${...}` вызовет исключение:

```xml
<mapper namespace="App\User">
  <!-- textSubstitution не указан → "none" -->
  <select id="getUser" resultMap="UserMap">
    SELECT * FROM ${table} WHERE id = #{id}
    <!-- RuntimeException: Text substitution is disabled -->
  </select>
</mapper>
```

### identifier

Допускает только валидные SQL-идентификаторы: имена таблиц, колонок, выражения ORDER BY:

```xml
<mapper namespace="App\User" textSubstitution="identifier">
  <select id="getUser" resultMap="UserMap">
    SELECT * FROM ${table} WHERE id = #{id}
  </select>
</mapper>
```

Что проходит проверку:
- `users` — простое имя
- `public.users` — qualified name
- `id DESC` — для ORDER BY
- `id DESC NULLS LAST` — с NULLS
- `COUNT(id)` — функция

Что **отклоняется**:
- `users; DROP TABLE users` — SQL-инъекция
- `' OR 1=1 --` — спецсимволы
- пустая строка

### raw

Никакой проверки — значение вставляется как есть:

```xml
<mapper namespace="App\Report" textSubstitution="raw">
  <select id="getReport" resultType="array">
    SELECT ${columns} FROM ${table}
  </select>
</mapper>
```

> ⚠️ Используйте `raw` **только** когда значение полностью контролируется вашим кодом. Никогда не передавайте пользовательский ввод в `raw`.

### Уровень атрибута

`textSubstitution` можно указать на уровне маппера (для всех statement) или отдельного statement:

```xml
<mapper namespace="App\Report" textSubstitution="none">
  <!-- По умолчанию запрещено -->

  <select id="dynamicReport" resultType="array" textSubstitution="identifier">
    <!-- Здесь разрешены идентификаторы -->
    SELECT ${columns} FROM reports ORDER BY ${orderBy}
  </select>
</mapper>
```

---

## 🧰 SqlHelper

Runtime-класс с методами для безопасной работы с SQL:

### identifier()

Проверяет и возвращает валидный SQL-идентификатор:

```php
use Archetype\Codegen\Runtime\SqlHelper;

SqlHelper::identifier('users');          // "users"
SqlHelper::identifier('public.users');   // "public.users"
SqlHelper::identifier('DROP TABLE x');   // RuntimeException!
```

### identifierList()

Для списков идентификаторов через запятую:

```php
SqlHelper::identifierList('id, name');           // "id, name"
SqlHelper::identifierList(['id', 'name']);        // "id, name"
```

### orderBy()

Алиас для identifierList, семантически для ORDER BY:

```php
SqlHelper::orderBy('created_at DESC, id ASC');   // "created_at DESC, id ASC"
SqlHelper::orderBy('id DESC NULLS LAST');        // "id DESC NULLS LAST"
```

### selectList()

Алиас для identifierList, семантически для SELECT:

```php
SqlHelper::selectList('id, name, COUNT(id)');    // "id, name, COUNT(id)"
```

---

## 📋 Рекомендации

### Используйте `#{...}` для данных

```xml
<!-- Правильно: данные через prepared statement -->
<select id="findUsers">
  SELECT * FROM users WHERE email = #{email}
</select>
```

### Используйте `${...}` только для структуры

```xml
<!-- Правильно: имя таблицы из кода (не от пользователя) -->
<select id="getFromTable" textSubstitution="identifier">
  SELECT * FROM ${tableName} WHERE id = #{id}
</select>
```

### Никогда не передавайте пользовательский ввод в `${...}`

```php
// ПЛОХО:
$mapper->getFromTable(tableName: $_GET['table'], id: 1);

// ХОРОШО:
$allowed = ['users', 'orders', 'products'];
$table = in_array($_GET['table'], $allowed) ? $_GET['table'] : 'users';
$mapper->getFromTable(tableName: $table, id: 1);
```

### Используйте `identifier` вместо `raw`

Режим `identifier` проверяет структуру значения и отклоняет потенциально опасные подстановки. Используйте `raw` только если `identifier` не подходит.

### Валидируйте SQL через diagnostics

```bash
php bin/archetype diagnostics --in mappers/ --strict
```

---

## 🔗 См. также

- [Динамический SQL](dynamic-sql-reference.md) — textSubstitution, bind
- [Диагностика](diagnostics.md) — валидация XML и SQL
- [Главная](../index.md) — навигация
