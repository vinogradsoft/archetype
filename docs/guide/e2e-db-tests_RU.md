# E2E DB тесты

Эти тесты ходят в реальную Postgres/MySQL через PDO.
Они не входят в дефолтный набор тестов.

Текущий набор E2E:
- `tests/E2E/DbE2eCrudTest.php`
- `tests/E2E/DbE2eLinkTest.php`
- `tests/E2E/DbE2eOwnedBatchInsertTest.php`
- `tests/E2E/DbE2eOwnedBatchUpdateTest.php`
- `tests/E2E/DbE2eOwnedBatchDeleteTest.php`
- `tests/E2E/DbE2eOwnedBatchDetachTest.php`
- `tests/E2E/DbE2eSelectBatchChunkTest.php`
- `tests/E2E/DbE2eCriteriaPaginationTest.php`
- `tests/E2E/DbE2eEmbeddableTest.php`
- `tests/E2E/DbE2ePessimisticLockTest.php`
- `tests/E2E/DbE2eInheritanceTest.php`
- `tests/E2E/DbE2eFlushModesTest.php`

## Переменные окружения
Скопируйте `.env.example` и заполните нужные значения.
Если обязательных переменных нет — тесты будут skipped.

Обязательные для Postgres:
- ARCHETYPE_TEST_PG_HOST
- ARCHETYPE_TEST_PG_DB
- ARCHETYPE_TEST_PG_USER

Опциональные:
- ARCHETYPE_TEST_PG_PORT
- ARCHETYPE_TEST_PG_PASS
- ARCHETYPE_TEST_PG_SSLMODE

Обязательные для MySQL/MariaDB:
- ARCHETYPE_TEST_MYSQL_DB
- ARCHETYPE_TEST_MYSQL_USER
- ARCHETYPE_TEST_MYSQL_HOST (или ARCHETYPE_TEST_MYSQL_SOCKET)

Опциональные:
- ARCHETYPE_TEST_MYSQL_PORT
- ARCHETYPE_TEST_MYSQL_PASS
- ARCHETYPE_TEST_MYSQL_CHARSET

## Что делает тест
- Создаёт таблицу `archetype_e2e_users` (предварительно удаляет её).
- Прогоняет CRUD через сгенерированный mapper.
- Прогоняет CRUD через UnitOfWork.

## Примечание
- Postgres: `lastInsertId()` намеренно не вызывается внутри транзакции, потому что при отсутствии sequence
  он может абортировать транзакцию. Для генерации id в Postgres используйте `RETURNING` или `selectKey`.

## Пример запуска (laradock)
```
docker-compose exec -T --user=laradock workspace bash -c "cd /var/www/archetype && \
ARCHETYPE_TEST_PG_HOST=pg ARCHETYPE_TEST_PG_DB=archetype_test ARCHETYPE_TEST_PG_USER=archetype \
php ./vendor/bin/phpunit --colors=always tests/E2E/DbE2eCrudTest.php"
```
```
docker-compose exec -T --user=laradock workspace bash -c "set -a; source /var/www/archetype/.env; set +a; cd /var/www/archetype && php ./vendor/bin/phpunit --colors=always tests/E2E"
```

Composer‑шорткат:
```
composer tests-e2e
```

CI‑вариант (matrix): требует обе БД (PG+MySQL), иначе будет skipped:
```
composer tests-e2e-ci
```

Запуск только с одной БД (локально):
```
php bin/archetype ci-e2e --allow-single-db
```
## SQL-логгер (опционально)
Если нужно видеть SQL во время теста, передайте `logger` при регистрации PDO
клиентов через `ClientRegistry::registerPdoPg()` / `registerPdoMy()`.
Сигнатура логгера (с duration) — см. `docs/reference/sql-logging_RU.md`.
