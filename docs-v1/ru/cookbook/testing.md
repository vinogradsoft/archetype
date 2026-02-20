# 🧪 Тестирование с Archetype

Стратегии тестирования: unit-тесты сущностей, интеграционные тесты с БД, фикстуры.

---

## 📋 Содержание

1. [Подход к тестированию](#-подход-к-тестированию)
2. [Unit-тесты сущностей](#-unit-тесты-сущностей)
3. [Интеграционные тесты с БД](#-интеграционные-тесты-с-бд)
4. [Фикстуры через seed](#-фикстуры-через-seed)
5. [Тестирование через интерфейсы](#-тестирование-через-интерфейсы)
6. [Валидация в CI](#-валидация-в-ci)

---

## 🎯 Подход к тестированию

Archetype естественно разделяет доменную логику и персистентность:

| Слой | Что тестировать | Как |
|------|----------------|-----|
| Сущности | Доменная логика, валидация | Unit-тесты без БД |
| Интерфейсы | Контракты репозиториев | Моки или in-memory |
| Мапперы | SQL, маппинг, гидрация | Интеграция с БД |
| UoW | Транзакции, каскады | Интеграция с БД |

---

## 🔬 Unit-тесты сущностей

Сущности в Archetype — чистые PHP-классы без зависимостей от ORM.
Тестируются как обычные объекты:

```php
class UserTest extends TestCase
{
    public function testCreateUser(): void
    {
        $user = new User();
        $user->email = 'alice@example.com';
        $user->name = 'Alice';

        $this->assertSame('alice@example.com', $user->email);
        $this->assertSame('Alice', $user->name);
    }

    public function testMoneyValueObject(): void
    {
        $money = new Money(amount: 1500, currency: 'USD');

        $this->assertSame(1500, $money->amount);
        $this->assertSame('USD', $money->currency);
    }
}
```

> 💡 Никаких моков ORM, connection, entity manager — просто PHP.

---

## 🗄️ Интеграционные тесты с БД

### Настройка

```php
abstract class DatabaseTestCase extends TestCase
{
    protected ClientRegistry $clients;

    protected function setUp(): void
    {
        $this->clients = new ClientRegistry();
        $this->clients->registerPdoPg('default', [
            'host'     => getenv('TEST_PG_HOST') ?: '127.0.0.1',
            'dbname'   => getenv('TEST_PG_DB') ?: 'test',
            'username' => getenv('TEST_PG_USER') ?: 'postgres',
            'password' => getenv('TEST_PG_PASS') ?: 'secret',
        ]);
    }

    protected function truncateTable(string $table): void
    {
        $client = $this->clients->get('default');
        $client->delete("TRUNCATE TABLE {$table} CASCADE");
    }
}
```

### Тест маппера

```php
class UserMapperTest extends DatabaseTestCase
{
    private $userMapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->truncateTable('users');
        $this->userMapper = UserRegistry::create($this->clients);
    }

    public function testInsertAndSelect(): void
    {
        $user = new User();
        $user->email = 'test@example.com';
        $user->name = 'Test User';

        $this->userMapper->insertUser($user);
        $this->assertGreaterThan(0, $user->id);

        $found = $this->userMapper->getUser($user->id);
        $this->assertSame('test@example.com', $found->email);
        $this->assertSame('Test User', $found->name);
    }

    public function testUpdate(): void
    {
        $user = new User();
        $user->email = 'before@example.com';
        $user->name = 'Before';
        $this->userMapper->insertUser($user);

        $user->name = 'After';
        $this->userMapper->updateUser($user);

        $found = $this->userMapper->getUser($user->id);
        $this->assertSame('After', $found->name);
    }

    public function testDelete(): void
    {
        $user = new User();
        $user->email = 'delete@example.com';
        $user->name = 'Delete Me';
        $this->userMapper->insertUser($user);

        $this->userMapper->deleteUser($user->id);

        $this->expectException(\RuntimeException::class);
        $this->userMapper->getUser($user->id);
    }
}
```

### Тест Unit of Work

```php
class UnitOfWorkTest extends DatabaseTestCase
{
    public function testFlushInTransaction(): void
    {
        $this->truncateTable('users');

        $mapperRegistry = new MapperRegistry([
            User::class => fn() => UserRegistry::create($this->clients),
        ]);
        $tx = $this->clients->get('default')->getTransactionManager();
        $uow = new UnitOfWork($mapperRegistry, $tx);

        $user1 = new User();
        $user1->email = 'one@test.com';
        $user1->name = 'One';

        $user2 = new User();
        $user2->email = 'two@test.com';
        $user2->name = 'Two';

        $uow->add($user1);
        $uow->add($user2);
        $uow->flush();

        $this->assertGreaterThan(0, $user1->id);
        $this->assertGreaterThan(0, $user2->id);
        $this->assertNotSame($user1->id, $user2->id);
    }
}
```

---

## 🌱 Фикстуры через seed

### SQL-фикстуры

```sql
-- fixtures/users.sql
INSERT INTO users (id, email, name) VALUES
  (1, 'alice@example.com', 'Alice'),
  (2, 'bob@example.com', 'Bob'),
  (3, 'charlie@example.com', 'Charlie');
```

### Загрузка в тестах

```bash
php bin/archetype seed --in fixtures/users.sql --db pg --truncate
```

> 💡 Для consumer-проекта с package-установкой используйте `php vendor/bin/archetype ...`. Справка: [CLI-команды → Режим запуска CLI](../reference/cli-reference.md#-режим-запуска-cli).

### В setUp

```php
protected function setUp(): void
{
    parent::setUp();
    exec('php bin/archetype seed --in fixtures/ --db pg --truncate');
}
```

---

## 🎭 Тестирование через интерфейсы

Если бизнес-логика зависит от интерфейса, а не от конкретного маппера, можно подменять реализацию:

```php
// Ваш интерфейс
interface UserRepository
{
    public function getUser(int $id): User;
    public function insertUser(User $user): void;
}
```

### In-memory реализация для тестов

```php
class InMemoryUserRepository implements UserRepository
{
    private array $users = [];
    private int $nextId = 1;

    public function getUser(int $id): User
    {
        if (!isset($this->users[$id])) {
            throw new \RuntimeException("User {$id} not found");
        }
        return $this->users[$id];
    }

    public function insertUser(User $user): void
    {
        $user->id = $this->nextId++;
        $this->users[$user->id] = $user;
    }
}
```

### Использование в тестах

```php
class OrderServiceTest extends TestCase
{
    public function testCreateOrder(): void
    {
        $userRepo = new InMemoryUserRepository();
        $user = new User();
        $user->email = 'test@test.com';
        $user->name = 'Test';
        $userRepo->insertUser($user);

        $service = new OrderService($userRepo);
        $order = $service->createOrder($user->id, 'Test Order');

        $this->assertSame($user->id, $order->userId);
    }
}
```

---

## 🔄 Валидация в CI

### GitHub Actions

```yaml
name: Tests
on: [push, pull_request]

jobs:
  test:
    runs-on: ubuntu-latest
    services:
      postgres:
        image: postgres:16
        env:
          POSTGRES_DB: test
          POSTGRES_PASSWORD: secret
        ports: ['5432:5432']
        options: --health-cmd pg_isready --health-interval 5s --health-timeout 5s --health-retries 5

    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'

      - run: composer install

      # Валидация XML-мапперов
      - name: Validate mappers
        run: php bin/archetype diagnostics --in mappers/ --strict
        env:
          ARCHETYPE_TEST_PG_HOST: localhost
          ARCHETYPE_TEST_PG_DB: test
          ARCHETYPE_TEST_PG_USER: postgres
          ARCHETYPE_TEST_PG_PASS: secret

      # Генерация кода
      - run: php bin/archetype codegen --in mappers/ --out var/generated

      # Загрузка фикстур
      - run: php bin/archetype seed --in fixtures/ --db pg
        env:
          ARCHETYPE_SCHEMA_PG_HOST: localhost
          ARCHETYPE_SCHEMA_PG_DB: test
          ARCHETYPE_SCHEMA_PG_USER: postgres
          ARCHETYPE_SCHEMA_PG_PASS: secret

      # Тесты
      - run: vendor/bin/phpunit
        env:
          TEST_PG_HOST: localhost
          TEST_PG_DB: test
          TEST_PG_USER: postgres
          TEST_PG_PASS: secret
```

---

## 🔗 См. также

- [Диагностика](../reference/diagnostics.md) — валидация XML и SQL
- [CLI-команды](../reference/cli-reference.md) — seed и diagnostics
- [Unit of Work](../reference/unit-of-work.md) — flush и транзакции
- [Главная](../index.md) — навигация
