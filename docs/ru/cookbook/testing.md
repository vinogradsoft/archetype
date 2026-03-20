# 🧪 Тестирование с Archetype

Практический тест-план: что запускать локально и в CI, как проверять маппинг без БД и как прогонять E2E на реальных драйверах.

**Задача:** держать маппинг и runtime-контракты в безопасном состоянии при изменениях XML/SQL.

**Минимальный рецепт:** `diagnostics --strict` + unit/integration тесты, и точечные E2E там, где важны реальные драйверы.

**Границы:** без DB env `diagnostics` может пропускать SQL/schema этапы; E2E требуют окружение и обычно выполняются отдельно/в матрице.

### Пример из жизни

Сценарий: команда из 5 человек. Каждый пишет XML-маппинг для своего модуля, и периодически кто-то ломает чужой маппер — добавил колонку, но забыл обновить `resultMap`.

- Без `diagnostics --strict` в CI такие ошибки ловятся только при ручном тестировании или, хуже, в продакшене при первом запросе.
- С трёхуровневым тестированием вы получаете раннее обнаружение:
  - `diagnostics --strict` в CI — ловит невалидный XML, несуществующие ссылки, несовпадение типов. Работает за секунды, без БД.
  - Unit/Integration тесты — проверяют codegen-контракты и доменную логику.
  - E2E (`ci-e2e`) — прогоняет реальные CRUD/relations/locks на PostgreSQL и MySQL в матрице.

```bash
# В CI: 3 строки, которые ловят 90% проблем с маппингом
php bin/archetype diagnostics --in mappers --strict --json
php ./vendor/bin/phpunit tests/Unit tests/Integration
php bin/archetype ci-e2e --allow-single-db --tests-path tests/E2E
```

Итого: поломка маппинга блокирует merge в CI, а не приводит к инциденту на проде. E2E гарантирует, что SQL реально работает на обоих драйверах.

---

## 📋 Содержание

1. [Слои тестирования](#-слои-тестирования)
2. [Быстрые команды](#-быстрые-команды)
3. [Unit: доменная логика без БД](#-unit-доменная-логика-без-бд)
4. [Integration: parser/codegen контракты](#-integration-parsercodegen-контракты)
5. [E2E: реальные PostgreSQL/MySQL](#-e2e-реальные-postgresqlmysql)
6. [SQL-фикстуры через `seed`](#-sql-фикстуры-через-seed)
7. [Как тестировать ваше приложение (пошаговый пример)](#-как-тестировать-ваше-приложение-пошаговый-пример)
8. [Тестирование через интерфейсы](#-тестирование-через-интерфейсы)
9. [CI-профиль](#-ci-профиль)
10. [Частые ошибки](#-частые-ошибки)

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

## 🏗️ Как тестировать ваше приложение (пошаговый пример)

Пример: у вас есть `UserRepository` и вы хотите написать интеграционный тест с реальной БД.

### 1. Подготовьте тестовую таблицу

```sql
-- tests/fixtures/setup.sql
CREATE TABLE IF NOT EXISTS users (
    id SERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    name VARCHAR(255) NOT NULL
);
TRUNCATE users;
INSERT INTO users (id, email, name) VALUES
  (1, 'alice@test.com', 'Alice'),
  (2, 'bob@test.com', 'Bob');
```

### 2. Напишите базовый TestCase

```php
// tests/Integration/DatabaseTestCase.php
namespace Tests\Integration;

use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected static ClientRegistry $clients;

    public static function setUpBeforeClass(): void
    {
        self::$clients = new ClientRegistry();
        self::$clients->registerPdoPg('default', [
            'host' => $_ENV['TEST_DB_HOST'] ?? '127.0.0.1',
            'dbname' => $_ENV['TEST_DB_NAME'] ?? 'test',
            'username' => $_ENV['TEST_DB_USER'] ?? 'postgres',
            'password' => $_ENV['TEST_DB_PASS'] ?? '',
        ]);
    }

    protected function loadFixture(string $path): void
    {
        $sql = file_get_contents($path);
        self::$clients->get('default')->update($sql);
    }
}
```

### 3. Напишите тест

```php
// tests/Integration/UserRepositoryTest.php
namespace Tests\Integration;

use App\User\UserRegistry;

final class UserRepositoryTest extends DatabaseTestCase
{
    private $userMapper;

    protected function setUp(): void
    {
        $this->loadFixture(__DIR__ . '/../fixtures/setup.sql');
        $this->userMapper = UserRegistry::create(self::$clients);
    }

    public function testGetUserReturnsCorrectEntity(): void
    {
        $user = $this->userMapper->getUser(1);

        self::assertSame(1, $user->id);
        self::assertSame('alice@test.com', $user->email);
        self::assertSame('Alice', $user->name);
    }

    public function testGetAllUsersReturnsAll(): void
    {
        $users = $this->userMapper->getAllUsers();

        self::assertCount(2, $users);
    }
}
```

### 4. Запуск

```bash
TEST_DB_HOST=127.0.0.1 TEST_DB_NAME=test TEST_DB_USER=postgres \
  php ./vendor/bin/phpunit tests/Integration/UserRepositoryTest.php
```

Этот шаблон масштабируется: добавляйте fixture-файлы, наследуйте `DatabaseTestCase`,
тестируйте UoW/relations/batch.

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

## 🛡️ Заметки по безопасности

Тестирование — это первая линия обороны от регрессий безопасности.

**Почему это важно:**

- **Маппинг как контракт.** XML-маппер — это не просто конфиг, это контракт доступа к данным. Изменение `resultMap`, добавление поля или удаление `tenant_id` из фильтра может привести к утечке данных. `diagnostics --strict` в CI ловит структурные нарушения до merge.
- **Security gates.** В CI репозитория Archetype есть отдельные шаги: `tests-security-contract` и `tests-security-hook-contract`. Если ваш проект работает с чувствительными данными, рассмотрите аналогичные gate-ы для проверки policy-контрактов (tenant, soft-delete, secret).
- **E2E как проверка реальности.** Unit-тесты проверяют логику, но только E2E покажет, что SQL действительно работает на конкретном драйвере. Это важно для `lock`, `returning`, `upsert` — фичи, поведение которых отличается между PostgreSQL и MySQL.

**Safe defaults для CI:**

- `diagnostics --strict --json` — блокирует merge при невалидном маппинге.
- `composer audit` — проверяет зависимости на известные уязвимости.
- Тестовые env (`ARCHETYPE_TEST_*`) должны использовать отдельную БД, не production credentials.

---

## 🔗 См. также

- [E2E DB tests и окружение](../tutorials/e2e-db-tests.md)
- [CLI-команды](../reference/cli-reference.md)
- [Диагностика](../reference/diagnostics.md)
- [Unit of Work](../reference/unit-of-work.md)
- [Главная](../index.md)
