# 🛡️ Безопасность

Практики безопасной работы с SQL в Archetype: bind-параметры, text substitution, secret-поля и безопасное логирование.

---

## 📋 Содержание

1. [Опасные места (TL;DR)](#-опасные-места-tldr)
2. [Bind-параметры (`#{...}`)](#-bind-параметры-)
3. [Text substitution (`${...}`)](#-text-substitution-)
4. [SqlHelper для identifier-режима](#-sqlhelper-для-identifier-режима)
5. [Secret fields и `secretConverter`](#-secret-fields-и-secretconverter)
6. [Безопасное SQL-логирование](#-безопасное-sql-логирование)
7. [Рекомендации](#-рекомендации)

---

## ⚠️ Опасные места (TL;DR)

- Не передавайте пользовательский ввод в `${...}`. Для `${...}` используйте `textSubstitution="identifier"` и allowlist-хелперы `SqlHelper`.
- Не включайте query logging с raw bind values в production. Используйте `QueryLogger::forProduction(...)` и `QueryLoggerPolicy::assertProductionSafe(...)`.
- Любые “raw SQL фрагменты” (например policy scope WHERE / globalFilter) считайте trusted-by-owner и не прокидывайте туда user input.

Настройку приложения перед запуском разбирает [руководство по подготовке к продакшену](../tutorials/path-to-production.md).

---

## 🔐 Bind-параметры (`#{...}`)

`#{...}` компилируется в именованные placeholders PDO и передаётся отдельно от SQL.

```xml
<select id="getUser" resultMap="UserMap">
  SELECT id, name FROM users WHERE id = #{id}
</select>
```

Это основной механизм защиты от SQL injection по данным.

### Важный нюанс выполнения

- При наличии bind-параметров `PdoClient` использует `prepare + execute`.
- Если bind пустой (`null/[]`), может использоваться прямой `query()` (для уже сформированного SQL).

Поэтому безопасность зависит от того, как формируется SQL-текст (см. `textSubstitution`).

### emulate_prepares

По умолчанию `PDO::ATTR_EMULATE_PREPARES = false`.

```php
$clients->registerPdoPg('default', [
    // ...
    'emulate_prepares' => false,
]);
```

Для production обычно оставляют `false`.

---

## 📝 Text substitution (`${...}`)

`${...}` встраивает текст напрямую в SQL. Используется только для SQL-структуры (идентификаторы, ORDER BY и т.п.).

> ⚠️ `${...}` не экранирует значения как bind-параметры.

Режим задаётся `textSubstitution` на mapper или statement уровне.

| Режим | Описание |
|-------|----------|
| `none` | Подстановка запрещена |
| `identifier` | Разрешены только безопасные identifier-выражения |
| `raw` | Любой текст без проверок |

Если в SQL есть `${...}`, но effective mode = `none`, парсер вернёт ошибку.

### Пример безопасного режима

```xml
<mapper namespace="App\Report" textSubstitution="identifier">
  <select id="report" resultType="array">
    SELECT ${columns} FROM reports ORDER BY ${orderBy}
  </select>
</mapper>
```

### Пример опасного режима

```xml
<mapper namespace="App\Report" textSubstitution="raw">
  <select id="report" resultType="array">
    SELECT ${rawSql}
  </select>
</mapper>
```

`raw` допускается только для полностью доверенного источника.

---

## 🧰 SqlHelper для `identifier`-режима

Основные runtime-хелперы:

```php
use Archetype\Codegen\Runtime\SqlHelper;

SqlHelper::identifier('users');
SqlHelper::identifierList(['id', 'name']);
SqlHelper::orderBy('created_at DESC, id ASC');
SqlHelper::selectList('id, COUNT(id) AS c');
```

Эти методы валидируют identifier-выражения и бросают исключение при недопустимом вводе.

Дополнительно для пользовательского ввода полезны allowlist-хелперы:

```php
SqlHelper::identifierFromAllowlist($key, $allowlist, 'order-by');
SqlHelper::identifierListFromAllowlist($keys, $allowlist, 'projection');
```

---

## 🔒 Secret fields и `secretConverter`

В mapping можно помечать поля как secret:

```xml
<mapper namespace="App\User" secretConverter="App\Security\SecretStringConverter">
  <resultMap id="UserMap" type="App\User\User">
    <result property="email" column="email" secret="true"/>
  </resultMap>
</mapper>
```

Поведение:
- `secret="true"` использует field-level `converter`, если он указан.
- Иначе берётся mapper-level `secretConverter`.
- Если нет ни field converter, ни `secretConverter`, парсер падает.

`secret="true"` поддерживается в:
- `resultMap` fields,
- `embeddableMap` fields,
- `propertyMap` properties.

> Важно: `secret` — это mapping-конвертация данных, а не автоматическая маскировка логов/исключений.

---

## 📉 Безопасное SQL-логирование

Для production используйте `QueryLogger::forProduction(...)` или явно `bindRedactor`:

```php
use Archetype\Diagnostics\QueryLogger;

$logger = QueryLogger::forProduction($sink);
```

Проверка policy:

```php
use Archetype\Diagnostics\QueryLoggerPolicy;

QueryLoggerPolicy::assertProductionSafe($logger, 'db-main');
```

Это защищает bind-значения от утечек в логах.

---

## ✅ Рекомендации

1. Данные пользователя передавайте только через `#{...}`.
2. Для `${...}` используйте `identifier`, не `raw`.
3. Для динамических identifier-ов используйте allowlist (`identifierFromAllowlist`).
4. Для ad-hoc запросов с динамическими значениями используйте [`BindableQuery`](bindable-query.md) — bind-параметры merge-атся автоматически через `${...}` без потери pipeline.
5. Для чувствительных полей включайте `secret="true"` + converter policy.
6. Для production-логов включайте bind redaction и policy-check.

---

## 🔗 См. также

- [BindableQuery и Query Builder](bindable-query.md) — безопасный bind merge для ad-hoc запросов
- [Динамический SQL](dynamic-sql-reference.md)
- [Типы и конвертеры](type-conversion.md)
- [SQL-логирование](logging.md)
- [XML-маппинг (справочник)](xml-mapping-reference.md)
- [Главная](../index.md)
