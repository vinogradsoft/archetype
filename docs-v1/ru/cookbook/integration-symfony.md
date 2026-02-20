# 🧩 Интеграция с Symfony

Практический способ подключить Archetype в Symfony-приложение через DI-контейнер.

> В проекте нет официального Symfony Bundle. Рекомендуемый путь — явная регистрация сервисов.

---

## 📋 Содержание

1. [Что настраиваем](#-что-настраиваем)
2. [Базовая конфигурация сервисов](#-базовая-конфигурация-сервисов)
3. [Подключение сгенерированного маппера](#-подключение-сгенерированного-маппера)
4. [Использование в контроллере](#-использование-в-контроллере)
5. [Codegen в рабочем цикле](#-codegen-в-рабочем-цикле)
6. [Тестирование в Symfony](#-тестирование-в-symfony)
7. [Частые ошибки](#-частые-ошибки)

---

## 🎯 Что настраиваем

Минимальный набор:

- `ClientRegistry` как инфраструктурный сервис;
- фабрику маппера (`*Registry::create($clients)` из сгенерированного кода);
- ваш прикладной сервис/контроллер, который использует интерфейс репозитория.

---

## ⚙️ Базовая конфигурация сервисов

Пример `config/services.yaml`:

```yaml
services:
  Archetype\Database\ClientRegistry:
    factory: ['App\\Infrastructure\\Archetype\\ClientRegistryFactory', 'create']

  App\User\UserRepository:
    factory: ['App\\User\\UserRegistry', 'create']
    arguments:
      - '@Archetype\Database\ClientRegistry'
```

И фабрика `ClientRegistry`:

```php
<?php

declare(strict_types=1);

namespace App\Infrastructure\Archetype;

use Archetype\Database\ClientRegistry;

final class ClientRegistryFactory
{
    public static function create(): ClientRegistry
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
}
```

Если у вас MySQL/MariaDB, используйте `registerPdoMy(...)`.

---

## 🏗️ Подключение сгенерированного маппера

После `codegen` у вас появляется класс вида `App\User\UserRegistry`.

Он создаёт реализацию интерфейса из XML (`App\User\UserRepository`):

```php
$userRepo = \App\User\UserRegistry::create($clientRegistry);
```

В Symfony это обычно делается через `factory` в `services.yaml` (см. выше), чтобы контроллеры и сервисы получали уже готовый репозиторий через DI.

---

## 🎮 Использование в контроллере

```php
<?php

declare(strict_types=1);

namespace App\Controller;

use App\User\UserRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Annotation\Route;

final class UserController extends AbstractController
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    #[Route('/users/{id}', methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        $user = $this->users->getUser($id);
        if ($user === null) {
            return $this->json(['message' => 'User not found'], 404);
        }

        return $this->json([
            'id' => $user->id,
            'email' => $user->email,
        ]);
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
    "archetype:codegen": "php bin/archetype codegen --in mappers --out src/Generated",
    "post-install-cmd": [
      "@archetype:codegen"
    ],
    "post-update-cmd": [
      "@archetype:codegen"
    ]
  }
}
```

> 💡 Если Archetype подключён как Composer-пакет, используйте `php vendor/bin/archetype ...`. Подробно: [CLI-команды → Режим запуска CLI](../reference/cli-reference.md#-режим-запуска-cli).

Для CI/CD обычно добавляют шаги:

```bash
php bin/archetype diagnostics --in mappers --strict
php bin/archetype codegen --in mappers --out src/Generated
```

---

## 🧪 Тестирование в Symfony

Для `KernelTestCase` удобно подменять фабрику `ClientRegistry` тестовыми параметрами БД.

Минимальный вариант:

- отдельные env (`APP_ENV=test`, `DB_*`);
- прогон `seed` перед тестами;
- `diagnostics --strict` в CI перед запуском интеграционных тестов.

Пример загрузки фикстур:

```bash
php bin/archetype seed --in docs/specs/v0/seed.sql --db mysql --truncate
```

---

## ⚠️ Частые ошибки

1. Генерация не запущена

Симптом: Symfony не находит `*Registry`/`*Repository` реализации.

Решение: запускать `php bin/archetype codegen ...` до `cache:warmup` и перед тестами.

2. Несовпадение namespace в XML и PHP

Симптом: код сгенерирован, но контейнер не может разрешить класс.

Решение: сверить `namespace` в `<mapper>` и PSR-4 в `composer.json`.

3. SQL в маппере валиден синтаксически, но невалиден для текущей схемы

Решение: добавить `diagnostics --schema` в pipeline (при доступной тестовой БД).

---

## 🔗 См. также

- [Установка](../reference/installation.md)
- [Конфигурация](../reference/configuration.md)
- [CLI-команды](../reference/cli-reference.md)
- [Тестирование](testing.md)
