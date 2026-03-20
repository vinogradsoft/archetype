# 🧩 Интеграция с Symfony

Практический способ подключить Archetype в Symfony-приложение через DI-контейнер.

> В проекте нет официального Symfony Bundle. Рекомендуемый путь — явная регистрация сервисов.

**Задача:** подключить Archetype через DI так, чтобы репозитории и write-путь работали в одном контексте `UnitOfWork`.

**Минимальный рецепт:** завести factory для сборки `MapperRegistry` из generated `*Registry::create($clients)` и биндинг репозиториев через `MapperRegistry`.

**Границы:** репозитории должны резолвиться из `MapperRegistry`, иначе будут разные mapper instances и разные identity/snapshot maps.

### Пример из жизни

Сценарий: в Symfony-проекте модуль «Биллинг» переезжает с Doctrine на Archetype из-за сложных SQL-запросов и partial-update.

- У вас уже настроен DI через `services.yaml`, и вы хотите подключить Archetype так, чтобы остальная часть приложения (включая модули на Doctrine) не знала о переходе.
- Через `ArchetypeFactory` вы создаёте `ClientRegistry`, `MapperRegistry`, `UnitOfWork` и биндите `InvoiceRepository` как сервис.
- Контроллеры и сервисы зависят от интерфейса `InvoiceRepository` — им всё равно, Doctrine за ним или Archetype:

```php
public function __construct(
    private readonly InvoiceRepository $invoices,
    private readonly EntityManager $em,
) {}
```

- Codegen вешается на `post-install-cmd` в `composer.json` — генерация происходит автоматически при деплое.

Итого: Archetype и Doctrine могут работать в одном проекте параллельно. Миграция идёт модуль за модулем, без big bang.

---

## 📋 Содержание

1. [Что настраиваем](#-что-настраиваем)
2. [Базовая конфигурация сервисов](#-базовая-конфигурация-сервисов)
3. [Factory-класс для Archetype](#-factory-класс-для-archetype)
4. [Использование в контроллере](#-использование-в-контроллере)
5. [Codegen в рабочем цикле](#-codegen-в-рабочем-цикле)
6. [Тестирование в Symfony](#-тестирование-в-symfony)
7. [Частые ошибки](#-частые-ошибки)

---

## 🎯 Что настраиваем

Минимальный набор:

- `ClientRegistry` как инфраструктурный сервис;
- `MapperRegistry` с фабриками `*Registry::create($clients)` из generated-кода;
- `UnitOfWork` + `EntityManager` для write-сценариев;
- binding интерфейса репозитория через `MapperRegistry`.

---

## ⚙️ Базовая конфигурация сервисов

Пример `config/services.yaml`:

```yaml
services:
  App\Infrastructure\Archetype\ArchetypeFactory: ~

  Archetype\Database\ClientRegistry:
    factory: ['App\Infrastructure\Archetype\ArchetypeFactory', 'createClientRegistry']

  Archetype\Mapper\SharedIdentityMap: ~
  Archetype\Mapper\SharedSnapshotMap: ~

  Archetype\Mapper\MapperRegistry:
    factory: ['App\Infrastructure\Archetype\ArchetypeFactory', 'createMapperRegistry']
    arguments:
      - '@Archetype\Database\ClientRegistry'
      - '@Archetype\Mapper\SharedIdentityMap'
      - '@Archetype\Mapper\SharedSnapshotMap'

  Archetype\Mapper\UnitOfWork:
    factory: ['App\Infrastructure\Archetype\ArchetypeFactory', 'createUnitOfWork']
    arguments:
      - '@Archetype\Mapper\MapperRegistry'
      - '@Archetype\Database\ClientRegistry'

  Archetype\Mapper\EntityManager:
    arguments:
      - '@Archetype\Mapper\UnitOfWork'

  App\User\UserRepository:
    factory: ['App\Infrastructure\Archetype\ArchetypeFactory', 'createUserRepository']
    arguments:
      - '@Archetype\Mapper\MapperRegistry'
```

---

## 🏗️ Factory-класс для Archetype

Пример `src/Infrastructure/Archetype/ArchetypeFactory.php`:

```php
<?php

declare(strict_types=1);

namespace App\Infrastructure\Archetype;

use App\User\User;
use App\User\UserRegistry;
use App\User\UserRepository;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\SharedSnapshotMap;
use Archetype\Mapper\UnitOfWork;

final class ArchetypeFactory
{
    public static function createClientRegistry(): ClientRegistry
    {
        $clients = new ClientRegistry();

        $clients->registerPdoPg('default', [
            'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
            'port' => (int)($_ENV['DB_PORT'] ?? 5432),
            'dbname' => $_ENV['DB_NAME'] ?? 'app',
            'username' => $_ENV['DB_USER'] ?? 'app',
            'password' => $_ENV['DB_PASS'] ?? '',
            'connection_name' => 'default',
            'statement_cache_size' => 128,
            'emulate_prepares' => false,
        ]);

        return $clients;
    }

    public static function createMapperRegistry(
        ClientRegistry $clients,
        SharedIdentityMap $identityMap,
        SharedSnapshotMap $snapshotMap
    ): MapperRegistry {
        return new MapperRegistry(
            mappers: [
                User::class => static fn() => UserRegistry::create($clients),
            ],
            identityMap: $identityMap,
            snapshotMap: $snapshotMap,
        );
    }

    public static function createUnitOfWork(
        MapperRegistry $registry,
        ClientRegistry $clients
    ): UnitOfWork {
        return new UnitOfWork($registry, $clients->get('default')->getTransactionManager());
    }

    public static function createUserRepository(MapperRegistry $registry): UserRepository
    {
        $mapper = $registry->getMapper(User::class);
        if (!$mapper instanceof UserRepository) {
            throw new \RuntimeException('Archetype mapper does not implement UserRepository.');
        }

        return $mapper;
    }
}
```

Ключевой принцип: интерфейс репозитория должен резолвиться из `MapperRegistry`, а не отдельным `UserRegistry::create(...)`. Так чтение/запись работают на одном mapper-инстансе и в одном `IdentityMap/SnapshotMap`.

---

## 🎮 Использование в контроллере

```php
<?php

declare(strict_types=1);

namespace App\Controller;

use App\User\UserRepository;
use Archetype\Mapper\EntityManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Annotation\Route;

final class UserController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManager $em,
    ) {
    }

    #[Route('/users/{id}', methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        try {
            $user = $this->users->getUser($id);
        } catch (\RuntimeException) {
            return $this->json(['message' => 'User not found'], 404);
        }

        return $this->json([
            'id' => $user->id,
            'email' => $user->email,
        ]);
    }

    #[Route('/users', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = new \App\User\User();
        $user->id = (int)$request->request->get('id');
        $user->email = (string)$request->request->get('email');
        $user->name = (string)$request->request->get('name');

        $this->em->add($user);
        $this->em->flush();

        return $this->json(['id' => $user->id], 201);
    }
}
```

---

## 🔄 Codegen в рабочем цикле

Archetype требует генерацию кода из XML перед запуском приложения.

Пример для `composer.json`:

```json
{
  "scripts": {
    "archetype:diagnostics": "php vendor/bin/archetype diagnostics --in mappers --strict",
    "archetype:codegen": "php vendor/bin/archetype codegen --in mappers --out src/Generated",
    "post-install-cmd": [
      "@archetype:codegen"
    ],
    "post-update-cmd": [
      "@archetype:codegen"
    ]
  }
}
```

Если в приложении есть локальная обёртка `bin/archetype`, можно использовать её вместо `vendor/bin/archetype`.

Для CI/CD обычно добавляют шаги:

```bash
php vendor/bin/archetype diagnostics --in mappers --strict
php vendor/bin/archetype codegen --in mappers --out src/Generated
```

---

## 🧪 Тестирование в Symfony

1. Для `KernelTestCase` держите отдельную test-конфигурацию DB (`APP_ENV=test`, `DB_*`).
2. Перед интеграционными тестами запускайте:

```bash
php vendor/bin/archetype diagnostics --in mappers --strict
php vendor/bin/archetype codegen --in mappers --out src/Generated
```

3. Для unit-тестов подменяйте `App\User\UserRepository` через test-container.

---

## ⚠️ Частые ошибки

1. Генерация не запущена

Симптом: Symfony не находит `*Registry`/`*Repository` реализации.

Решение: запускать `codegen` до `cache:warmup` и перед тестами.

2. Разные mapper-инстансы для чтения и записи

Симптом: данные читаются stale-снимком, а `EntityManager` работает с другим контекстом.

Решение: резолвить интерфейс репозитория из `MapperRegistry::getMapper(...)`.

3. Несовпадение namespace в XML и автозагрузке

Симптом: codegen прошёл, но Symfony не может найти generated-классы.

Решение: сверить `namespace` в `<mapper>` и autoload в `composer.json`.

---

## 🔗 См. также

- [Установка](../reference/installation.md)
- [Конфигурация](../reference/configuration.md)
- [Unit of Work](../reference/unit-of-work.md)
- [CLI-команды](../reference/cli-reference.md)
- [Тестирование](testing.md)
