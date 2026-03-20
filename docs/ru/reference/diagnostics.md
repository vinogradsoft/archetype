# 🩺 Диагностика и валидация

Проверка XML-мапперов перед деплоем: парсинг, SQL-валидация, schema-check и runtime capabilities.

---

## 📋 Содержание

1. [Запуск](#-запуск)
2. [Опции](#-опции)
3. [Что гарантирует diagnostics](#-что-гарантирует-diagnostics)
4. [Что проверяется](#-что-проверяется)
5. [Runtime-отчёт](#-runtime-отчёт)
6. [JSON-формат отчёта](#-json-формат-отчёта)
7. [CI-интеграция](#-ci-интеграция)
8. [Типичные ошибки](#-типичные-ошибки)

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
| `--autoload <path>` | Путь к `vendor/autoload.php` |
| `--autoload-policy <repo\|any>` | Политика автозагрузки (`repo` по умолчанию) |
| `--interface <fqcn>` | Override интерфейса из XML |
| `--profile <name>` | SQL-профиль (compile-time) |
| `--fetch-profile <name>` | Fetch-профиль (compile-time) |
| `--no-sql` | Пропустить SQL-проверку |
| `--schema` | Включить schema-check по metadata БД |
| `--strict` | Остановиться на первой ошибке |
| `--json` | JSON-отчёт в stdout |
| `--list` | Вывести список входных XML-файлов |

---

## ✅ Что гарантирует diagnostics

`diagnostics` предназначен для проверки мапперов перед деплоем и как CI gate.

Что можно считать гарантией:
- XML корректно парсится (и `xml:merge` не даёт конфликтов).
- Контракты маппинга валидны: `resultMap/sql/statement` ссылки существуют, нет циклических include, имена плейсхолдеров совпадают с параметрами методов, включённые политики не нарушают ограничения.
- Для **статического** SQL (без dynamic SQL узлов) выполняется DB-level `prepare` (без `execute`) и ловятся синтаксические ошибки на уровне драйвера.
- Можно увидеть runtime capabilities и wiring (кэш statement'ов, returning/capabilities/tx executor) в summary.

Что **не** является гарантией:
- Dynamic SQL (`<if>`, `<foreach>`, ...) не исполняется и не “перебирает” все ветки, поэтому возможны warnings и не пойманные ошибки, которые проявятся только при конкретных runtime данных.
- Schema-check (`--schema`) best-effort и зависит от DB metadata и того, удаётся ли вывести таблицу/колонки для конкретного `resultMap`.
- Если в окружении нет DB env, SQL/schema этапы будут пропущены (и это не считается ошибкой само по себе).

Практика:
- В CI минимум держите parse-gate (`--no-sql --strict`).
- Для production-ready gate добавьте прогон с DB env (SQL prepare и при необходимости `--schema`).

---

## 🔍 Что проверяется

### 1) Парсинг XML

- Валидность XML-структуры.

Валидации `MapperXmlParser`, включая:
- дубли `property/column`;
- неизвестные `resultMap/sql/statement id`;
- циклические `include`;
- несовпадение `#{...}` плейсхолдеров и параметров метода;
- несовместимые атрибуты и policy-ограничения.

### 2) SQL-проверка (по умолчанию)

- Для статических SQL выполняется `prepare` (без `execute`).
- Для динамических SQL (`<if>`, `<foreach>`, ...) — warnings.

Причины skip SQL:
- `--no-sql`;
- нет DB env;
- `--strict` остановил процесс ещё на parse-этапе.

### 3) Schema-check (`--schema`)

- Проверка таблиц и колонок через metadata (best-effort).
- Для `resultMap` — best-effort, если удаётся вывести таблицу.

Причины skip schema:
- не передан `--schema`;
- нет DB env;
- `--strict` остановил процесс ещё на parse-этапе.

---

## 📈 Runtime-отчёт

В обычном (не-JSON) режиме после валидации команда печатает блок `Runtime:` с диагностикой подключённого клиента:

- `Statement cache`: `enabled`, `capacity`, `size`, `hits`, `misses`, `evictions`, `hitRatio`.
- `Returning capability`: `status`, `mode`, `strict`, `driver`, `detail`.
- `Provider capabilities`: `tx`, `locks`, `upsert`, `returning`, `stream`, `bulk`.
- `Transaction executor`: `name`, `tx`, `level`.

---

## 🧾 JSON-формат отчёта

```bash
php bin/archetype diagnostics --in mappers/ --json
```

Пример структуры:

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
  "runtime": {
    "statementCache": {},
    "returning": {},
    "capabilities": {},
    "transactionExecutor": {}
  },
  "status": "ok"
}
```

`status`:
- `ok` — ошибок нет.
- `error` — есть parse/sql/schema errors.

Exit code:
- `0` — успешно;
- `2` — найдены ошибки валидации (parse/sql/schema).

Если `diagnostics` падает как tool (не как результат валидации), вернутся коды `ToolException`:
- `1` — generic failure;
- `2` — invalid input;
- `30` — I/O error;
- `40` — DB error.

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

### Без БД (только parse)

```yaml
- name: Validate XML only
  run: php bin/archetype diagnostics --in mappers/ --no-sql --strict
```

### Если хотите “фейлить CI при no-db”

Когда нет DB env, `diagnostics` пропускает SQL/schema этапы и может вернуть exit code `0`.
Если это нежелательно, проверяйте JSON-отчёт на `sql.skipped=false` (и `schema.skipped=false`, если используете `--schema`).

### Переменные окружения для SQL/schema-проверки

**PostgreSQL**
```bash
ARCHETYPE_TEST_PG_HOST=localhost
ARCHETYPE_TEST_PG_DB=myapp
ARCHETYPE_TEST_PG_USER=postgres
ARCHETYPE_TEST_PG_PASS=secret
```

**MySQL/MariaDB**
```bash
ARCHETYPE_TEST_MYSQL_HOST=localhost
ARCHETYPE_TEST_MYSQL_DB=myapp
ARCHETYPE_TEST_MYSQL_USER=root
ARCHETYPE_TEST_MYSQL_PASS=root
```

---

## ⚠️ Типичные ошибки

### Duplicate property

```
ERROR: Duplicate property "email" in resultMap "UserMap"
```

Решение: убедитесь, что property уникальны внутри одного `resultMap`.

### Unknown resultMap

```
ERROR: Unknown resultMap "PostMap" in association
```

Решение: добавьте или исправьте `resultMap id`.

### Circular include

```
ERROR: Circular reference in <include refid="...">
```

Решение: разорвите цикл между SQL-фрагментами.

### Placeholder mismatch

```
ERROR: Placeholder "userId" does not match any method parameter
```

Решение: синхронизируйте имена параметров интерфейса и `#{...}`.

---

## 🔗 См. также

- [CLI-команды](cli-reference.md)
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [✅ Путь в прод (checklist)](../tutorials/path-to-production.md)
- [Главная](../index.md)
