# 🗄️ Инструменты работы со схемой

Экспорт схемы, сравнение версий, генерация SQL-миграций и загрузка фикстур.

---

## 📋 Содержание

1. [Обзор](#-обзор)
2. [Schema export](#-schema-export)
3. [Schema diff](#-schema-diff)
4. [Генерация SQL-миграции](#-генерация-sql-миграции)
5. [Ограничения SQL diff (--sql)](#-ограничения-sql-diff---sql)
6. [Seed — загрузка фикстур](#-seed--загрузка-фикстур)
7. [Рабочий процесс миграций](#-рабочий-процесс-миграций)

---

## 🎯 Обзор

Archetype включает инструменты для работы со схемой БД:

| Инструмент | Назначение |
|-----------|-----------|
| `schema export` | Снимок текущей структуры БД в JSON |
| `schema diff` | Сравнение двух схем (БД↔файл, файл↔файл) |
| `schema diff --sql` | Генерация SQL-миграции из diff |
| `seed` | Загрузка SQL-фикстур в БД |

---

## 📤 Schema export

Экспортирует текущую структуру БД в JSON-файл:

```bash
php bin/archetype schema export --out schema.json --db pg
```

### Что экспортируется

- Таблицы и их колонки (тип, nullable, default)
- Первичные ключи
- Foreign keys (ссылки, on delete/update)
- Индексы (включая unique)

### Формат JSON

```json
{
  "tables": {
    "users": {
      "columns": {
        "id": {"type": "integer", "nullable": false, "default": "nextval('users_id_seq')"},
        "email": {"type": "varchar(200)", "nullable": false, "default": null},
        "name": {"type": "varchar(100)", "nullable": false, "default": null}
      },
      "primaryKey": ["id"],
      "foreignKeys": [],
      "indexes": [
        {"name": "users_email_key", "columns": ["email"], "unique": true}
      ]
    }
  }
}
```

### Опции

| Опция | Описание |
|-------|----------|
| `--out <file>` | Файл для записи (обязательно) |
| `--db <driver>` | `pg` или `mysql` |
| `--schema <name>` | Имя схемы/базы (по умолчанию `public` / текущая БД) |
| `--pretty` | Форматированный JSON |

### Переменные окружения

**PostgreSQL:**
```bash
ARCHETYPE_SCHEMA_PG_HOST=localhost
ARCHETYPE_SCHEMA_PG_DB=myapp
ARCHETYPE_SCHEMA_PG_USER=postgres
ARCHETYPE_SCHEMA_PG_PASS=secret
ARCHETYPE_SCHEMA_PG_PORT=5432
```

**MySQL:**
```bash
ARCHETYPE_SCHEMA_MYSQL_HOST=localhost
ARCHETYPE_SCHEMA_MYSQL_DB=myapp
ARCHETYPE_SCHEMA_MYSQL_USER=root
ARCHETYPE_SCHEMA_MYSQL_PASS=root
ARCHETYPE_SCHEMA_MYSQL_PORT=3306
```

> 💡 Если `ARCHETYPE_SCHEMA_*` не заданы, используются `ARCHETYPE_TEST_*`.

---

## 🔍 Schema diff

Сравнение двух схем и вывод различий:

```bash
# Файл → БД (что изменилось с последнего экспорта)
php bin/archetype schema diff --from schema.json --to db --db pg

# Файл → файл
php bin/archetype schema diff --from v1.json --to v2.json

# БД → файл
php bin/archetype schema diff --from db --to schema.json --db pg
```

### Что сравнивается

| Элемент | Детали |
|---------|--------|
| Таблицы | Добавлены, удалены |
| Колонки | Добавлены, удалены, изменён тип/nullable/default |
| Primary keys | Изменения |
| Foreign keys | Добавлены, удалены |
| Индексы | Добавлены, удалены, изменена уникальность |

### Опции

| Опция | Описание |
|-------|----------|
| `--from <source>` | Источник: `db` или путь к JSON |
| `--to <target>` | Цель: `db` или путь к JSON |
| `--db <driver>` | `pg` или `mysql` |
| `--json` | JSON-формат вывода |
| `--sql` | Генерация SQL-миграции |

### JSON-формат diff

```bash
php bin/archetype schema diff --from v1.json --to v2.json --json
```

---

## 📝 Генерация SQL-миграции

```bash
php bin/archetype schema diff --from v1.json --to v2.json --sql
```

Генерирует SQL-команды для приведения схемы `from` к схеме `to`:

```sql
-- Added table: orders
CREATE TABLE orders (
    id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES users(id),
    total INT NOT NULL
);

-- Modified table: users
ALTER TABLE users ADD COLUMN status VARCHAR(20) DEFAULT 'active';
ALTER TABLE users DROP COLUMN legacy_field;

-- Added index
CREATE UNIQUE INDEX orders_user_id_idx ON orders (user_id);
```

> ⚠️ Генерация SQL — **best-effort**. Всегда проверяйте сгенерированные миграции перед применением.

---

## 🚧 Ограничения SQL diff --sql

Короткая матрица по фактическому поведению генератора:

| Сценарий | Статус | Что делает генератор |
|----------|:------:|----------------------|
| Добавление/удаление таблиц | ✅ | Генерирует `CREATE TABLE` / `DROP TABLE` |
| Добавление/удаление колонок | ✅ | Генерирует `ALTER TABLE ... ADD/DROP COLUMN` |
| Изменение `type`/`nullable`/`default` | ✅ | Генерирует `ALTER COLUMN` (PostgreSQL) или `MODIFY COLUMN` (MySQL) |
| Изменения PK/индексов/FK по именам | ✅ | Генерирует drop/add для соответствующих объектов |
| Rename table / rename column | ⚠️ | Rename не распознаётся: обычно получится `drop+create` или `drop+add` |
| Сложные type-change (cast, перенос данных) | ⚠️ | DDL генерируется механически, но безопасная миграция данных остаётся ручной |
| Data migration (backfill, split/merge колонок) | ❌ | Не генерируется автоматически |
| Драйверы кроме `pg`/`mysql` | ❌ | SQL не генерируется, только warning |

> 💡 Практика для production: воспринимать `--sql` как черновик, затем дописывать rename и data-migration вручную.

---

## 🌱 Seed — загрузка фикстур

Загрузка SQL-файлов в БД:

```bash
php bin/archetype seed --in fixtures/users.sql --db pg
```

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | SQL-файл или директория (обязательно) |
| `--db <driver>` | `pg` или `mysql` |
| `--pattern <glob>` | Маска файлов (по умолчанию `*.sql`) |
| `--truncate` | Очистить таблицы перед загрузкой |
| `--dry-run` | Показать файлы без выполнения |

### Пример фикстуры

```sql
-- fixtures/users.sql
INSERT INTO users (id, email, name) VALUES
  (1, 'alice@example.com', 'Alice'),
  (2, 'bob@example.com', 'Bob'),
  (3, 'charlie@example.com', 'Charlie');
```

### Загрузка директории

```bash
php bin/archetype seed --in fixtures/ --db pg --truncate
```

Поиск файлов рекурсивный. `--pattern` применяется и к пути, и к имени файла.

---

## 🔄 Рабочий процесс миграций

### Начальный экспорт

```bash
php bin/archetype schema export --out migrations/v001.json --db pg --pretty
```

### После изменения БД

```bash
# Экспорт новой версии
php bin/archetype schema export --out migrations/v002.json --db pg --pretty

# Генерация миграции
php bin/archetype schema diff --from migrations/v001.json --to migrations/v002.json --sql > migrations/002.sql
```

### Проверка через diff в CI

```bash
# Сравнить ожидаемую схему с реальной БД
php bin/archetype schema diff --from migrations/latest.json --to db --db pg --json
```

Если diff не пустой — схема разъехалась.

### С diagnostics

```bash
# Проверить маппинг на соответствие схеме
php bin/archetype diagnostics --in mappers/ --schema
```

> 💡 `diagnostics` берёт подключение из `ARCHETYPE_TEST_*` переменных окружения.

---

## 🔗 См. также

- [CLI-команды](cli-reference.md) — полный справочник
- [Диагностика](diagnostics.md) — валидация XML и SQL
- [Тестирование](../cookbook/testing.md) — фикстуры через seed
- [Главная](../index.md) — навигация
