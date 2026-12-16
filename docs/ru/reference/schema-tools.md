# Инструменты работы со схемой

Команда `schema` сравнивает снимки PostgreSQL и MySQL и помогает проверить план миграции. Для загрузки SQL-файлов используйте `seed`.

## Формат снимка

Ключ `tables` обязателен. Для пустой схемы используйте `{"tables":{}}`. При чтении снимка из файла команда проверяет имена таблиц, секцию `columns`, строковый тип `type` и логический признак `nullable` у каждого столбца. Ошибка в структуре останавливает команду до генерации SQL.

## Обзор

`schema` поддерживает 5 действий:

| Команда | Назначение |
|---------|------------|
| `schema export` | Снимок структуры БД в JSON |
| `schema diff` | Структурный diff или SQL diff |
| `schema plan` | Генерация/верификация migration plan |
| `schema apply` | Применение SQL diff в БД |
| `schema status` | История `schema_migrations` |

Отдельно: `seed` для SQL-фикстур.

## Когда применять

Этот набор команд нужен не только “для миграций”, а чтобы сделать изменения схемы:
- предсказуемыми: всегда можно воспроизвести diff между двумя состояниями;
- проверяемыми: CI может заблокировать рискованные изменения до того, как они попадут в production;
- безопасными: manual зоны, неидемпотентный SQL и breaking-изменения можно принудительно останавливать.

Типовые сценарии:
- Нужно понять “что реально изменилось в БД” между ветками или окружениями.
- Нужен план миграции, который можно ревьюить как артефакт (JSON) и применять одинаково везде.
- Нужно применить diff на production с понятными стоперами: manual/rollback/idempotency/compatibility.
- Нужно подтвердить ручные шаги отдельно от автоматических (approval plan), чтобы не “продавить” опасные места.

### Пример из жизни

Сценарий: в релизе меняется таблица `users`.
- Разработчик добавляет колонку `status` и хочет сделать индексы.
- В тестовой базе всё “вроде работает”, но в production индексы могут занять время и потребовать ручного окна.
- Часть изменений выглядит как rename (или требует backfill), и генератор пометит это как manual zone.

Тогда типичный поток такой:
- `schema export` фиксирует состояния до/после в JSON.
- `schema diff --sql` показывает готовые statements и rollback (черновик).
- `schema plan` создаёт план-артефакт, который ревьюится вместе с релизом.
- `schema apply` в CI/production запускается со строгими политиками: без явного `--allow-manual` и без approved plan он упадёт, а не применит рискованные зоны “по умолчанию”.

## Подключение к БД и env

`schema` берёт параметры из `ARCHETYPE_SCHEMA_*`, а если их нет — из `ARCHETYPE_TEST_*`.

### PostgreSQL (минимум)

```bash
ARCHETYPE_SCHEMA_PG_HOST=localhost
ARCHETYPE_SCHEMA_PG_DB=myapp
ARCHETYPE_SCHEMA_PG_USER=postgres
```

Опционально: `ARCHETYPE_SCHEMA_PG_PASS`, `ARCHETYPE_SCHEMA_PG_PORT`, `ARCHETYPE_SCHEMA_PG_SSLMODE`.

### MySQL/MariaDB (минимум)

```bash
ARCHETYPE_SCHEMA_MYSQL_HOST=localhost
ARCHETYPE_SCHEMA_MYSQL_DB=myapp
ARCHETYPE_SCHEMA_MYSQL_USER=root
```

Или вместо `HOST`: `ARCHETYPE_SCHEMA_MYSQL_SOCKET`.
Опционально: `ARCHETYPE_SCHEMA_MYSQL_PASS`, `ARCHETYPE_SCHEMA_MYSQL_PORT`, `ARCHETYPE_SCHEMA_MYSQL_CHARSET`.

### Дополнительно

- Если `--db` не передан, драйвер пытается определиться по env (`PG` приоритетнее `MYSQL`).
- Размер JSON snapshot/plan ограничен (по умолчанию 50 MiB), override: `ARCHETYPE_SCHEMA_MAX_JSON_BYTES`.

## Schema export

```bash
php vendor/bin/archetype schema export --out schema.json --db pg --pretty
```

Когда полезно:
- Перед любыми изменениями схемы: зафиксировать baseline (то, с чем сравниваемся).
- Для расследования: быстро сравнить “что на самом деле на окружении” без доступа к миграциям.

### Что делает

- Подключается к БД.
- Экспортирует таблицы/колонки/PK/FK/индексы.
- Пишет JSON в `--out`.

### Опции

| Опция | Описание |
|-------|----------|
| `--out <file>` | Файл snapshot (обязательно) |
| `--db <pg\|mysql>` | Драйвер |
| `--schema <name>` | Имя схемы/БД |
| `--pretty` | Форматированный JSON |

## Schema diff

```bash
# DB -> file
php vendor/bin/archetype schema diff --from db --to schema.json --db pg

# file -> DB
php vendor/bin/archetype schema diff --from schema.json --to db --db pg

# file -> file (JSON diff)
php vendor/bin/archetype schema diff --from old.json --to new.json --json --pretty

# file -> file (SQL diff)
php vendor/bin/archetype schema diff --from old.json --to new.json --sql --show-rollback
```

### Опции

| Опция | Описание |
|-------|----------|
| `--from <db\|file>` | Источник (обязательно) |
| `--to <db\|file>` | Цель (обязательно) |
| `--db <pg\|mysql>` | Драйвер, если участвует `db` |
| `--schema <name>` | Имя схемы/БД |
| `--json` | JSON-вывод |
| `--pretty` | Pretty JSON |
| `--sql` | SQL diff вместо структурного |
| `--show-rollback` | Для SQL-вывода: печатать rollback секцию |
| `--compat-strict` | Блокировать breaking compatibility (для структурного diff) |
| `--manual-strict` | Блокировать manual migration zones (для SQL diff) |
| `--idempotent-strict` | Блокировать non-idempotent SQL (для SQL diff) |

### Mapping-derived input

Вместо JSON-снапшота в качестве источника/цели можно указать директорию с XML mapping:

```bash
# DB baseline vs mapping target
php vendor/bin/archetype schema diff --from db --to-mapping src/Mappers --db pg

# JSON baseline vs mapping target (SQL diff)
php vendor/bin/archetype schema diff --from baseline.json --to-mapping src/Mappers --sql --show-rollback
```

| Опция | Описание |
|-------|----------|
| `--from-mapping <dir>` | Директория с XML mapping (вместо `--from`) |
| `--to-mapping <dir>` | Директория с XML mapping (вместо `--to`) |

Правила:
- `--from-mapping` и `--from` нельзя использовать одновременно (аналогично для `--to`);
- поддержано для `diff` и `plan`; `apply` с mapping input **не поддержан** — для apply используйте snapshot или db inputs (`--from`/`--to`);
- XML discovery рекурсивный с защитой от symlink-escape;
- mapping XML должен содержать `table` на `<resultMap>`, `dbType` и `nullable` на `<id>`/`<result>`;
- `<id>` получает implicit NOT NULL; `<result>` требует explicit `nullable`;
- foreign keys не извлекаются в текущей версии (`foreignKeys: []` в snapshot);
- driver разрешается из counterpart snapshot (DB или JSON).

#### First-scope ограничения

- Текущий frontend: только XML (attribute frontend в планах).
- Foreign keys не извлекаются.
- `schema apply` с mapping input не поддержан.
- Schema metadata должен быть explicit — нет inference из `cast`.

### Структурный diff

Сравнивает:
- таблицы;
- колонки (`type/nullable/default`);
- primary keys;
- foreign keys;
- индексы.

### SQL diff

Возвращает:
- `warnings`;
- `manual` (manual migration zones);
- `risk` (safe/recheck/manual);
- `rollbackPolicy`;
- `idempotent`, `idempotencyWarnings`;
- `statements`, `rollback`.

Когда полезно:
- В PR/ревью: увидеть “что реально поедет в БД”, а не только PHP-миграции.
- Для планирования окна: manual zones и риск-профиль помогают заранее понять, где нужна ручная работа.
- Для CI gate: `--compat-strict/--manual-strict/--idempotent-strict` превращают diff в проверку политики.

## Schema plan

Команда формирует `schema-migration-plan` (JSON), пригодный для хранения в VCS.

```bash
php vendor/bin/archetype schema plan --from old.json --to new.json --out plans/2026-02-20.plan.json --pretty

# Mapping-derived target
php vendor/bin/archetype schema plan --from baseline.json --to-mapping src/Mappers --out plans/next.plan.json --pretty
```

### Опции

| Опция | Описание |
|-------|----------|
| `--from <db\|file>` | Источник (обязательно) |
| `--to <db\|file>` | Цель (обязательно) |
| `--out <file>` | Куда записать plan (обязательно, если нет `--json`) |
| `--json` | Печатать plan в stdout |
| `--pretty` | Pretty JSON |
| `--prev <migrationId>` | `prev` ссылка в цепочке |
| `--verify` | Проверить существующий `--out` plan против пересчёта |
| `--verify-chain <dir\|file\|glob>` | Проверить связность цепочки plan-файлов |
| `--manual-strict` | Блокировать manual zones |
| `--idempotent-strict` | Блокировать non-idempotent SQL |

Ограничения:
- `--verify-chain` нельзя комбинировать с `--verify`;
- для `--verify` нужен существующий `--out`;
- без `--json` нужен `--out`.

Когда полезно:
- Когда вы хотите хранить “план применения” как артефакт релиза и ревьюить его отдельно.
- Когда в SQL diff есть manual steps: plan можно использовать как основу для approval (подтверждения) в apply.

## Schema apply

Применяет SQL diff между `--from` и `--to` в БД и пишет историю в `schema_migrations`.

```bash
# Preflight-only
php vendor/bin/archetype schema apply --from old.json --to new.json --db pg --preflight-only --json

# Реальное применение
php vendor/bin/archetype schema apply --from old.json --to new.json --db pg --allow-manual --actor ci-bot
```

### Режимы

- Execute: обычное применение.
- `--dry-run`: SQL не исполняется.
- `--preflight-only`: только preflight-решение/отчёт, без hard-fail.
- `--rollback`: применять `down` вместо `up`.

### Политики и безопасные блокировки

| Опция | Назначение |
|-------|------------|
| `--compat-strict` | Блокировать apply при breaking compatibility |
| `--manual-strict` | Блокировать apply при manual zones |
| `--idempotent-strict` | Блокировать apply при non-idempotent SQL |
| `--allow-manual` | Разрешить apply при manual zones |
| `--fail-on-unapproved-manual` | Блокировать apply, если manual steps не подтверждены в plan |
| `--manual-approval-plan <file>` | Plan с approved `manualSteps` |
| `--force` | Игнорировать «already applied» в истории |

Важно: если SQL diff содержит manual zones, `schema apply` по умолчанию блокируется.
Для продолжения нужно явно указать `--allow-manual` или использовать подтверждение через `--fail-on-unapproved-manual --manual-approval-plan ...`.

Зачем это нужно (безопасность и контроль риска):
- `--manual-strict` защищает от ситуации “генератор не уверен, что это безопасно”, а вы всё равно применили автоматически.
- `--idempotent-strict` полезен для CI и повторных прогонов: неидемпотентный SQL может сломать повторный apply или оставить систему в полу-состоянии.
- `--compat-strict` нужен, когда есть внешний контракт: приложения/сервисы/реплики ожидают старые поля, и breaking изменение надо ловить до production.
- `--fail-on-unapproved-manual` переводит ручные зоны в “нужно явное подтверждение”: это снижает риск случайного запуска опасного шага одной командой.

### Транзакции/retry

| Опция | Описание |
|-------|----------|
| `--tx-scope <auto\|all\|none>` | Политика транзакции (`auto` по умолчанию) |
| `--continue-on-error` | Продолжать после ошибки (только при `--tx-scope=none`) |
| `--retry <n>` | Кол-во retry попыток |
| `--retry-base-ms <ms>` | База backoff |
| `--retry-max-ms <ms>` | Максимум backoff |
| `--lock-timeout <sec>` | Lock timeout для PostgreSQL |

Ограничения:
- `--continue-on-error` требует `--tx-scope=none`;
- `--retry` несовместим с `--continue-on-error`;
- `--retry-base-ms <= --retry-max-ms`.

Поведение `--tx-scope`:
- `auto`: оборачивает apply в транзакцию только для PostgreSQL; для MySQL транзакция не используется.
- `all`: всегда пытаться выполнять apply в транзакции.
- `none`: никогда не открывать транзакцию (и только тогда доступен `--continue-on-error`).

### Hooks и отчёт

| Опция | Описание |
|-------|----------|
| `--pre-hook <script>` | Pre-hook (repeatable) |
| `--post-hook <script>` | Post-hook (repeatable) |
| `--hook-env <NAME>` | Доп. env vars для хуков |
| `--hook-policy <any\|repo\|repo-strict>` | Политика безопасности хуков |
| `--hook-allow-root <dir>` | Доп. allowlist root |
| `--hook-timeout <sec>` | Таймаут хука (`0` отключает) |
| `--report-out <file>` | JSON-артефакт apply (`sqlDiff` + `apply`) |
| `--actor <name>` | Actor в истории миграций |

`actor` также может браться из `ARCHETYPE_SCHEMA_ACTOR`, затем fallback к `USER/USERNAME`.

Рекомендации по безопасности хуков:
- По умолчанию `--hook-policy=any` (максимально “разрешающий”). В CI и на production лучше использовать `--hook-policy=repo-strict`.
- `repo`: разрешает выполнять только хуки внутри repoRoot.
- `repo-strict`: дополнительно пытается блокировать небезопасные сценарии (например world-writable файлы, если ОС это позволяет).
- Используйте `--hook-env` как allowlist: по умолчанию окружение хука изолировано, и это специально сделано, чтобы случайно не утекли секреты в stdout/stderr хука.

## Schema status

Показывает агрегированное состояние `schema_migrations`.

```bash
php vendor/bin/archetype schema status --db pg --limit 100 --json --pretty
```

### Опции

| Опция | Описание |
|-------|----------|
| `--db <pg\|mysql>` | Драйвер |
| `--schema <name>` | Имя схемы/БД |
| `--limit <n>` | Лимит строк истории (по умолчанию `100`, максимум `5000`) |
| `--json` | JSON-вывод |
| `--pretty` | Pretty JSON |

В JSON-ответе:
- `tableExists`;
- `summary` (`total/success/failed/running/other/lastAppliedAt`);
- `rows` (последние записи истории).

Когда полезно:
- В CI/CD: проверить “что уже применено” перед выкладкой.
- При инцидентах: увидеть последнюю миграцию, actor и статус (success/failed/running).

## Ограничения SQL diff --sql

Фактическое поведение генератора:

| Сценарий | Статус | Поведение |
|----------|:------:|-----------|
| Добавление/удаление таблиц | Да | `CREATE TABLE` / `DROP TABLE` |
| Добавление/удаление колонок | Да | `ALTER TABLE ... ADD/DROP COLUMN` |
| Изменение `type/nullable/default` | Да | `ALTER COLUMN` (PG) / `MODIFY COLUMN` (MySQL) |
| Изменения PK/index/FK | Да | Drop/Add для соответствующих объектов |
| Rename table/column | Частично | Детектируется как кандидат в manual zone |
| Backfill/data migration | Нет | Не генерируется автоматически |
| Драйверы кроме `pg/mysql` | Нет | SQL generator не поддерживает |

Практика для production: воспринимать `--sql` как черновик и дописывать data migration вручную.

## Seed — загрузка фикстур

Сначала выполните `seed --dry-run` и проверьте список файлов. В PostgreSQL параметр `--schema` задаёт схему поиска, в MySQL и MariaDB выбирает базу для очистки и выполнения SQL. Флаг `--truncate` очищает таблицы до загрузки, оставляя `schema_migrations`. Используйте отдельную базу с тестовыми данными.

```bash
php vendor/bin/archetype seed --in fixtures/ --db pg
```

| Опция | Описание |
|-------|----------|
| `--in <path>` | SQL-файл или директория (обязательно) |
| `--db <pg\|mysql>` | Драйвер |
| `--schema <name>` | Схема PostgreSQL или база MySQL для команды |
| `--pattern <glob>` | Маска файлов (`*.sql` по умолчанию) |
| `--truncate` | Очистить таблицы перед загрузкой |
| `--dry-run` | Показать найденные файлы без исполнения |

## Рабочий процесс

### 1) Зафиксировать baseline

```bash
php vendor/bin/archetype schema export --out migrations/v001.snapshot.json --db pg --pretty
```

### 2) После изменений схемы

```bash
php vendor/bin/archetype schema export --out migrations/v002.snapshot.json --db pg --pretty
php vendor/bin/archetype schema plan --from migrations/v001.snapshot.json --to migrations/v002.snapshot.json --out migrations/v002.plan.json --pretty
```

### 3) Проверить и применить

```bash
php vendor/bin/archetype schema diff --from migrations/v001.snapshot.json --to migrations/v002.snapshot.json --sql --show-rollback
php vendor/bin/archetype schema apply --from migrations/v001.snapshot.json --to migrations/v002.snapshot.json --db pg --allow-manual --report-out var/schema-apply.json
```

### Mapping-driven workflow (альтернатива)

Если mapping XML содержит schema metadata (`table`, `dbType`, `nullable`, indexes):

```bash
# 1. Зафиксировать baseline из БД
php vendor/bin/archetype schema export --out baseline.json --db pg --pretty

# 2. Diff mapping target vs baseline
php vendor/bin/archetype schema diff --from baseline.json --to-mapping src/Mappers --sql

# 3. Сгенерировать plan
php vendor/bin/archetype schema plan --from baseline.json --to-mapping src/Mappers --out migration.plan.json --pretty

# 4. Применить (mapping input не используется напрямую — через plan или snapshot)
php vendor/bin/archetype schema apply --from baseline.json --to new-state.json --db pg
```

### 4) Контроль в CI

```bash
php vendor/bin/archetype schema status --db pg --json
php vendor/bin/archetype diagnostics --in mappers/ --schema --strict
```

> `diagnostics` берёт подключение из `ARCHETYPE_TEST_*` переменных окружения.

## См. также

- [CLI-команды](cli-reference.md) — полный справочник
- [Диагностика](diagnostics.md) — валидация XML и SQL
- [Тестирование](../cookbook/testing.md) — фикстуры через seed
- [Главная](../index.md) — навигация
