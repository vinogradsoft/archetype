# Roadmap

Документ фиксирует направления развития data mapper и критерии «готовности».  
Фокус: минимальный рантайм, максимум логики — в генерации.

## Принципы
- Минимум ветвлений в рантайме, максимум специализации в кодогенерации.
- Явные операции (без скрытой магии/change-tracking по умолчанию).
- Предсказуемые ошибки и строгая валидация XML.
- Кросс‑DBMS и HTTP поддерживаются одинаковой моделью данных.

## Критерии «готового» data mapper
- Стабильный API UoW/Mapper/Repository + прогнозируемые ошибки.
- Полный базовый маппинг: CRUD, relations, ownership, orphanRemoval, idStrategy.
- Управляемая загрузка графа: lazy/eager/batch + контроль N+1.
- Change‑tracking опционален и прозрачен, есть optimistic locking.
- Возможность оптимизировать SQL (batch/chunking/partial‑update/override SQL).
- Производительность измеряется (bench + micro‑bench), без регрессий.
- Документация/примеры и e2e‑тесты на Postgres/MySQL.

## База (есть сейчас)
- [x] XML‑спека v1, строгий парсинг и валидация.
- [x] CRUD и resultMap с генерацией мапперов/DA/конструкторов.
- [x] Write‑graph (insert/update/delete графа), ownership/orphanRemoval/detach.
- [x] Ownership `link` (N‑N) + `link/unlink/unlinkByOwner`.
- [x] IdentityMap (shared через MapperRegistry), attach/merge через `AttachMergeMapper`.
- [x] UoW с явными очередями и orphanRemoval.
- [x] SQL логирование (PDO/HTTP) + duration.
- [x] E2E интеграционные тесты для Postgres/MySQL (скипаются без env).

## Ближайшие шаги (short‑term)
- [x] Финализировать docs (RU/EN): UoW, ownership, orphanRemoval, idStrategy.
- [x] Примерные эталоны XML (минимальные «boilerplate» шаблоны) — опционально.
- [x] Документация по запуску e2e/laradock и окружению.
- [x] Бенч‑скрипт на типовых сценариях (CRUD + writeGraph).

## План по версиям (порядок работ)
Ниже — «слои» готовности. Этапы 1‑10 остаются источником детальных чек‑листов.

### V1 Core (стабильный data mapper)
- [x] Этап 1: минимальный runtime (полностью).
- [x] Этап 2: полный data mapper (полностью).
- [x] Базовое SQL‑логирование (есть).
- [x] E2E тесты Postgres/MySQL (есть, с env).
- [x] Batch‑select chunking для relation‑select (если используем batch‑выборки).
- [x] Мини‑FAQ по типовым ошибкам и настройке.

### V1.1 Perf/Observability
- [x] Этап 3: наблюдаемость (метрики/уровни/diagnostics).
- [x] Bench + micro‑bench (есть).
- [x] Perf‑контроль/регрессии (бюджеты, метрики, CI‑гейты).
- [x] Prepared‑statement cache (управляемый, лимитируемый).
- [x] Настраиваемый chunking для IN/CASE (batchChunk в XML).
- [x] SQL профили (варианты запросов под один use‑case).

### V1.5 Advanced mapping
- [x] Этап 6: типы/embeddables/enum/композиты.
- [x] Этап 7: fetch‑стратегии, batch‑select, N+1 метрики.
- [x] Этап 8: Criteria/Query API, проекции, пагинация.

### V2 Enterprise
- [x] Этап 9: транзакции/locks/retry.
- [x] Этап 10: schema tooling (DDL/diff/fixtures).
- [x] Этап 5: упаковка/UX (CLI, шаблоны, примеры) — кроме гида миграции.

### V2.1 Scale & Operability (next)
- [x] Этап 11: scale/operability пакет.
- [x] Streaming / Cursor API для выборок (`iterate()/stream()`).
- [x] Read-only hydration режим (`noIdentity`/`readOnly` для DTO/проекций/массивов).
- [x] Bulk DML API без UoW (явные `UPDATE/DELETE WHERE ...`).
- [x] Upsert API по диалектам (PostgreSQL/MySQL).
- [x] Read/write splitting (replica/primary) со sticky-after-write.
- [x] Schema compatibility checks в `diagnostics/schema diff`.
- [x] Tracing hooks (OpenTelemetry/correlation id).
- [x] Slow query режим + опциональный EXPLAIN.
- [x] Soft delete / global filters как явные policy.
- [x] Audit policy (`created_at/updated_at/created_by`) как явная настройка.
- [x] Result cache (TTL) как явный opt-in.
- [x] Multi-tenancy policy (`tenant_id` scope/keys) как first-class.
- [x] Encryption/secret fields policy (через type-converters/policy).

### V2.2 Productization & Release Readiness (after V2.1)
- [x] Этап 12: стабилизация контракта, E2E-матрица, lifecycle миграций, hardening конкурентности, perf/observability в CI, release/DX.
- [x] Контрактная стабильность XML/API v1 + snapshot‑тесты генерации.
- [x] Полная E2E‑матрица PG+MySQL по ключевым сценариям.
- [x] Schema lifecycle: apply/rollback policy, idempotency, ручные зоны rename/data migration.
- [x] Concurrency hardening: default retry policy, правила optimistic/pessimistic, deadlock/serialization тесты.
- [x] Perf/observability в CI: perf budget, N+1 detector в debug, метрики statement cache/retries.
- [x] Release/DX: единая стабильная CLI точка, semver/changelog, starter template.

### V2.3 Modular XML Override Pipeline
- [x] Этап 13: модульный merge/override XML (vendor/app modules).
- [x] Семантический merge по mapper/resultMap/statement/sql-fragment (не text-merge).
- [x] Явная conflict policy + детерминированный порядок override.
- [x] Origin map (источник узла) для понятных ошибок parser/codegen/diagnostics.
- [x] Интеграция merge в `codegen`/`diagnostics` + отдельная команда `xml:merge`.

### V2.4 Throughput Optimization (next)
Цель — сократить накладные расходы managed-сценариев (flush/commit/orchestration), где codegen уже не является bottleneck.

#### Приоритет и стратегия
- [x] P1. Batched managed flush policy: одна транзакция на N операций (`flushEvery`, `transactionScope`) вместо `commit` на каждую операцию.
- [x] P2. Bulk/Upsert routing: массовые операции переводить на явный bulk API, не через `persist+flush` per-entity (`persistAll/removeAll` + bulk callback с fallback на managed batch).
- [x] P3. Statement cache policy: production-default `statement_cache_size > 0` + метрики hit/miss/eviction.
- [x] P4. Fast-path single-statement flush (опционально, с guard-условиями и явной policy безопасности).
- [ ] P5. PHP-only benchmark lane: отдельный канал измерений без DB I/O для оценки чистой цены ORM-слоя.

#### Совместимость внедрения
- [x] S1. Текущее поведение `UnitOfWork::flush()` сохранить как default (`per_flush`).
- [x] S2. Новые режимы сделать opt-in (`join_existing`, `flushEvery`, `no_transaction`/fast-path policy).
- [x] S3. Для retry/locking зафиксировать одинаковые правила между старым и новыми режимами.
- [x] S4. Добавить отдельные E2E/bench тесты, сравнивающие `per_flush` vs batched режимы.

## Этап 1: Минимальный runtime
Цель — убрать динамику там, где можно сгенерировать статический код.
- [x] Генерация «предсортированных» граф‑операций без топологической сортировки.
- [x] Специализация путей по ownership/deleteMode/orphanRemoval (без runtime‑ветвлений).
- [x] Жёсткая привязка property access (getter/reflection) в кодогенерации.
- [x] Проверка: нет условных ветвлений на hot‑path (select/insert/update/delete).
- [x] Batch‑update для owned‑коллекций (updateBatch).
- [x] Batch‑insert и batch‑delete для owned‑коллекций.
- [x] Batch‑detach для owned‑коллекций.
- [x] Статические блоки SQL для `<set>/<where>/<trim>` без runtime‑хелперов.

## Этап 2: Полный data mapper
- [x] Явный API для detached объектов (attach/merge) через `AttachMergeMapper` без fallback.
- [x] Тесты на attach/merge edge‑cases (conflicts, merge returns cached).
- [x] Политика конфликтов identity map (две сущности с одним id).
- [x] Опциональный change‑tracking (явный, отключаемый по умолчанию).
- [x] Частичные апдейты (patch‑like update по списку полей).
- [x] Явный режим работы с generated id в одном проекте (policy per mapper).
- [x] Allowlist полей для update (writeMap/write=update/both) + пересечение с auto‑diff.
- [x] Orphan removal by owner (bulk‑delete по owner id).

## Этап 3: Надёжность и наблюдаемость
- [x] Расширение SQL‑логирования: метрики, sampling, уровни.
- [x] Диагностические режимы (валидация SQL, тестовые проверки схемы).
- [x] Интеграции CI: прогон e2e при наличии env.
- [x] Документировать типовые ошибки и как их чинить (FAQ).
- [x] Diagnostics CLI: `--strict` и JSON‑отчёт для CI.

## Этап 4: Производительность
- [x] Бенчмарки против Doctrine/Cycle на одном наборе кейсов.
- [x] Бюджеты/регрессии по времени (perf‑guard).
- [x] Измерение памяти/CPU, фиксация регрессий.
- [x] Оптимизация bind/mapper‑хелперов под hot‑path.
- [x] Набор micro‑bench для критичных участков (bind/buildKey/identity).
- [x] Кеш prepared statements (управляемый, с лимитами).
- [x] Настраиваемый chunking для IN/CASE (batchChunk в XML).
- [x] Явные «SQL профили» (варианты запросов под один use‑case).

## Этап 5: Поставка/UX
- [x] Упаковка CLI/шаблонов, стандартная структура проекта.
- [x] Примеры «боевых» доменов (DB + HTTP + cross‑db).
- [x] E2E пример N‑N (link‑отношения).
- [ ] Гайд «миграции» с других ORM.

## Этап 6: Полный маппинг и типы
- [x] Embeddables/Value Objects + кастомные type‑конвертеры.
- [x] Enum/Scalar types + строгие касты.
- [x] Композитные ключи (полная поддержка во всех операциях).
- [x] Inheritance mapping — этапы:
  - [x] V1.6: single‑table (STI) + discriminator (codegen‑routing).
  - [x] V1.7: joined‑table inheritance.
  - [x] V1.8: table‑per‑class.
- [x] Полный набор отношений (1‑1/1‑N/N‑N, owned/inverse).

## Этап 7: Загрузка графов и Fetch‑стратегии
- [x] Lazy‑loading (опционально, без магии по умолчанию).
- [x] Fetch‑profiles (eager/batch/graph hints).
- [x] Batch‑select с chunking на уровне relation‑select.
- [x] N+1 detector/metrics (в debug‑режиме).

## Этап 8: Query API и репозитории
- [x] Criteria/Query API поверх SQL (фильтры/сортировки/лимиты).
- [x] Проекции/агрегаты (count/sum/group).
- [x] Пагинация (offset).
- [x] Пагинация (keyset).
- [x] Поддержка «raw SQL» с безопасной подстановкой.

## Этап 9: Конкурентность и транзакции
- [x] Optimistic locking во всех update‑путях.
- [x] Pessimistic locks (select for update) — опционально.
- [x] Nested transactions / savepoints.
- [x] Retry policy (конфликты/дедлоки).

## Этап 10: Схемы и инструменты
- [x] Валидация схемы БД (мэппинг vs DB).
- [x] Генерация DDL/миграций (минимум: export + diff).
- [x] Fixture/seed tooling.

## Этап 11: Scale & Operability
Цель — закрыть production‑сценарии с большими объёмами, репликами и операционной диагностикой.

### Must-have
- [x] Streaming / Cursor API для выборок (`iterate()/stream()`) без роста памяти.
- [x] Read-only hydration (`noIdentity`/`readOnly`) для DTO/проекций/массивов без attach/identity map.
- [x] Явный Bulk API без загрузки сущностей и без участия UoW (`UPDATE/DELETE ... WHERE ...`).
- [x] Upsert API с диалектной генерацией (PostgreSQL/MySQL).
- [x] Read/write splitting: селекты на replica, writes на primary, sticky-after-write.
- [x] Schema compatibility checks: проверка breaking‑изменений (drop/tighten nullability/type changes).

### Should-have
- [x] Tracing hooks (OpenTelemetry): span на query + trace_id/request_id.
- [x] Slow query режим в QueryLogger + опциональный EXPLAIN provider.
- [x] Soft delete/global filters как явная policy (`withDeleted()`/override).
- [x] Policy scope contract для ABAC (`policyScopeParam` + runtime `PolicyScopeProvider`).
- [x] Audit policy для `created_at/updated_at/created_by` (явно включаемая).

### Nice-to-have
- [x] Result cache (TTL) как явный opt-in (не 2nd-level cache).
- [x] Multi-tenancy policy как first-class (`tenant_id` в scope/keys).
- [x] Политики encryption/secret fields (конвертеры + безопасные defaults).

## Этап 12: Productization & Release Readiness
Цель — перевести ORM из «функционально готово» в «предсказуемо и поддерживаемо в проде».

### Порядок выполнения
- [x] 1. Контрактная стабильность: зафиксировать XML/API как v1, добавить snapshot‑тесты на сгенерированный код.
- [x] 2. Матрица E2E: обязательные прогоны PG + MySQL по inheritance, criteria/pagination, locks, batch, embeddables.
- [x] 3. Schema lifecycle: довести `schema diff` до практики миграций (apply/rollback policy, idempotency, явные ручные зоны rename/data migration; см. breakdown `M1..M5` ниже).
- [x] 4. Concurrency hardening: default retry‑policy, правила optimistic/pessimistic lock, тесты на deadlock/serialization.
- [x] 5. Perf/observability в CI: perf guard + пороги регрессий, N+1 detector (debug), метрики statement cache/retries.
- [x] 6. Release/DX: одна стабильная CLI‑точка, semver + changelog, минимальный starter template проекта.

### Schema lifecycle (progress)
- [x] `schema diff --sql` возвращает `up` + `down` (rollback, best‑effort).
- [x] Добавлены manual zones (rename-candidate/data migration/destructive drop).
- [x] Добавлен idempotency-анализ SQL и strict-флаги для CI (`--manual-strict`, `--idempotent-strict`).
- [x] Добавлен `schema apply` (up/down, `--dry-run`, guard на manual zones, Postgres lock timeout).
- [x] Добавлена история применений (`schema_migrations`) и skip для повторного `migrationId + direction`.
- [x] Добавлен `--force` для ручного повторного применения того же `migrationId + direction`.

### Schema lifecycle (next breakdown)
- [x] M1. Версионированный migration-plan:
- [x] M1.1 Ввести формат миграционного плана (id, title, checksum, direction, up/down SQL, manual zones, metadata).
- [x] M1.2 Добавить генерацию плана как артефакта CI (`schema plan`) и проверку консистентности (уникальный id, checksum).
- [x] M1.3 Валидация цепочки версий (`baseline -> ... -> head`) и защита от «дырок»/дубликатов.

- [x] M2. Apply/rollback pipeline policy:
- [x] M2.1 Единая policy применения (lock, transaction scope, stop-on-error, retry boundaries).
- [x] M2.2 Policy отката: что откатывается автоматически (reversible), что помечается manual-only.
- [x] M2.3 Расширить history-таблицу миграций (status, started_at, finished_at, error, checksum, actor).

- [x] M3. Pre/Post hooks и ручные зоны:
- [x] M3.1 Контракт pre/post hooks (валидируемый список hook-скриптов с предсказуемым API).
- [x] M3.2 Явная фиксация manual steps в плане миграции (rename/data backfill/checklist).
- [x] M3.3 Режим fail-on-unapproved-manual для production apply.

- [x] M4. Идемпотентность и safety guards:
- [x] M4.1 Классификация SQL шагов по риску (safe/recheck/manual).
- [x] M4.2 Обязательные preflight-проверки перед apply (compatibility + idempotency + manual policy).
- [x] M4.3 Dry-run отчёт с итоговым decision (`apply|block`) и причиной блокировки.

- [x] M5. CI/CD интеграция:
- [x] M5.1 Шаблон pipeline: `plan -> verify -> dry-run -> apply`.
- [x] M5.2 JSON-артефакты для CI (`plan.json`, `apply-report.json`) и machine-readable exit codes.
- [x] M5.3 E2E сценарии для pipeline (успех, skip, force, rollback, manual-block).

### Контракт v1 (операционный минимум)
- [x] Snapshot‑контроль генерации на эталонных доменах v1 (`user/post/comment`) и ключевых фичах (`criteria`, policy/cache).
- [x] Любое изменение XML/parser/generator считается breaking до обновления snapshot‑кейсов и явной фиксации причины.
- [x] Контрактные проверки живут в `tests/Integration/CodegenContractSnapshotTest.php` и идут в обычный CI‑прогон.

## Этап 13: Модульный XML merge/override pipeline
Цель — поддержать модульную структуру (vendor + app), где XML маппинги переопределяются по приоритету модулей без хрупкого ручного склеивания.

### Контракт V1 (merge)
- [x] Вход: список XML файлов в уже отсортированном приоритете (последний побеждает).
- [x] Ключи merge:
  - `mapper` по `namespace/interface`.
  - `statement` (`select/insert/update/delete`) по `id`.
  - `resultMap` по `id`.
  - `sql` fragment по `id`.
- [x] Политика:
  - одинаковый `id` + одинаковый тип -> replace whole node (last wins).
  - новый `id` -> add.
  - одинаковый `id`, но разный тип -> явная ошибка конфликта.
- [x] Выход:
  - merged model/XML.
  - origin map (`entity/id -> source file`).
  - отчёт merge (конфликты/источники/статистика).

### Breakdown (M1..M5)
- [x] M1. Merge engine и результат:
  - [x] M1.1 Ввести `XmlMergeService` + `XmlMergeResult` + `XmlMergeConflict`.
  - [x] M1.2 Сделать детерминированный merge по правилам V1.
  - [x] M1.3 Добавить origin map для всех merge-ключей.

- [x] M2. Conflict policy:
  - [x] M2.1 Ошибка на type-conflict (`select` vs `update` с одинаковым `id` и т.п.).
  - [x] M2.2 Диагностика конфликта с указанием обоих файлов и ключа.
  - [x] M2.3 Опциональный strict-режим merge (block на неоднозначные случаи).

- [x] M3. Интеграция в toolchain:
  - [x] M3.1 Подключить merge в `codegen` pipeline.
  - [x] M3.2 Подключить merge в `diagnostics` pipeline.
  - [x] M3.3 Добавить `xml:merge` команду (debug/артефакты CI).

- [x] M4. Тесты:
  - [x] M4.1 Unit: override/add/conflict/стабильный порядок.
  - [x] M4.2 Integration: multi-file override реально влияет на сгенерированный код.
  - [x] M4.3 CLI: machine-readable output (`--json`) для CI.

- [x] M5. DX/операционка:
  - [x] M5.1 Документация по модульному override (как сортировать файлы, как дебажить origin).
  - [x] M5.2 Рекомендованный pipeline: `collect -> sort -> merge -> diagnostics -> codegen`.
  - [x] M5.3 Пример для монорепы/модульного проекта (vendor override + app override).

## Обновление
- Документ живой: правим по мере появления фич/тестов.
