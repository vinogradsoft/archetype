# 🖥️ CLI-команды

Полный справочник по CLI Archetype (`bin/archetype` / `vendor/bin/archetype`) — генерация кода, диагностика, работа со схемой и фикстурами.

---

## 📋 Содержание

1. [Общее использование](#-общее-использование)
2. [Режим запуска CLI](#-режим-запуска-cli)
3. [codegen — генерация кода](#-codegen--генерация-кода)
4. [diagnostics — валидация](#-diagnostics--валидация)
5. [schema — работа со схемой БД](#-schema--работа-со-схемой-бд)
6. [seed — загрузка фикстур](#-seed--загрузка-фикстур)
7. [ci-e2e — запуск E2E в CI](#-ci-e2e--запуск-e2e-в-ci)
8. [Exit-коды для CI](#-exit-коды-для-ci)

---

## 🎯 Общее использование

```bash
php bin/archetype <command> [options]
```

> 💡 В примерах ниже используется форма `php bin/archetype ...` как короткая запись.

| Команда | Описание |
|---------|----------|
| `codegen` | Генерация PHP-классов из XML-мапперов |
| `diagnostics` | Валидация XML и SQL |
| `schema export` | Экспорт структуры БД в JSON |
| `schema diff` | Сравнение схем |
| `seed` | Загрузка SQL-фикстур |
| `ci-e2e` | Запуск E2E-набора или skip при отсутствии DB env |

---

## 🛣️ Режим запуска CLI

Выбор пути зависит от того, где выполняется команда:

| Контекст | Команда |
|----------|---------|
| Разработка внутри репозитория Archetype | `php bin/archetype <command> ...` |
| Consumer-проект с установкой через Composer | `php vendor/bin/archetype <command> ...` |

Если в проекте есть локальная обёртка `bin/archetype`, она обычно должна делегировать в `vendor/bin/archetype`.

---

## ⚙️ codegen — генерация кода

Генерирует PHP-классы из XML-мапперов:

```bash
php bin/archetype codegen --in mappers/ --out var/generated
```

### Опции

| Опция | Обязательная | Описание |
|-------|:---:|----------|
| `--in <path>` | ✅ | XML-файл или директория |
| `--out <dir>` | | Директория для сгенерированных файлов (по умолчанию `src/`) |
| `--autoload <path>` | | Путь к `vendor/autoload.php` |
| `--interface <fqcn>` | | Переопределить интерфейс для всех файлов |
| `--profile <name>` | | SQL-профиль (compile-time) |
| `--fetch-profile <name>` | | Fetch-профиль для связей (compile-time) |
| `--list` | | Вывести список сгенерированных файлов |
| `--dry-run` | | Не записывать файлы |

### Примеры

```bash
# Один файл
php bin/archetype codegen --in mappers/user.xml --out var/generated

# Директория
php bin/archetype codegen --in mappers/ --out var/generated

# Показать что будет сгенерировано
php bin/archetype codegen --in mappers/ --out var/generated --list --dry-run

# С SQL-профилем (PostgreSQL/MySQL)
php bin/archetype codegen --in mappers/ --out var/generated --profile pg
```

### Сгенерированные файлы

Для каждого XML-маппера:

```
var/generated/
  App/User/
    UserMapper.php            # Логика маппинга
    UserDataAccess.php        # Выполнение SQL
    UserObjectConstructor.php # Создание объектов
    UserRepository.php        # Реализация интерфейса
    UserRegistry.php          # Фабрика маппера
```

Дополнительно (при наличии):
- `{Name}Criteria.php` — билдер критериев
- `{Name}Projection.php` — билдер проекций
- `{Name}Page.php` — билдер пагинации
- `{Prop}Lazy.php` — lazy-обёртки
- `AggregateOrder.php` — межагрегатный порядок

### Programmatic API

`CodegenTool::execute(CodegenOptions): CodegenResult`

**CodegenOptions**

| Поле | Тип | Описание |
|------|-----|----------|
| `inPath` | `string` | XML-файл или директория |
| `outDir` | `?string` | Директория генерации |
| `autoloadPath` | `?string` | Путь к `autoload.php` |
| `interface` | `?string` | Переопределение интерфейса |
| `profile` | `?string` | SQL-профиль |
| `fetchProfile` | `?string` | Fetch-профиль |
| `list` | `bool` | Вернуть список путей |
| `dryRun` | `bool` | Без записи файлов |

**CodegenResult**

| Поле | Тип | Описание |
|------|-----|----------|
| `totalFiles` | `int` | Кол-во сгенерированных файлов |
| `outDir` | `string` | Фактическая директория вывода |
| `dryRun` | `bool` | Режим dry-run |
| `generatedPaths` | `list<string>` | Все сгенерированные пути |
| `listedPaths` | `list<string>` | Пути, выведенные при `list=true` |

---

## 🩺 diagnostics — валидация

Проверка XML и SQL без генерации кода:

```bash
php bin/archetype diagnostics --in mappers/
```

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | XML-файл или директория (обязательно) |
| `--no-sql` | Только парсинг XML, без проверки SQL |
| `--schema` | Проверить таблицы/колонки через metadata БД |
| `--strict` | Остановиться на первой ошибке |
| `--json` | JSON-отчёт в stdout |
| `--list` | Вывести список XML-файлов |
| `--profile <name>` | SQL-профиль |
| `--fetch-profile <name>` | Fetch-профиль |

### Примеры

```bash
# Полная проверка
php bin/archetype diagnostics --in mappers/

# Только XML (без БД)
php bin/archetype diagnostics --in mappers/ --no-sql

# Для CI с JSON-отчётом
php bin/archetype diagnostics --in mappers/ --strict --json

# С проверкой схемы
php bin/archetype diagnostics --in mappers/ --schema
```

### Programmatic API

`DiagnosticsTool::execute(DiagnosticsOptions): DiagnosticsResult`

**DiagnosticsOptions**

| Поле | Тип | Описание |
|------|-----|----------|
| `inPath` | `string` | XML-файл или директория |
| `autoloadPath` | `?string` | Путь к `autoload.php` |
| `interface` | `?string` | Override интерфейса |
| `profile` | `?string` | SQL-профиль |
| `fetchProfile` | `?string` | Fetch-профиль |
| `noSql` | `bool` | Отключить SQL-проверку |
| `schema` | `bool` | Включить schema-check |
| `strict` | `bool` | Stop-on-first-error |

**DiagnosticsResult**

| Поле | Тип | Описание |
|------|-----|----------|
| `inputPath` | `string` | Входной путь диагностики |
| `files` | `list<string>` | Найденные XML-файлы |
| `profile` | `?string` | Активный SQL-профиль |
| `fetchProfile` | `?string` | Активный fetch-профиль |
| `parsedCount` | `int` | Успешно распарсенные мапперы |
| `parseErrors` | `list<string>` | Ошибки парсинга |
| `sqlSkipped` | `bool` | Пропущена ли SQL-проверка |
| `sqlSkipReason` | `?string` | Причина пропуска SQL-проверки |
| `sqlWarnings` | `list<string>` | SQL warning |
| `sqlErrors` | `list<string>` | SQL errors |
| `schemaSkipped` | `bool` | Пропущен ли schema-check |
| `schemaSkipReason` | `?string` | Причина пропуска schema-check |
| `schemaWarnings` | `list<string>` | Schema warning |
| `schemaErrors` | `list<string>` | Schema errors |
| `noSqlRequested` | `bool` | Был ли передан `--no-sql` |
| `schemaRequested` | `bool` | Был ли передан `--schema` |
| `strict` | `bool` | Был ли включён strict-режим |
| `strictStopped` | `bool` | Остановка из-за strict |
| `status` | `ok/error` | Возвращается в `toReportArray()` |

---

## 🗄️ schema — работа со схемой БД

### schema export

Экспорт текущей структуры БД в JSON:

```bash
php bin/archetype schema export --out schema.json --db pg
```

| Опция | Описание |
|-------|----------|
| `--out <file>` | Файл для записи (обязательно) |
| `--db <driver>` | `pg` или `mysql` |
| `--schema <name>` | Имя схемы/БД |
| `--pretty` | Красивый вывод JSON |

> 💡 `--json` имеет смысл для `schema diff` (структурный diff/SQL diff), для `schema export` опция не влияет на вывод.

### schema diff

Сравнение двух схем:

```bash
# БД → файл
php bin/archetype schema diff --from db --to schema.json --db pg

# Файл → БД
php bin/archetype schema diff --from schema.json --to db --db pg

# Файл → файл
php bin/archetype schema diff --from old.json --to new.json

# Генерация SQL-миграции
php bin/archetype schema diff --from old.json --to new.json --sql
```

| Опция | Описание |
|-------|----------|
| `--from <source>` | Источник: `db` или путь к JSON-файлу (обязательно) |
| `--to <target>` | Цель: `db` или путь к JSON-файлу (обязательно) |
| `--db <driver>` | `pg` или `mysql` |
| `--schema <name>` | Имя схемы/БД |
| `--json` | JSON-формат diff |
| `--sql` | SQL-миграция (best-effort) |

### Что сравнивается

- Таблицы
- Колонки (тип, nullable, default)
- Первичные ключи
- Foreign keys
- Индексы (включая unique)

### Переменные окружения

**PostgreSQL:**
```bash
ARCHETYPE_SCHEMA_PG_HOST=localhost
ARCHETYPE_SCHEMA_PG_DB=myapp
ARCHETYPE_SCHEMA_PG_USER=postgres
ARCHETYPE_SCHEMA_PG_PASS=secret
ARCHETYPE_SCHEMA_PG_PORT=5432
ARCHETYPE_SCHEMA_PG_SSLMODE=prefer
```

**MySQL:**
```bash
ARCHETYPE_SCHEMA_MYSQL_HOST=localhost
ARCHETYPE_SCHEMA_MYSQL_DB=myapp
ARCHETYPE_SCHEMA_MYSQL_USER=root
ARCHETYPE_SCHEMA_MYSQL_PASS=root
ARCHETYPE_SCHEMA_MYSQL_PORT=3306
ARCHETYPE_SCHEMA_MYSQL_CHARSET=utf8mb4
```

> 💡 Если `ARCHETYPE_SCHEMA_*` не заданы, используются `ARCHETYPE_TEST_*`.

### Programmatic API

`SchemaTool::execute(SchemaOptions): SchemaResult`

**SchemaOptions**

| Поле | Тип | Описание |
|------|-----|----------|
| `action` | `string` | `export` или `diff` |
| `db` | `?string` | `pg`/`mysql` |
| `schema` | `?string` | Имя схемы/БД |
| `out` | `?string` | Файл для `export` |
| `from` | `?string` | Источник для `diff` |
| `to` | `?string` | Цель для `diff` |
| `pretty` | `bool` | Pretty JSON |
| `json` | `bool` | JSON output |
| `sql` | `bool` | SQL diff output |

**SchemaResult**

| Поле | Тип | Описание |
|------|-----|----------|
| `action` | `string` | Выполненное действие |
| `outPath` | `?string` | Путь export-файла |
| `diff` | `?array` | Структурный diff |
| `sqlDiff` | `?array` | SQL diff (`warnings/statements`) |
| `json` | `bool` | Режим JSON |
| `pretty` | `bool` | Pretty JSON |

---

## 🌱 seed — загрузка фикстур

Загрузка SQL-файлов в БД:

```bash
php bin/archetype seed --in fixtures/seed.sql --db pg
```

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | SQL-файл или директория (обязательно) |
| `--db <driver>` | `pg` или `mysql` |
| `--schema <name>` | Имя схемы/БД |
| `--pattern <glob>` | Маска для файлов в директории (по умолчанию `*.sql`) |
| `--truncate` | Очистить таблицы перед загрузкой |
| `--dry-run` | Показать файлы, не выполнять |

### Примеры

```bash
# Один файл
php bin/archetype seed --in fixtures/users.sql --db pg

# Директория
php bin/archetype seed --in fixtures/ --db pg --pattern "*.sql"

# С очисткой
php bin/archetype seed --in fixtures/ --db pg --truncate

# Что будет загружено
php bin/archetype seed --in fixtures/ --db pg --dry-run
```

> 💡 Поиск файлов рекурсивный. `--pattern` применяется и к относительному пути, и к имени файла.

### Programmatic API

`SeedTool::execute(SeedOptions): SeedResult`

**SeedOptions**

| Поле | Тип | Описание |
|------|-----|----------|
| `inputPath` | `string` | SQL-файл или директория |
| `db` | `?string` | `pg`/`mysql` |
| `schema` | `?string` | Схема/БД |
| `pattern` | `string` | Маска файлов |
| `truncate` | `bool` | Очистка таблиц перед загрузкой |
| `dryRun` | `bool` | Только план загрузки |

**SeedResult**

| Поле | Тип | Описание |
|------|-----|----------|
| `dryRun` | `bool` | Режим dry-run |
| `files` | `list<string>` | Найденные SQL-файлы |
| `appliedFiles` | `list<SeedFileResult>` | Выполненные файлы |
| `totalStatements` | `int` | Общее число выполненных statement |

---

## 🧪 ci-e2e — запуск E2E в CI

Команда запускает E2E-набор, но умеет корректно делать skip, если нет DB env.

```bash
php bin/archetype ci-e2e
```

### Поведение

- Проверяет наличие `vendor/bin/phpunit`.
- Проверяет env для PostgreSQL/MySQL (`ARCHETYPE_TEST_*`).
- Если env нет: выводит `E2E skipped (missing DB env)` и завершает с кодом `0`.
- Если env есть: выполняет `phpunit --colors=always tests/E2E`.

### Programmatic API

`CiE2eTool::buildPlan(CiE2eOptions): CiE2ePlan`

**CiE2eOptions**

| Поле | Тип | Значение по умолчанию | Описание |
|------|-----|------------------------|----------|
| `testsPath` | `string` | `tests/E2E` | Путь к E2E-тестам |
| `phpunitRelativePath` | `string` | `vendor/bin/phpunit` | Путь к phpunit |

**CiE2ePlan**

| Поле | Тип | Описание |
|------|-----|----------|
| `skip` | `bool` | Нужно ли пропустить запуск |
| `skipReason` | `?string` | Причина skip |
| `command` | `?string` | Готовая shell-команда запуска |

---

## 🚦 Exit-коды для CI

Сводная таблица по фактическим кодам завершения:

| Команда | `0` | Ненулевые коды |
|---------|-----|----------------|
| `diagnostics` | Нет ошибок в parse/sql/schema | `2` — найдены ошибки валидации; `1` — missing required option; также возможен код из `ToolException` (по умолчанию `1`) |
| `schema export` / `schema diff` | Команда успешно выполнена (включая непустой diff) | `1` — missing required argument; также возможен код из `ToolException` (по умолчанию `1`) |
| `seed` | Успешная загрузка или `--dry-run` | `1` — missing required option; также возможен код из `ToolException` (по умолчанию `1`) |
| `ci-e2e` | Skip без DB env или успешный `phpunit` | код `phpunit` при запуске тестов; также возможен код из `ToolException` (по умолчанию `1`) |

> 💡 Для `diagnostics` именно код `2` удобно использовать как сигнал «валидация не прошла».

---

## 🔗 См. также

- [Установка](installation.md) — настройка проекта
- [Диагностика](diagnostics.md) — подробности валидации
- [Архитектура](architecture.md) — сгенерированные классы
- [Главная](../index.md) — навигация
