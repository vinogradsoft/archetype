# 🩺 Диагностика и валидация

Проверка XML-мапперов и SQL перед деплоем: парсинг, `prepare`, валидация схемы.

---

## 📋 Содержание

1. [Запуск](#-запуск)
2. [Опции](#-опции)
3. [Что проверяется](#-что-проверяется)
4. [CI-интеграция](#-ci-интеграция)
5. [Типичные ошибки](#-типичные-ошибки)

---

## 🚀 Запуск

```bash
php bin/archetype diagnostics --in mappers/
```

Для одного файла:

```bash
php bin/archetype diagnostics --in mappers/user.xml
```

---

## ⚙️ Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | XML-файл или директория (обязательно) |
| `--no-sql` | Только парсинг XML, без проверки SQL |
| `--schema` | Проверить таблицы/колонки через `information_schema` |
| `--strict` | Остановиться на первой ошибке |
| `--json` | JSON-отчёт в stdout (для CI) |
| `--list` | Вывести список XML-файлов |
| `--profile <name>` | SQL-профиль (compile-time) |
| `--fetch-profile <name>` | Fetch-профиль для связей (compile-time) |

---

## 🔍 Что проверяется

### Парсинг XML

- Валидность XML-структуры
- Все проверки `MapperXmlParser`:
  - Дублирование property/column
  - Ссылки на несуществующие resultMap/sql/statement
  - Циклические include и owned-связи
  - Несовпадение параметров с плейсхолдерами
  - Несовместимые атрибуты (`converter` + `cast`, и т.п.)

### Проверка SQL (по умолчанию)

- Для **статических** SQL: выполняется `PDO::prepare()` (без execution)
- Для **динамических** SQL (с `<if>`, `<foreach>` и т.п.): выдаётся warning
- Если клиент для statement не зарегистрирован: warning

### Проверка схемы (`--schema`)

- Сопоставление таблиц/колонок из DML (`INSERT`/`UPDATE`/`DELETE`) с `information_schema`
- Для `resultMap` — best-effort (если удаётся вывести таблицу)
- Проверяет: существование таблиц и колонок (best-effort)

---

## 🔄 CI-интеграция

### GitHub Actions

```yaml
- name: Validate mappers
  run: php bin/archetype diagnostics --in mappers/ --strict --json > diagnostics.json
  env:
    ARCHETYPE_TEST_PG_HOST: postgres
    ARCHETYPE_TEST_PG_DB: test
    ARCHETYPE_TEST_PG_USER: postgres
    ARCHETYPE_TEST_PG_PASS: secret
```

### Без БД (только парсинг)

```yaml
- name: Validate XML
  run: php bin/archetype diagnostics --in mappers/ --no-sql --strict
```

### JSON-формат отчёта

```bash
php bin/archetype diagnostics --in mappers/ --json
```

Формат вывода:

```json
{
  "input": {
    "path": "mappers",
    "files": [
      "mappers/user.xml"
    ],
    "count": 1
  },
  "profile": null,
  "fetchProfile": null,
  "parse": {
    "parsed": 1,
    "errors": []
  },
  "sql": {
    "skipped": false,
    "warnings": [],
    "errors": []
  },
  "schema": {
    "skipped": true,
    "warnings": [],
    "errors": []
  },
  "strict": false,
  "strictStopped": false,
  "status": "ok"
}
```

### Переменные окружения для SQL-проверки

**PostgreSQL:**
```bash
ARCHETYPE_TEST_PG_HOST=localhost
ARCHETYPE_TEST_PG_DB=myapp
ARCHETYPE_TEST_PG_USER=postgres
ARCHETYPE_TEST_PG_PASS=secret
```

**MySQL/MariaDB:**
```bash
ARCHETYPE_TEST_MYSQL_HOST=localhost
ARCHETYPE_TEST_MYSQL_DB=myapp
ARCHETYPE_TEST_MYSQL_USER=root
ARCHETYPE_TEST_MYSQL_PASS=root
```

> 💡 Для `diagnostics` используются только `ARCHETYPE_TEST_*` переменные.

---

## ⚠️ Типичные ошибки

### Дублирование property

```
ERROR: Duplicate property "email" in resultMap "UserMap"
```

Решение: убедитесь, что каждое property уникально в resultMap.

### Неизвестный resultMap

```
ERROR: Unknown resultMap "PostMap" in association
```

Решение: проверьте, что `<resultMap id="PostMap">` существует в этом маппере.

### Циклическая ссылка

```
ERROR: Circular reference in <include refid="...">
```

Решение: разорвите цикл между `<sql>` фрагментами.

### Несовпадение параметров

```
ERROR: Placeholder "userId" does not match any method parameter
```

Решение: имя в `#{...}` должно совпадать с именем параметра метода интерфейса.

---

## 🔗 См. также

- [CLI-команды](cli-reference.md) — все команды bin/archetype
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md) — правила валидации
- [Главная](../index.md) — навигация
