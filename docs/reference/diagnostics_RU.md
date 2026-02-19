# Диагностика (SQL/Schema preflight)

Минимальный диагностический режим — прогон XML и проверка SQL через `PDO::prepare`
для статических запросов.

Важно: перед парсингом XML выполняется семантический merge override-ов (как в `codegen`).
Если один mapper определён в нескольких файлах, диагностика проверяет уже merged-результат.
Ошибки парсинга показываются с source-файлом финального override.

## Запуск

```
php bin/archetype diagnostics --in tests/fixtures/xml
```

Опции:
- `--autoload` — путь к `autoload.php` (если нужен явный override)
- `--autoload-policy=repo|any` — политика для `--autoload` (по умолчанию `repo`, `any` только для доверенного legacy/monorepo сценария)
- `--no-sql` — только парсинг XML без проверки SQL
- `--schema` — проверить таблицы/колонки через metadata БД (best‑effort)
- `--list` — вывести список XML файлов
- `--strict` — остановиться на первой ошибке (парсинг/SQL)
- `--json` — вывести JSON‑отчёт в stdout (удобно для CI)
- `--profile` — выбрать SQL‑профиль (compile‑time)
- `--fetch-profile` — выбрать fetch‑профиль для отношений (compile‑time)

Если нужно явно посмотреть merge/конфликты/origin map:
- используй `php bin/archetype xml:merge ...`
- см. `docs/reference/xml-merge_RU.md`

В `--json` отчёте добавляется секция `runtime.statementCache`:
- `hits`, `misses`, `evictions`, `hitRatio`, `capacity`, `size`;
- удобно использовать как CI‑метрики для контроля statement cache.

Также добавляется `runtime.returning` (для клиентов, которые умеют report capability):
- `status`: `supported|unsupported|unknown`
- `mode`: `off|auto|on`
- `strict`: строгий режим capability-детекта
- `driver`: имя драйвера (`pgsql/mysql/sqlite/...`)
- `detail`: дополнительная причина (если есть)

## Требования для SQL проверки

Диагностика использует те же env‑переменные, что и e2e‑тесты:

Postgres:
```
ARCHETYPE_TEST_PG_HOST=postgres
ARCHETYPE_TEST_PG_DB=default
ARCHETYPE_TEST_PG_USER=default
ARCHETYPE_TEST_PG_PASS=secret
```

MySQL/MariaDB:
```
ARCHETYPE_TEST_MYSQL_HOST=mariadb
ARCHETYPE_TEST_MYSQL_DB=default
ARCHETYPE_TEST_MYSQL_USER=root
ARCHETYPE_TEST_MYSQL_PASS=root
```

## Что проверяется

- XML парсится и валидируется (все проверки `MapperXmlParser`).
- Для статических SQL выполняется `prepare` (без execution).
- Для dynamic SQL — выдаётся warning (требуется реальные параметры).
- Если клиент для statement не зарегистрирован — warning.
- При `--schema`: попытка сопоставить таблицы/колонки из DML (`insert/update/delete`) с `information_schema`.
  Для `resultMap` проверка best‑effort (если удаётся однозначно вывести таблицу).

## Ограничения

- Dynamic SQL не исполняется.
- Проверка схемы best‑effort: сложные/неоднозначные SQL пропускаются с warning.
