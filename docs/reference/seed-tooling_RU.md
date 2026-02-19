# Fixture/seed tooling

Минимальный инструмент для загрузки SQL‑фикстур в БД.

## Команды

### Простой импорт
```
php bin/archetype seed --in docs/specs/v0/seed.sql --db mysql
php bin/archetype seed --in docs/specs/v1-batch-composite/seed.sql --db mysql
php bin/archetype seed --in docs/specs/cross-db-http/pg.sql --db pg
```

### Папка с SQL
```
php bin/archetype seed --in docs/specs --db mysql --pattern "*.sql"
```

### Truncate + seed
```
php bin/archetype seed --in docs/specs/v0/seed.sql --db mysql --truncate
```

## Опции
- `--db pg|mysql` — выбор драйвера.
- `--schema <name>` — схема/база по умолчанию (pg: schema, mysql: db).
- `--pattern <glob>` — маска файлов в директории (default `*.sql`).
- `--truncate` — очистить таблицы перед загрузкой (best‑effort).
- `--dry-run` — показать список файлов без выполнения.
> Поиск файлов рекурсивный; `pattern` применяется и к относительному пути, и к имени файла.

## Env
Используются переменные `ARCHETYPE_SCHEMA_*`, если их нет — `ARCHETYPE_TEST_*`:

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

## Ограничения
- Выполняется сырой SQL; сложные миграции лучше делать отдельным инструментом.
- `--truncate` реализован через `information_schema` и может быть ограничен правами.
- Для directory input seed собирает файлы по canonical `realpath` и блокирует symlink escape за пределы input-root.
- Для single-file input путь также канонизируется через `realpath`.
- Перед выполнением каждого SQL файла seed делает execution-time revalidation (`dev+ino+sha256`), чтобы блокировать file/path swap между scan и execute.
