# 🧪 Тестирование с Archetype

Практический тест-план: что запускать локально и в CI, как проверять маппинг без БД и как прогонять E2E на реальных драйверах.

---

## 📋 Содержание

1. [Слои тестирования](#-слои-тестирования)
2. [Быстрые команды](#-быстрые-команды)
3. [Unit: доменная логика без БД](#-unit-доменная-логика-без-бд)
4. [Integration: parser/codegen контракты](#-integration-parsercodegen-контракты)
5. [E2E: реальные PostgreSQL/MySQL](#-e2e-реальные-postgresqlmysql)
6. [SQL-фикстуры через `seed`](#-sql-фикстуры-через-seed)
7. [Тестирование через интерфейсы](#-тестирование-через-интерфейсы)
8. [CI-профиль](#-ci-профиль)
9. [Частые ошибки](#-частые-ошибки)

---

## 🎯 Слои тестирования

| Слой | Что проверяет | Запуск |
|------|----------------|--------|
| Unit | Домен и утилиты без БД | `tests/Unit` |
| Integration | XML parser + codegen + runtime-контракты | `tests/Integration` |
| E2E | Полный путь с реальной БД (PG/MySQL) | `tests/E2E`, `ci-e2e` |

Рекомендованный порядок в локальной разработке: Unit -> Integration -> точечные E2E.

---

## ⚡ Быстрые команды

```bash
# Unit
php ./vendor/bin/phpunit --colors=always tests/Unit

# Integration
php ./vendor/bin/phpunit --colors=always tests/Integration

# E2E напрямую
composer tests-e2e

# E2E через CI-раннер Archetype
php bin/archetype ci-e2e --allow-single-db --tests-path tests/E2E
```

Полный локальный gate из `composer.json`:

```bash
composer tests
```

---

## 🔬 Unit: доменная логика без БД

Сущности и value object тестируются как обычные PHP-классы.

```php
final class MoneyTest extends \PHPUnit\Framework\TestCase
{
    public function testMoneyKeepsState(): void
    {
        $money = new Money(amount: 1500, currency: 'USD');

        self::assertSame(1500, $money->amount);
        self::assertSame('USD', $money->currency);
    }
}
```

Для Unit не нужны `ClientRegistry`, мапперы и транзакции.

---

## 🧩 Integration: parser/codegen контракты

`tests/Integration` в этом проекте в основном проверяют:

- валидацию XML (`MapperXmlParser`),
- корректность генерации кода,
- контракты write-graph/result-mapping и новых фич.

Минимальный паттерн теста:

```php
$parser = new MapperXmlParser();
$generator = new StubGenerator();

$mapper = $parser->parseFile('tests/fixtures/xml/e2e/e2e-user.xml');
$files = $generator->generate($mapper);

self::assertNotEmpty($files);
```

Такой слой ловит большинство регрессий маппинга без поднятия реальной БД.

---

## 🗄️ E2E: реальные PostgreSQL/MySQL

E2E тесты живут в `tests/E2E` и запускают полноценные сценарии CRUD/relations/locks/schema apply.

Базовый запуск:

```bash
composer tests-e2e
# или
php ./vendor/bin/phpunit --colors=always tests/E2E
```

Запуск через CLI-матрицу:

```bash
php bin/archetype ci-e2e
```

По умолчанию `ci-e2e` ожидает env для обеих БД (PG+MySQL). Если нужна одна БД:

```bash
php bin/archetype ci-e2e --allow-single-db --tests-path tests/E2E
```

### Минимальные env для E2E

PostgreSQL:
- `ARCHETYPE_TEST_PG_HOST`
- `ARCHETYPE_TEST_PG_DB`
- `ARCHETYPE_TEST_PG_USER`

MySQL/MariaDB:
- `ARCHETYPE_TEST_MYSQL_DB`
- `ARCHETYPE_TEST_MYSQL_USER`
- `ARCHETYPE_TEST_MYSQL_HOST` или `ARCHETYPE_TEST_MYSQL_SOCKET`

Шаблон переменных: `.env.example`.

---

## 🌱 SQL-фикстуры через `seed`

Если в вашем проекте удобно загружать SQL-фикстуры перед тестом/набором:

```bash
php bin/archetype seed --in fixtures/ --db pg --truncate
```

Полезные опции:

- `--pattern <glob>`
- `--schema <name>`
- `--dry-run`

Нюанс по env: `seed` сначала читает `ARCHETYPE_SCHEMA_*`, затем fallback на `ARCHETYPE_TEST_*`.

---

## 🎭 Тестирование через интерфейсы

Сервисы лучше держать зависимыми от интерфейсов репозиториев, а не от generated-классов.

```php
interface UserRepository
{
    public function getUser(int $id): User;
}

final class InMemoryUserRepository implements UserRepository
{
    /** @var array<int, User> */
    private array $users = [];

    public function getUser(int $id): User
    {
        if (!isset($this->users[$id])) {
            throw new \RuntimeException("User {$id} not found");
        }
        return $this->users[$id];
    }
}
```

Это упрощает быстрые unit/service тесты без БД.

---

## 🔄 CI-профиль

Текущий CI в репозитории разбит на два job:

1. `quality`: unit + integration + diagnostics + static/security gates.
2. `e2e`: matrix по `pg/mysql`, запуск `ci-e2e --allow-single-db --tests-path tests/E2E`.

Практический минимум для consumer-проекта:

```bash
php ./vendor/bin/phpunit --colors=always tests/Unit
php ./vendor/bin/phpunit --colors=always tests/Integration
php bin/archetype ci-e2e --allow-single-db --tests-path tests/E2E
```

---

## ⚠️ Частые ошибки

1. Запуск E2E без env для БД и ожидание, что тесты реально выполнятся.
2. Использование старых переменных `TEST_*` вместо `ARCHETYPE_TEST_*`.
3. Попытка гонять тяжелые E2E в каждом локальном цикле вместо точечного `--filter`.
4. Смешивание unit и db-логики в одном тесте (дольше и хрупче).

---

## 🔗 См. также

- [E2E DB tests и окружение](../tutorials/e2e-db-tests.md)
- [CLI-команды](../reference/cli-reference.md)
- [Диагностика](../reference/diagnostics.md)
- [Unit of Work](../reference/unit-of-work.md)
- [Главная](../index.md)
