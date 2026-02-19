# E2E DB Tests

These tests hit a real Postgres/MySQL database via PDO.
They are not part of the default test suite.

Current E2E suite:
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

## Environment
Copy `.env.example` and fill the values you need.
Tests are skipped if required variables are missing.

Required for Postgres:
- ARCHETYPE_TEST_PG_HOST
- ARCHETYPE_TEST_PG_DB
- ARCHETYPE_TEST_PG_USER

Optional:
- ARCHETYPE_TEST_PG_PORT
- ARCHETYPE_TEST_PG_PASS
- ARCHETYPE_TEST_PG_SSLMODE

Required for MySQL/MariaDB:
- ARCHETYPE_TEST_MYSQL_DB
- ARCHETYPE_TEST_MYSQL_USER
- ARCHETYPE_TEST_MYSQL_HOST (or ARCHETYPE_TEST_MYSQL_SOCKET)

Optional:
- ARCHETYPE_TEST_MYSQL_PORT
- ARCHETYPE_TEST_MYSQL_PASS
- ARCHETYPE_TEST_MYSQL_CHARSET

## What the test does
- Creates table `archetype_e2e_users` (drops it first).
- Runs CRUD via generated mapper.
- Runs CRUD via UnitOfWork.

## Notes
- Postgres: `lastInsertId()` is intentionally not used inside transactions because it can abort the transaction
  when no sequence is available. For generated ids in Postgres, use `RETURNING` or `selectKey`.

## Example run (laradock)
```
docker-compose exec -T --user=laradock workspace bash -c "cd /var/www/archetype && \
ARCHETYPE_TEST_PG_HOST=pg ARCHETYPE_TEST_PG_DB=archetype_test ARCHETYPE_TEST_PG_USER=archetype \
php ./vendor/bin/phpunit --colors=always tests/E2E/DbE2eCrudTest.php"
```

Composer shortcut:
```
composer tests-e2e
```

CI shortcut (matrix mode): requires both PG and MySQL envs, otherwise skipped:
```
composer tests-e2e-ci
```

Single-DB local run:
```
php bin/archetype ci-e2e --allow-single-db
```

## SQL logger (optional)
If you want to trace SQL during these tests, pass a `logger` callable when you
register PDO clients via `ClientRegistry::registerPdoPg()` / `registerPdoMy()`.
Logger signature (with duration): see `docs/reference/sql-logging.md`.
