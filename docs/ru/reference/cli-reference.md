# 🖥️ CLI-команды

Актуальный справочник по `bin/archetype` / `vendor/bin/archetype`.

---

## 📋 Содержание

1. [Общее использование](#-общее-использование)
2. [Режим запуска CLI](#-режим-запуска-cli)
3. [codegen — генерация кода](#-codegen--генерация-кода)
4. [diagnostics — валидация](#-diagnostics--валидация)
5. [l2-cache — L2 cache ops](#-l2-cache--l2-cache-ops)
6. [xml:merge — merge XML-мапперов](#-xmlmerge--merge-xml-мапперов)
7. [schema — инструменты схемы](#-schema--инструменты-схемы)
8. [seed — загрузка фикстур](#-seed--загрузка-фикстур)
9. [ci-e2e — запуск E2E в CI](#-ci-e2e--запуск-e2e-в-ci)
10. [Exit-коды для CI](#-exit-коды-для-ci)

---

## 🎯 Общее использование

```bash
php bin/archetype <command> [options]
```

| Команда | Описание |
|---------|----------|
| `codegen` | Генерация PHP-классов из XML |
| `diagnostics` | Валидация XML/SQL/schema |
| `l2-cache` | Summary и manual eviction для generated L2 cache |
| `xml:merge` | Merge XML-мапперов с override-семантикой |
| `schema` | `export` / `diff` / `plan` / `apply` / `status` |
| `seed` | Загрузка SQL-фикстур |
| `ci-e2e` | Запуск E2E-матрицы (или skip при отсутствии env) |

---

## 🛣️ Режим запуска CLI

| Контекст | Команда |
|----------|---------|
| Разработка в репозитории Archetype | `php bin/archetype <command> ...` |
| Consumer-проект через Composer | `php vendor/bin/archetype <command> ...` |

---

## ⚙️ codegen — генерация кода

```bash
php bin/archetype codegen --in mappers/ --out var/generated
```

Если `--out` не задан, генерация по умолчанию пишет в `<repoRoot>/src` (то есть в `src/` пакета Archetype).
В consumer-проекте почти всегда нужно явно указывать `--out` (например `var/generated/`).

### Опции

| Опция | Обязательная | Описание |
|-------|:---:|----------|
| `--in <path>` | ✅ | XML-файл или директория |
| `--out <dir>` | | Директория вывода (рекомендуется указывать явно) |
| `--autoload <path>` | | Путь к `vendor/autoload.php` |
| `--autoload-policy <policy>` | | Политика автозагрузки: `repo` (по умолчанию) или `any` |
| `--interface <fqcn>` | | Override интерфейса |
| `--profile <name>` | | SQL-профиль (compile-time) |
| `--fetch-profile <name>` | | Fetch-профиль (compile-time) |
| `--list` | | Печатать пути файлов |
| `--dry-run` | | Не записывать файлы |

### Programmatic API

`CodegenTool::execute(CodegenOptions): CodegenResult`

`CodegenOptions`: `inPath`, `outDir`, `autoloadPath`, `interface`, `profile`, `fetchProfile`, `list`, `dryRun`, `autoloadPolicy`.

`CodegenResult`: `totalFiles`, `outDir`, `dryRun`, `generatedPaths`, `listedPaths`.

---

## 🩺 diagnostics — валидация

```bash
php bin/archetype diagnostics --in mappers/
```

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | XML-файл или директория (обязательно) |
| `--autoload <path>` | Путь к `vendor/autoload.php` |
| `--autoload-policy <policy>` | `repo` (по умолчанию) или `any` |
| `--interface <fqcn>` | Override интерфейса |
| `--profile <name>` | SQL-профиль |
| `--fetch-profile <name>` | Fetch-профиль |
| `--no-sql` | Пропустить SQL-проверку |
| `--schema` | Включить schema-check (best-effort) |
| `--strict` | Остановиться на первой ошибке |
| `--list` | Вывести список XML-файлов |
| `--json` | JSON-отчёт в stdout |

### Примеры

```bash
php bin/archetype diagnostics --in mappers/
php bin/archetype diagnostics --in mappers/ --no-sql
php bin/archetype diagnostics --in mappers/ --schema --strict
php bin/archetype diagnostics --in mappers/ --json
```

`diagnostics` в текстовом режиме дополнительно печатает runtime summary:
- `statementCache`
- `returning`
- `capabilities` (`tx/locks/upsert/returning/stream/bulk`)
- `transactionExecutor`

### Programmatic API

`DiagnosticsTool::execute(DiagnosticsOptions): DiagnosticsResult`

`DiagnosticsOptions`: `inPath`, `autoloadPath`, `interface`, `profile`, `fetchProfile`, `noSql`, `schema`, `strict`, `autoloadPolicy`.

`DiagnosticsResult`:
- базовые поля: `inputPath`, `files`, `parsedCount`, `parseErrors`
- SQL/schema: `sqlSkipped`, `sqlSkipReason`, `sqlWarnings`, `sqlErrors`, `schemaSkipped`, `schemaSkipReason`, `schemaWarnings`, `schemaErrors`
- флаги запуска: `noSqlRequested`, `schemaRequested`, `strict`, `strictStopped`
- runtime: `runtimeMetrics`
- методы: `hasErrors()`, `exitCode()`, `toReportArray()`

---

## 🧊 l2-cache — L2 cache ops

```bash
php bin/archetype l2-cache --bootstrap var/l2-cache.php
```

`l2-cache` работает через явный PHP bootstrap, который должен вернуть
`\Archetype\Cache\L2CacheRuntime` (или один `\Archetype\Cache\L2CacheApi`).
Это intentional contract: CLI не пытается угадывать application container.

### Опции

| Опция | Описание |
|-------|----------|
| `--bootstrap <file>` | PHP bootstrap (обязательно) |
| `--bootstrap-policy <policy>` | `repo` (по умолчанию) или `any` |
| `--mapper <name>` | Ограничить операцию конкретным runtime entry (повторяемая опция) |
| `--list` | Вывести выбранные runtime entry перед summary |
| `--evict-all` | Evict всех declared regions выбранного runtime |
| `--evict-entity-region <type>` | Evict entity region по FQCN type (повторяемая опция) |
| `--evict-collection-region <relationId>` | Evict collection region по `OwnerType::property` (повторяемая опция) |
| `--evict-query-region <region>` | Evict query region по имени (повторяемая опция) |
| `--json` | JSON-отчёт в stdout |

### Примеры

```bash
php bin/archetype l2-cache --bootstrap var/l2-cache.php
php bin/archetype l2-cache --bootstrap var/l2-cache.php --list
php bin/archetype l2-cache --bootstrap var/l2-cache.php --mapper users --evict-query-region users.list
php bin/archetype l2-cache --bootstrap var/l2-cache.php --evict-entity-region App\\Entity\\User --evict-collection-region App\\Entity\\Post::comments
php bin/archetype l2-cache --bootstrap var/l2-cache.php --evict-all --json
```

### Programmatic API

`L2CacheTool::execute(L2CacheOptions): L2CacheResult`

`L2CacheOptions`: `bootstrapPath`, `bootstrapPolicy`, `mappers`, `list`, `evictAll`, `evictEntityRegions`, `evictCollectionRegions`, `evictQueryRegions`.

`L2CacheResult`: `bootstrapPath`, `availableCaches`, `selectedCaches`, `actions`, `summary`, `hasActions()`, `toReportArray()`.

Feature contract, runtime API и стратегии описаны отдельно в [L2 cache](l2-cache.md).
Operational context, backend wiring и rollout recommendations вынесены в
[L2 Cache: ops, bootstrap и rollout](l2-cache-ops.md).

---

## 🔀 xml:merge — merge XML-мапперов

```bash
php bin/archetype xml:merge --in mappers/overrides --out var/merged-xml
```

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | XML-файл или директория (обязательно) |
| `--out <dir>` | Куда писать merged XML |
| `--report-out <file>` | Куда писать JSON-отчёт |
| `--list` | Печатать записанные merged-файлы |
| `--strict` | Падать при конфликтах merge |
| `--json` | JSON-отчёт в stdout |
| `--pretty` | Pretty-print для JSON |

### Примеры

```bash
php bin/archetype xml:merge --in mappers/ --json --pretty
php bin/archetype xml:merge --in mappers/ --out var/merged --report-out var/merge-report.json --strict
```

### Programmatic API

`XmlMergeTool::execute(XmlMergeOptions): XmlMergeResult`

`XmlMergeOptions`: `inPath`, `outDir`, `reportOut`, `pretty`, `strict`.

`XmlMergeResult`: `inputPath`, `files`, `mapperKeys`, `writtenFiles`, `conflicts`, `origins`, `outDir`, `reportOut`, `toReportArray()`.

---

## 🗄️ schema — инструменты схемы

Формат команды:

```bash
php bin/archetype schema <action> [options]
```

Где `<action>`: `export`, `diff`, `plan`, `apply`, `status`.

### Основные действия

| Действие | Назначение |
|----------|------------|
| `schema export` | Экспорт snapshot БД в JSON |
| `schema diff` | Diff двух snapshot (`db`/файл) |
| `schema plan` | Построение migration plan (JSON) |
| `schema apply` | Применение SQL diff в БД |
| `schema status` | Состояние `schema_migrations` |

### Ключевые опции schema

| Опция | Где используется | Описание |
|-------|-------------------|----------|
| `--db <pg\|mysql>` | все действия, где нужен `db` | Драйвер |
| `--schema <name>` | `export/diff/plan/apply/status` | Имя схемы/БД |
| `--out <file>` | `export/plan` | Файл для snapshot/plan |
| `--from <db\|file>` | `diff/plan/apply` | Источник |
| `--to <db\|file>` | `diff/plan/apply` | Цель |
| `--from-mapping <dir>` | `diff/plan` | Mapping-derived schema input (вместо `--from`) |
| `--to-mapping <dir>` | `diff/plan` | Mapping-derived schema input (вместо `--to`) |
| `--json` | `diff/plan/apply/status` | JSON-вывод в stdout |
| `--pretty` | `diff/plan/apply/status/export` | pretty JSON |
| `--sql` | `diff` | SQL diff вместо структурного diff |
| `--compat-strict` | `diff/apply` | Блокировать breaking compatibility |
| `--manual-strict` | `diff/plan/apply` | Блокировать manual zones |
| `--idempotent-strict` | `diff/plan/apply` | Блокировать non-idempotent SQL |
| `--show-rollback` | `diff/apply` при SQL-выводе | Печатать rollback-секцию |
| `--prev <migrationId>` | `plan` | Ссылка на previous migration |
| `--verify` | `plan` | Проверить существующий plan-файл |
| `--verify-chain <dir\|file\|glob>` | `plan` | Проверить непрерывность цепочки plan-файлов |
| `--dry-run` | `apply` | Не выполнять SQL |
| `--preflight-only` | `apply` | Рассчитать preflight/decision без выполнения |
| `--rollback` | `apply` | Применять rollback (`down`) вместо `up` |
| `--allow-manual` | `apply` | Разрешить apply при manual zones |
| `--fail-on-unapproved-manual` | `apply` | Блокировать apply без подтверждённого plan |
| `--manual-approval-plan <file>` | `apply` | Plan с approved `manualSteps` |
| `--force` | `apply` | Игнорировать «уже применено» в истории |
| `--lock-timeout <sec>` | `apply` | Lock timeout (PostgreSQL) |
| `--tx-scope <auto\|all\|none>` | `apply` | Политика транзакции |
| `--continue-on-error` | `apply` | Продолжать после ошибок (только `--tx-scope=none`) |
| `--retry <n>` | `apply` | Кол-во retry при retriable DB ошибках |
| `--retry-base-ms <ms>` | `apply` | База backoff |
| `--retry-max-ms <ms>` | `apply` | Максимум backoff |
| `--actor <name>` | `apply` | Actor для `schema_migrations` |
| `--pre-hook <script>` | `apply` | Pre-hook (повторяемая опция) |
| `--post-hook <script>` | `apply` | Post-hook (повторяемая опция) |
| `--hook-env <NAME>` | `apply` | Доп. env vars для хуков (повторяемая опция) |
| `--hook-policy <any\|repo\|repo-strict>` | `apply` | Политика безопасности хуков |
| `--hook-allow-root <dir>` | `apply` | Доп. allowlist root для хуков (повторяемая опция) |
| `--hook-timeout <sec>` | `apply` | Таймаут хука (`0` отключает) |
| `--report-out <file>` | `apply` | Записать JSON-артефакт apply |
| `--limit <n>` | `status` | Лимит строк истории (`1..5000`) |

Ограничения/валидация опций:
- `--from` и `--from-mapping` нельзя комбинировать.
- `--to` и `--to-mapping` нельзя комбинировать.
- Mapping input (`--from-mapping`/`--to-mapping`) поддержан только для `diff` и `plan`; `apply` с mapping input не поддержан.
- `--continue-on-error` требует `--tx-scope=none`.
- `--retry` не совместим с `--continue-on-error`.
- `--retry-base-ms` не может быть больше `--retry-max-ms`.
- `schema plan --verify-chain` нельзя комбинировать с `--verify`.
- Для `schema plan` нужен `--out`, если не включён `--json`.

### Примеры

```bash
# export
php bin/archetype schema export --out schema.json --db pg --pretty

# diff (структурный)
php bin/archetype schema diff --from db --to schema.json --db pg --json

# diff (SQL)
php bin/archetype schema diff --from old.json --to new.json --sql --show-rollback

# diff (mapping target)
php bin/archetype schema diff --from db --to-mapping src/Mappers --db pg
php bin/archetype schema diff --from baseline.json --to-mapping src/Mappers --sql --show-rollback

# plan
php bin/archetype schema plan --from old.json --to new.json --out plans/2026-02-20.plan.json --pretty
php bin/archetype schema plan --from baseline.json --to-mapping src/Mappers --out plans/next.plan.json --pretty
php bin/archetype schema plan --verify-chain plans/*.json

# apply
php bin/archetype schema apply --from old.json --to new.json --db pg --preflight-only --json
php bin/archetype schema apply --from old.json --to new.json --db pg --allow-manual --report-out var/apply-report.json

# status
php bin/archetype schema status --db pg --limit 50
```

### Programmatic API

`SchemaTool::execute(SchemaOptions): SchemaResult`

`SchemaOptions` включает:
- базовые поля: `action`, `db`, `schema`, `out`, `from`, `to`, `fromMapping`, `toMapping`, `prev`, `verifyChain`, `statusLimit`
- формат: `json`, `pretty`, `sql`, `showRollback`
- strict-политики: `compatStrict`, `manualStrict`, `idempotentStrict`
- plan/apply: `verify`, `dryRun`, `preflightOnly`, `rollback`, `allowManual`, `failOnUnapprovedManual`, `manualApprovalPlan`, `force`
- apply policy: `lockTimeoutSeconds`, `txScope`, `stopOnError`, `retryAttempts`, `retryBaseDelayMs`, `retryMaxDelayMs`, `actor`
- hooks/report: `preHooks`, `postHooks`, `hookEnvAllowlist`, `hookPolicy`, `hookAllowedRoots`, `hookTimeoutSeconds`, `reportOut`

`SchemaResult`: `action`, `outPath`, `diff`, `sqlDiff`, `compatibility`, `plan`, `planInfo`, `status`, `applyInfo`, `applyReportPath`, `applied`, `skipped`, `dryRun`, `direction`, `executedStatements`, `json`, `pretty`.

---

## 🌱 seed — загрузка фикстур

```bash
php bin/archetype seed --in fixtures/ --db pg
```

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | SQL-файл или директория (обязательно) |
| `--db <driver>` | `pg` или `mysql` |
| `--schema <name>` | Override schema/database |
| `--pattern <glob>` | Маска файлов (по умолчанию `*.sql`) |
| `--truncate` | Truncate перед загрузкой |
| `--dry-run` | Показать план без выполнения |

### Programmatic API

`SeedTool::execute(SeedOptions): SeedResult`

`SeedOptions`: `inputPath`, `db`, `schema`, `pattern`, `truncate`, `dryRun`.

`SeedResult`: `dryRun`, `files`, `appliedFiles`, `totalStatements`.

---

## 🧪 ci-e2e — запуск E2E в CI

```bash
php bin/archetype ci-e2e
```

### Опции

| Опция | Описание |
|-------|----------|
| `--allow-single-db` | Разрешить запуск даже если настроена только одна БД |
| `--tests <csv>` | Список тест-файлов через запятую (override matrix) |
| `--tests-path <path>` | Путь для phpunit; если `--tests` не задан и путь отличается от `tests/E2E`, матрица отключается и запускается этот таргет |

### Поведение

- По умолчанию команда требует env **и для PG, и для MySQL**.
- Без `--allow-single-db`, если одной из БД нет: `E2E skipped (missing DB env for matrix (requires both PG and MySQL))`.
- С `--allow-single-db` skip только когда не настроены обе БД.
- Для каждого target формируется отдельный argv-вызов `phpunit`.

### Programmatic API

`CiE2eTool::buildPlan(?CiE2eOptions $options = null): CiE2ePlan`

`CiE2eOptions`: `testsPath`, `phpunitRelativePath`, `requireBothDbs`, `requiredTests`.

`CiE2ePlan`: `skip`, `skipReason`, `commands` (`list<list<string>>`), `commandSignatures`.

---

## 🚦 Exit-коды для CI

Основные коды:

| Код | Значение |
|-----|----------|
| `0` | Успех / корректный skip (`ci-e2e`) |
| `1` | Общая ошибка CLI/Tool |
| `2` | Ошибки валидации (`diagnostics`) или invalid-input в части tool-команд |
| `20` | `schema`: compatibility block (`--compat-strict`) |
| `21` | `schema`: manual block (`--manual-strict`/manual-zone policy) |
| `22` | `schema`: idempotency block (`--idempotent-strict`) |
| `23` | `schema`: rollback block |
| `24` | `schema`: approval block |
| `30` | I/O ошибка (`schema/xml:merge`) |
| `40` | DB ошибка (`schema apply`) |
| `41` | Hook ошибка (`schema apply`) |

По командам:
- `diagnostics`: `0` при отсутствии ошибок; `2` при parse/sql/schema errors.
- `l2-cache`: `2` при invalid bootstrap / unknown mapper / unsafe bootstrap policy path.
- `xml:merge`: `2` при `--strict` и конфликте merge.
- `schema`: ненулевой код зависит от политики/фазы (таблица выше).
- `ci-e2e`: возвращает код `phpunit`, если тесты реально выполнялись.

---

## 🔗 См. также

- [Диагностика](diagnostics.md)
- [Инструменты схемы](schema-tools.md)
- [XML-маппинг](xml-mapping.md)
- [Главная](../index.md)
