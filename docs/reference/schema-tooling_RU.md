# Schema tooling (export + diff + SQL + status)

Минимальный набор для работы со схемой БД:
- **export** — снять текущую структуру БД в JSON;
- **diff** — сравнить два снапшота или БД ↔ снапшот;
- **diff --sql** — best‑effort SQL‑скрипт миграции.
- **status** — read-only статус `schema_migrations` (история применений).

> Это не полноценный миграционный движок, а базовый фундамент для контроля схемы.

## Команды

### Export
```
php bin/archetype schema export --out schema.json --db pg
```

### Diff
```
# DB -> файл
php bin/archetype schema diff --from db --to schema.json --db pg

# файл -> DB
php bin/archetype schema diff --from schema.json --to db --db pg

# файл -> файл
php bin/archetype schema diff --from schema-old.json --to schema-new.json

# SQL‑diff
php bin/archetype schema diff --from schema-old.json --to schema-new.json --sql

# SQL‑diff + rollback секция
php bin/archetype schema diff --from schema-old.json --to schema-new.json --sql --show-rollback

# strict compatibility check (exit code != 0 при breaking изменениях)
php bin/archetype schema diff --from schema-old.json --to schema-new.json --compat-strict

# strict manual zones (exit code != 0, если нужна ручная миграция)
php bin/archetype schema diff --from schema-old.json --to schema-new.json --sql --manual-strict

# strict idempotency (exit code != 0, если SQL не идемпотентен)
php bin/archetype schema diff --from schema-old.json --to schema-new.json --sql --idempotent-strict

# migration plan (M1.1): build plan.json artifact
php bin/archetype schema plan --from schema-old.json --to schema-new.json --out plan.json --pretty

# migration plan c prev-link (M1.3)
php bin/archetype schema plan --from schema-old.json --to schema-new.json --out plan.json --prev m_0123abc456de --pretty

# migration plan to stdout (JSON contract)
php bin/archetype schema plan --from schema-old.json --to schema-new.json --json --pretty

# migration plan verify (CI consistency check against saved plan.json)
php bin/archetype schema plan --from schema-old.json --to schema-new.json --out plan.json --verify

# migration chain verify (baseline -> ... -> head)
php bin/archetype schema plan --verify-chain migrations/

# migration chain verify (glob)
php bin/archetype schema plan --verify-chain "migrations/*.json"

# apply (up) — применить SQL diff в БД
php bin/archetype schema apply --from schema-old.json --to schema-new.json --db pg

# apply с явной policy (M2.1)
php bin/archetype schema apply --from schema-old.json --to schema-new.json \
  --tx-scope=auto --retry=2 --retry-base-ms=50 --retry-max-ms=500

# apply без stop-on-error (только без transaction scope)
php bin/archetype schema apply --from schema-old.json --to schema-new.json \
  --tx-scope=none --continue-on-error

# apply rollback (down)
php bin/archetype schema apply --from schema-old.json --to schema-new.json --db pg --rollback

# apply dry-run (без выполнения SQL)
php bin/archetype schema apply --from schema-old.json --to schema-new.json --dry-run

# apply preflight-only (без SQL и history)
php bin/archetype schema apply --from schema-old.json --to schema-new.json --preflight-only

# apply с явным подтверждением manual zones
php bin/archetype schema apply --from schema-old.json --to schema-new.json --allow-manual

# apply повторно даже если migrationId уже в history
php bin/archetype schema apply --from schema-old.json --to schema-new.json --force

# apply с actor для расширенной history
php bin/archetype schema apply --from schema-old.json --to schema-new.json --db pg --actor deploy-bot

# apply с pre/post hooks (repeatable)
php bin/archetype schema apply --from schema-old.json --to schema-new.json --db pg \
  --pre-hook ./scripts/pre-check.sh \
  --post-hook ./scripts/post-verify.sh \
  --hook-policy repo-strict \
  --hook-allow-root ./scripts \
  --hook-timeout 120

# apply в production c обязательным approval-plan для manual zones
php bin/archetype schema apply --from schema-old.json --to schema-new.json --db pg \
  --fail-on-unapproved-manual \
  --manual-approval-plan plan.json

# apply с записью JSON отчёта для CI (apply-report.json)
php bin/archetype schema apply --from schema-old.json --to schema-new.json \
  --dry-run --report-out apply-report.json --pretty

# status (read-only история миграций, по умолчанию limit=100)
php bin/archetype schema status --db pg

# status в JSON для CI/monitoring
php bin/archetype schema status --db mysql --limit 200 --json --pretty
```

## Опции
- `--db pg|mysql` — выбор драйвера (если не задан, пытается определить по env).
- `--schema <name>` — имя схемы/БД (если не задано, берётся current_schema/database()).
- `--limit <N>` — для `status`: максимальное число записей history (по умолчанию `100`, clamp `1..5000`).
- `--hook-env <VAR>` — для `apply`: доп. env переменные, которые можно пробросить в hooks (repeatable).
- `--hook-policy any|repo|repo-strict` — для `apply`: security policy для hook scripts:
  - `any` (default): текущий behavior, без ограничений по пути (backwards compatible).
  - `repo`: разрешать только hooks внутри `repoRoot` (рекомендуется для CI).
  - `repo-strict`: `repo` + запрет world-writable hooks + (если доступно) owner==euid + shebang interpreter allowlist (`sh/bash/dash/ash/zsh/php`, включая `/usr/bin/env <allowed>`); для `env` разрешён только bare command token (без path-сегментов).
  - `repo-strict`: hook env фиксирует `PATH` на safe value (`/usr/local/bin:/usr/bin:/bin`) для deterministic resolution `#!/usr/bin/env <allowed>`.
  - `repo-strict`: `--hook-env` блокирует denylist переменных interpreter/loader override (`BASH_ENV`, `ENV`, `LD_PRELOAD`, `PHPRC`, `PHP_INI_SCAN_DIR`, и др.).
- `--hook-allow-root <dir>` — для `apply`: дополнительный allowlist корней для hook scripts (repeatable, optional).
  - если указан хотя бы один `--hook-allow-root`, каждый hook обязан находиться внутри одного из разрешённых корней.
  - при `--hook-policy repo|repo-strict` каждый `--hook-allow-root` тоже должен быть внутри `repoRoot` (fail-fast иначе).
- `--hook-timeout <seconds>` — для `apply`: timeout выполнения одного hook-а (по умолчанию `300`, `0` отключает timeout).
  - для `--hook-policy repo-strict` значение `0` запрещено.
- `--json` — JSON‑вывод diff.
- `--pretty` — pretty‑print JSON.
- `--sql` — вывести SQL‑миграцию (best‑effort).
- `--compat-strict` — завершать команду с ошибкой, если обнаружены breaking compatibility изменения.
- `--manual-strict` — завершать команду с ошибкой, если обнаружены manual migration zones.
- `--idempotent-strict` — завершать команду с ошибкой, если SQL diff не идемпотентен.
- `--show-rollback` — для `--sql` дополнительно выводить rollback SQL (best‑effort).
- `--dry-run` — для `apply` не выполнять SQL, только рассчитать и показать план.
- `--preflight-only` — для `apply` только preflight decision/report (`apply|block`) без SQL/history.
- `--rollback` — для `apply` выполнить down SQL вместо up.
- `--allow-manual` — разрешить `apply`, даже если есть manual migration zones.
- `--fail-on-unapproved-manual` — для `apply` блокировать выполнение, пока manual steps не подтверждены в approval-plan.
- `--manual-approval-plan <file>` — путь к `plan.json` с подтверждёнными `migration.manualSteps` (`approved|done`) для strict apply.
- `--report-out <file>` — для `apply` сохранить JSON-артефакт выполнения (`apply-report.json`).
- `--force` — выполнить `apply`, даже если `migrationId + direction` уже есть в `schema_migrations`.
- `--verify` — для `plan` проверить существующий `plan.json` на консистентность (`id/checksum`) и совпадение с текущей генерацией.
- `--prev <migrationId>` — для `plan` зафиксировать ссылку на предыдущую миграцию (`prev`) в контракте.
- `--verify-chain <path|glob>` — для `plan` проверить всю цепочку планов (`baseline -> ... -> head`) на дубли/дыры/ветвления/циклы.
- `--lock-timeout <sec>` — lock timeout (Postgres, `SET LOCAL lock_timeout`) для `apply`.
- `--tx-scope auto|all|none` — transaction scope для `apply`:
  - `auto`: сейчас `pgsql=true`, остальные драйверы без явной транзакции.
  - `all`: принудительно пытаться выполнять `apply` в транзакции.
  - `none`: без явной транзакции.
- `--continue-on-error` — не останавливать выполнение `apply` на первой ошибке SQL (требует `--tx-scope=none`).
- `--retry <N>` — число повторов `apply` при retriable DB‑ошибках (deadlock/serialization).
- `--retry-base-ms` / `--retry-max-ms` — backoff‑параметры для retry.
- `--actor <name>` — actor, записываемый в `schema_migrations.actor`.
- `--pre-hook <path>` — pre-apply hook script (можно указывать несколько раз).
- `--post-hook <path>` — post-apply hook script (можно указывать несколько раз).

Rollback policy (M2.2):
- если `rollbackPolicy.mode = manual-only`, то `schema apply --rollback` блокируется по умолчанию;
- для осознанного override требуется `--allow-manual`;
- причины блокировки возвращаются в `rollbackPolicy.reasons`.

Production guard (M3.3):
- при `--fail-on-unapproved-manual` и наличии manual zones команда требует `--manual-approval-plan`;
- plan должен быть консистентным и соответствовать текущему diff (`up/down/manual/rollbackPolicy`);
- все `migration.manualSteps[].status` должны быть `approved` или `done`.
- для fail-fast bootstrap/CI проверки wiring strict profile использовать `SchemaApplyPolicy::assertProductionSafe($options, '<target>')`.
- `<target>` в `assertProductionSafe($options, '<target>')` должен быть canonical one-line printable label
  (non-empty, без leading/trailing whitespace, без control chars, длина <= 128), иначе guard завершится fail-fast.

## Env
По умолчанию берутся переменные `ARCHETYPE_SCHEMA_*`, а если их нет — `ARCHETYPE_TEST_*`:

Postgres:
```
ARCHETYPE_SCHEMA_PG_HOST=postgres
ARCHETYPE_SCHEMA_PG_DB=default
ARCHETYPE_SCHEMA_PG_USER=default
ARCHETYPE_SCHEMA_PG_PASS=secret
```

MySQL/MariaDB:
```
ARCHETYPE_SCHEMA_MYSQL_HOST=mariadb
ARCHETYPE_SCHEMA_MYSQL_DB=default
ARCHETYPE_SCHEMA_MYSQL_USER=root
ARCHETYPE_SCHEMA_MYSQL_PASS=root
```

Input limits:
- `ARCHETYPE_SCHEMA_MAX_JSON_BYTES` — max размер JSON input-файлов (snapshots и `plan.json`) в байтах.
  - default: `52428800` (50 MiB)
  - если файл больше лимита, команда завершается fail-fast (защита от memory pressure/DoS)
  - override: явно увеличь значение в окружении (делай это только для доверенных артефактов)

## Что сравнивается (MVP+)
- таблицы,
- колонки (тип/nullable/default),
- первичный ключ,
- foreign keys,
- индексы (non‑PK), в т.ч. unique.

## Compatibility checks
`schema diff` дополнительно вычисляет `compatibility`:
- `breaking`: удаление таблиц/колонок, смена типа колонки, ужесточение nullable (`NULL -> NOT NULL`);
- `warnings`: потенциально рискованные, но не обязательно breaking изменения.

В `--json` режиме секция `compatibility` возвращается вместе с обычным diff.

## Schema lifecycle (MVP)
В `--sql` режиме теперь возвращаются/печатаются:
- `statements` — SQL для применения (up);
- `rollback` — SQL для отката (down, best‑effort);
- `manual` — ручные зоны (rename-кандидаты, data migration, destructive drop);
- `idempotent` и `idempotencyWarnings` — оценка, можно ли безопасно повторно запускать SQL.
- `risk` — оценка риска SQL шагов по направлениям `up/down`:
  - `overall`: `safe|recheck|manual`,
  - `summary`: количество шагов по уровням,
  - `steps`: покомандная классификация (`index`, `direction`, `level`, `reason`, `statement`).

В `schema apply`:
- выполняется выбранное направление (`up` по умолчанию, `--rollback` для `down`);
- перед выполнением формируется preflight (`compatibility + idempotency + manual policy`) с итоговым `decision`;
- ведётся history в таблице `schema_migrations`;
- повторный запуск того же `migrationId + direction` помечается как `skipped` (если не указан `--force`).
- history хранит расширенные поля: `status`, `started_at`, `finished_at`, `error`, `checksum`, `actor`.

`--preflight-only` (apply mode):
- не выполняет SQL и не пишет history;
- возвращает итоговый `decision` (`apply|block`) и список `reasons`;
- полезен для CI-этапа gate перед реальным apply.

`migrationId` вычисляется детерминированно из направления и SQL‑плана diff.
`--force` полезен для ручного переигрывания миграции.

Практика применения:
1. `schema diff --sql --manual-strict --idempotent-strict` в CI.
2. Если есть `manual` зоны, готовить ручную миграцию (`rename/data backfill`) и только потом auto SQL.
3. Применять через `schema apply` (с `--dry-run` в preview, без него в execution).
4. Для prod хранить `up/down` вместе с ревью, а не генерировать «на лету» в момент deploy.

JSON для `schema apply --json`:
- `sqlDiff`: полный diff-план (`statements`, `rollback`, `manual`, `idempotency`, `risk`).
- `apply`: execution summary (`mode`, `direction`, `migrationId`, `statementsTotal`, `applied`, `skipped`, `forced`, `historyRecorded`, `failedStatements`, `policy`).
  - `preflight`: результат обязательной проверки перед apply (`decision`, `reasons`, `compatibility`, `idempotency`, `manualPolicy`).
    - `mode=preflight` означает запуск через `--preflight-only`.
  - `policy`: `txScope`, `txEffective`, `stopOnError`, `retryAttempts`, `retryUsed`, `attempts`, `retryBaseDelayMs`, `retryMaxDelayMs`, `lockTimeoutSeconds`.
  - `history`: `status`, `startedAt`, `finishedAt`, `error`, `checksum`, `actor`.
  - `hooks`: отчёт по hook-скриптам (`pre[]`, `post[]`).
  - `rollbackPolicy`: `mode` (`auto|manual-only`) + `reasons[]`.
- `reportPath` (опционально): путь к JSON-артефакту, если указан `--report-out`.

Если команда запущена с `--json` и завершается ошибкой, возвращается машинно-читаемый envelope:
```json
{
  "ok": false,
  "action": "apply",
  "error": {
    "message": "Breaking compatibility changes detected (1): ...",
    "code": 20
  }
}
```

Machine-readable exit codes:
- `1` — generic tool error.
- `2` — invalid input/options.
- `20` — compatibility strict block.
- `21` — manual zones block.
- `22` — idempotency strict block.
- `23` — rollback policy block.
- `24` — manual approval block.
- `30` — I/O artifact/serialization error.
- `40` — DB/apply execution error.
- `41` — hook execution error.

`schema status`:
- не выполняет SQL-миграции и не модифицирует БД;
- читает `schema_migrations` (если таблицы нет — возвращает `tableExists=false`);
- в JSON отдаёт:
  - `driver`, `schema`, `tableExists`, `limit`,
  - `summary` (`total/success/failed/running/other/lastAppliedAt`),
  - `rows[]` (migrationId/direction/status/statementsCount/timestamps/checksum/actor/error).

Контракт pre/post hooks (`schema apply`):
- hook должен быть существующим и executable файлом (иначе apply завершается ошибкой до SQL).
- pre hooks выполняются перед apply, post hooks — после apply/dry-run.
- любой non-zero exit code hook-а блокирует выполнение и завершает команду ошибкой.
- timeout hook-а (`--hook-timeout`) блокирует выполнение и завершает команду ошибкой.
- hook получает JSON payload через `stdin` (предсказуемый формат).
- в production/CI рекомендуется `--hook-policy repo-strict` и хранить hook scripts в репозитории (избегать `/tmp` и внешних путей).
- для production/CI дополнительно рекомендуется явно задать `--hook-allow-root` (например `./scripts/hooks`), чтобы ограничить locations даже внутри репозитория.
- в `repo-strict` hook должен начинаться с shebang и использовать allowlisted interpreter.
- для `#!/usr/bin/env ...` в `repo-strict` использовать только имя команды (`sh/bash/dash/ash/zsh/php`) без `/path/to/interpreter`.
- в `repo-strict` hook запускается с фиксированным `PATH` (`/usr/local/bin:/usr/bin:/bin`), внешний `PATH` процесса не используется.
- в `repo-strict` `--hook-env` не может разрешать denylist переменные interpreter/loader override (`BASH_ENV`, `ENV`, `LD_PRELOAD`, `PHPRC`, `PHP_INI_SCAN_DIR`, и др.).
- hook не получает весь env процесса: по умолчанию пробрасывается только безопасный allowlist runtime-переменных.
- для точечного проброса секрета/переменной используй `--hook-env NAME` (repeatable).
- hook получает env переменные:
  - `ARCHETYPE_SCHEMA_HOOK_STAGE` (`pre|post`)
  - `ARCHETYPE_SCHEMA_HOOK_ACTION` (`apply`)
  - `ARCHETYPE_SCHEMA_HOOK_DIRECTION` (`up|down`)
  - `ARCHETYPE_SCHEMA_HOOK_MODE` (`execute|dry-run`)
  - `ARCHETYPE_SCHEMA_HOOK_MIGRATION_ID`
  - `ARCHETYPE_SCHEMA_HOOK_STATEMENTS_TOTAL`
  - `ARCHETYPE_SCHEMA_HOOK_MANUAL_COUNT`
  - `ARCHETYPE_SCHEMA_HOOK_APPLIED`, `ARCHETYPE_SCHEMA_HOOK_SKIPPED`
  - `ARCHETYPE_SCHEMA_HOOK_FAILED_STATEMENTS`

JSON для `schema plan --json`:
- `version`: версия контракта плана (сейчас `1`).
- `kind`: тип документа (`schema-migration-plan`).
- `migration.id`: короткий детерминированный id (`m_<12 hex>`).
- `migration.prev`: id предыдущей миграции (`m_<12 hex>`) или `null` для baseline.
- `migration.checksum`: полный checksum плана (sha1).
- `migration.source`: исходные входы (`from`/`to`).
- `migration.statements.up|down`: SQL для применения/отката.
- `migration.manual`: manual зоны (если есть).
- `migration.manualSteps`: явный checklist для ручных зон (rename/data backfill/destructive review).
- `migration.risk`: классификация риска SQL шагов (`up/down`, `overall`, `summary`, `steps`).
- `migration.rollbackPolicy`: policy отката (`auto|manual-only`) и причины manual-only.
- `migration.idempotent` + `migration.idempotencyWarnings`: статус идемпотентности.

Консистентность `schema plan`:
- `migration.checksum` пересчитывается из (`driver`, `schema`, `prev`, `statements.up/down`, `manual`).
- `migration.id` должен быть равен `m_` + первые 12 символов `checksum`.
- `--verify` проверяет оба правила и совпадение текущей генерации с сохранённым `plan.json`.
- `--verify-chain` проверяет целостность набора планов: ровно один baseline, ровно один head, нет «дыр», дубликатов id, ветвлений и циклов.

Пример `schema apply --json`:
```bash
php bin/archetype schema apply \
  --from schema-old.json \
  --to schema-new.json \
  --db pg \
  --json --pretty
```

```json
{
  "sqlDiff": {
    "statements": [
      "ALTER TABLE users ADD COLUMN tenant_id INT NULL",
      "CREATE INDEX idx_users_tenant_id ON users (tenant_id)"
    ],
    "rollback": [
      "DROP INDEX idx_users_tenant_id",
      "ALTER TABLE users DROP COLUMN tenant_id"
    ],
    "manual": [],
    "idempotent": true,
    "idempotencyWarnings": []
  },
  "apply": {
    "mode": "execute",
    "direction": "up",
    "migrationId": "a1b2c3d4e5f6",
    "statementsTotal": 2,
    "applied": 2,
    "skipped": false,
    "forced": false,
    "historyRecorded": true
  }
}
```

Мини-шаблон для CI:
```bash
set -euo pipefail

php bin/archetype schema diff \
  --from schema-old.json \
  --to schema-new.json \
  --sql \
  --manual-strict \
  --idempotent-strict

php bin/archetype schema plan \
  --from schema-old.json \
  --to schema-new.json \
  --out plan.json \
  --pretty

php bin/archetype schema plan \
  --from schema-old.json \
  --to schema-new.json \
  --out plan.json \
  --verify

php bin/archetype schema apply \
  --from schema-old.json \
  --to schema-new.json \
  --dry-run \
  --json
```

## Ограничения
- Сложные схемы (нестандартные типы, computed columns, partial indexes, etc.) могут дать шум.
- `--sql` даёт best‑effort: PK drop/add для Postgres использует имя `{table}_pkey`.
- Expression/partial indexes могут быть пропущены.
