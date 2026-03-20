# 🧪 E2E DB tests и окружение

Как запускать E2E-тесты с реальными БД (PostgreSQL/MySQL), какие env-переменные нужны и как быстро дебажить падения.

---

## 📋 Содержание

1. [Что проверяют E2E](#-что-проверяют-e2e)
2. [Быстрый запуск](#-быстрый-запуск)
3. [Переменные окружения](#-переменные-окружения)
4. [Матрица PG/MySQL и skip-поведение](#-матрица-pgmysql-и-skip-поведение)
5. [ci-e2e: полезные опции](#-ci-e2e-полезные-опции)
6. [Как дебажить падения](#-как-дебажить-падения)
7. [Типичные проблемы](#-типичные-проблемы)

---

## 🎯 Что проверяют E2E

E2E-тесты в `tests/E2E` прогоняют рабочие сценарии на реальной БД:

- базовый CRUD;
- relation и ownership (`owned` / `link`);
- batch-select / batch-write;
- Criteria/Pagination/PolicyScope;
- embeddable/inheritance;
- lock-сценарии;
- schema apply / flush modes.

Обычно в каждом тестовом файле есть отдельные кейсы для Postgres и MySQL.

---

## 🚀 Быстрый запуск

```bash
# Только phpunit E2E-набор
composer tests-e2e

# CI-матрица через Archetype CLI
composer tests-e2e-ci
# или
php bin/archetype ci-e2e
```

`composer tests-e2e` запускает `tests/E2E` напрямую.  
`ci-e2e` запускает фиксированный CI-набор E2E-файлов (дефолтная матрица) и проверяет DB-окружение перед стартом.

Деталь:

- по умолчанию `ci-e2e` использует `vendor/bin/phpunit`;
- по умолчанию `ci-e2e` запускает не “всю папку”, а список файлов (матрицу), заданный в `CiE2eOptions`.

---

## 🔧 Переменные окружения

Скопируйте шаблон:

```bash
cp .env.example .env
```

Минимально для Postgres:

- `ARCHETYPE_TEST_PG_HOST`
- `ARCHETYPE_TEST_PG_DB`
- `ARCHETYPE_TEST_PG_USER`

Минимально для MySQL/MariaDB:

- `ARCHETYPE_TEST_MYSQL_DB`
- `ARCHETYPE_TEST_MYSQL_USER`
- `ARCHETYPE_TEST_MYSQL_HOST` **или** `ARCHETYPE_TEST_MYSQL_SOCKET`

Часто используемые дополнительные переменные:

- `ARCHETYPE_TEST_PG_PASS`, `ARCHETYPE_TEST_PG_PORT`, `ARCHETYPE_TEST_PG_SSLMODE`
- `ARCHETYPE_TEST_MYSQL_PASS`, `ARCHETYPE_TEST_MYSQL_PORT`, `ARCHETYPE_TEST_MYSQL_CHARSET`
- `ARCHETYPE_TEST_SQL_LOG=1` (включить SQL-лог в части E2E-тестов)
- `ARCHETYPE_TEST_SQL_FORMAT=json` (поддерживается в отдельных E2E, например link-сценарий)

---

## 🧩 Матрица PG/MySQL и skip-поведение

`php bin/archetype ci-e2e` по умолчанию работает в режиме матрицы:

- ожидает, что настроены **обе** БД (PG и MySQL);
- если env неполный, печатает `E2E skipped (...)` и завершает `0`.

Это удобно для CI: отсутствие DB env не роняет pipeline на этапе, где E2E не должны запускаться.

Для запуска только с одной БД используйте:

```bash
php bin/archetype ci-e2e --allow-single-db
```

---

## 🛠️ ci-e2e: полезные опции

Запуск подмножества конкретных тестов:

```bash
php bin/archetype ci-e2e --allow-single-db \
  --tests tests/E2E/DbE2eCrudTest.php,tests/E2E/DbE2eLinkTest.php
```

Запуск произвольного пути через phpunit (если не нужен фиксированный CI-список):

```bash
php bin/archetype ci-e2e --allow-single-db --tests-path ./tests/E2E
```

Опции:

- `--allow-single-db` - разрешить запуск при одной доступной БД.
- `--tests` - CSV-список файлов E2E (переопределяет CI-список).
- `--tests-path` - путь для phpunit, когда фиксированный список отключён (любой путь, отличный от дефолта `tests/E2E`).

---

## 🔐 Заметки по безопасности

- Никогда не направляйте E2E env на production БД: тесты выполняют DDL/DML и могут повредить данные.
- `ci-e2e` валидирует пути (phpunit/targets) и не позволяет запускать тесты вне репозитория. Дополнительно он проверяет, что пути не “подменились” между планированием и запуском (защита от symlink/file swap).

---

## 🔍 Как дебажить падения

Повторить один тест напрямую:

```bash
php ./vendor/bin/phpunit --colors=always tests/E2E/DbE2eCrudTest.php
```

Повторить конкретный метод:

```bash
php ./vendor/bin/phpunit --colors=always \
  --filter testCrudWithPostgres tests/E2E/DbE2eCrudTest.php
```

Включить SQL-логи:

```bash
ARCHETYPE_TEST_SQL_LOG=1 php ./vendor/bin/phpunit --colors=always tests/E2E/DbE2eCrudTest.php
```

Рекомендация для CI-разбора:

1. Сначала локализовать падение до одного файла/метода (`--tests` или `--filter`).
2. Включить SQL-лог.
3. Проверить env для нужного драйвера (host/db/user и socket/port).

---

## ⚠️ Типичные проблемы

1. Нет `vendor/bin/phpunit`

- Для `ci-e2e` phpunit должен быть установлен в проекте.

2. Команда `ci-e2e` ничего не запускает

- Скорее всего сработал skip из-за неполного DB env.

3. MySQL не поднимается через TCP

- Используйте `ARCHETYPE_TEST_MYSQL_SOCKET`, если тестовая БД доступна только через unix socket.

4. Нестабильный вывод в логах

- Для сравнения логов между запусками используйте `ARCHETYPE_TEST_SQL_FORMAT=json` там, где формат поддерживается тестом.

---

## 🔗 См. также

- [CLI Reference](../reference/cli-reference.md)
- [Using Unit of Work](using-unit-of-work.md)
- [Working With Relations](working-with-relations.md)
