# 🧩 Интеграция с Laravel

Практический рецепт подключения Archetype в Laravel через Service Provider и контейнер.

> В проекте нет официального Laravel-пакета. Рекомендуемый путь — явная регистрация сервисов.

**Задача:** подключить Archetype так, чтобы все репозитории разделяли один `MapperRegistry` и один `UnitOfWork` в рамках запроса.

**Минимальный рецепт:** зарегистрировать `ClientRegistry`, `MapperRegistry`, `UnitOfWork`, `EntityManager` и биндинги репозиториев через `MapperRegistry->getMapper(...)`.

**Границы:** не создавайте отдельные экземпляры mapper'ов “на каждый репозиторий”, иначе ломается консистентность identity/snapshot maps.

### Пример из жизни

Сценарий: команда переводит Laravel-проект с Eloquent на Archetype для модуля «Каталог товаров», где нужен точный контроль SQL и partial-update.

- Вы уже используете Laravel DI, `config/database.php`, Artisan и PHPUnit. Не хочется ломать привычный workflow.
- Через `ArchetypeServiceProvider` вы регистрируете `ClientRegistry` (берёт настройки из стандартного `database.php`), `MapperRegistry`, `UnitOfWork` и `EntityManager` как singleton.
- Интерфейс `ProductRepository` резолвится из `MapperRegistry`, а не создаётся отдельно — чтение и запись работают в одном `IdentityMap`.
- В контроллере ничего не меняется по стилю:

```php
public function update(int $id, Request $request): JsonResponse
{
    $product = $this->products->getProduct($id);
    $product->name = $request->input('name');
    $this->em->persist($product);
    $this->em->flush();
    return response()->json($product);
}
```

Итого: Archetype встраивается в Laravel без изменения привычек команды. Artisan-команда `archetype:codegen` запускается в CI рядом с `php artisan test`.

---

## 📋 Содержание

1. [Что настраиваем](#-что-настраиваем)
2. [Service Provider](#-service-provider)
3. [Конфигурация и autoload](#-конфигурация-и-autoload)
4. [Artisan-команда для codegen](#-artisan-команда-для-codegen)
5. [Использование в контроллере](#-использование-в-контроллере)
6. [Тестирование](#-тестирование)
7. [Частые ошибки](#-частые-ошибки)

---

## 🎯 Что настраиваем

Минимальный набор:

- `ClientRegistry` для подключения к БД;
- `MapperRegistry` с фабриками `*Registry::create($clients)` из generated-кода;
- `UnitOfWork` + `EntityManager` для write-сценариев;
- binding интерфейсов репозиториев в Laravel DI.

---

## 🏗️ Service Provider

```php
<?php

declare(strict_types=1);

namespace App\Providers;

use App\User\User;
use App\User\UserRegistry;
use App\User\UserRepository;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\EntityManager;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\SharedSnapshotMap;
use Archetype\Mapper\UnitOfWork;
use Illuminate\Support\ServiceProvider;

final class ArchetypeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ClientRegistry::class, function (): ClientRegistry {
            $clients = new ClientRegistry();

            $default = (string)config('database.default', 'pgsql');
            $db = (array)config("database.connections.{$default}", []);
            $driver = (string)($db['driver'] ?? '');

            if ($driver === 'pgsql') {
                $clients->registerPdoPg('default', [
                    'host' => (string)($db['host'] ?? '127.0.0.1'),
                    'port' => (int)($db['port'] ?? 5432),
                    'dbname' => (string)($db['database'] ?? 'app'),
                    'username' => (string)($db['username'] ?? 'app'),
                    'password' => (string)($db['password'] ?? ''),
                    'connection_name' => 'default',
                    'statement_cache_size' => (int)config('archetype.statement_cache_size', 128),
                    'emulate_prepares' => false,
                ]);
            } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                $clients->registerPdoMy('default', [
                    'host' => (string)($db['host'] ?? '127.0.0.1'),
                    'port' => (int)($db['port'] ?? 3306),
                    'dbname' => (string)($db['database'] ?? 'app'),
                    'username' => (string)($db['username'] ?? 'app'),
                    'password' => (string)($db['password'] ?? ''),
                    'charset' => (string)($db['charset'] ?? 'utf8mb4'),
                    'connection_name' => 'default',
                    'statement_cache_size' => (int)config('archetype.statement_cache_size', 128),
                    'emulate_prepares' => false,
                ]);
            } else {
                throw new \RuntimeException("Archetype: unsupported Laravel DB driver '{$driver}'.");
            }

            return $clients;
        });

        $this->app->singleton(SharedIdentityMap::class);
        $this->app->singleton(SharedSnapshotMap::class);

        $this->app->singleton(MapperRegistry::class, function ($app): MapperRegistry {
            $clients = $app->make(ClientRegistry::class);

            return new MapperRegistry(
                mappers: [
                    User::class => static fn() => UserRegistry::create($clients),
                ],
                identityMap: $app->make(SharedIdentityMap::class),
                snapshotMap: $app->make(SharedSnapshotMap::class),
            );
        });

        $this->app->singleton(UnitOfWork::class, function ($app): UnitOfWork {
            $clients = $app->make(ClientRegistry::class);
            $registry = $app->make(MapperRegistry::class);

            return new UnitOfWork($registry, $clients->get('default')->getTransactionManager());
        });

        $this->app->singleton(EntityManager::class, function ($app): EntityManager {
            return new EntityManager($app->make(UnitOfWork::class));
        });

        $this->app->singleton(UserRepository::class, function ($app): UserRepository {
            $mapper = $app->make(MapperRegistry::class)->getMapper(User::class);
            if (!$mapper instanceof UserRepository) {
                throw new \RuntimeException('Archetype mapper does not implement UserRepository.');
            }

            return $mapper;
        });
    }
}
```

Ключевой принцип: для интерфейса репозитория возвращайте mapper из `MapperRegistry`, а не создавайте новый через `UserRegistry::create(...)`. Тогда чтение/запись используют общий `IdentityMap`/`SnapshotMap`.

Регистрация провайдера:

- Laravel 11+: `bootstrap/providers.php`
- Laravel 10 и ниже: `config/app.php` (`providers`)

---

## ⚙️ Конфигурация и autoload

`config/archetype.php`:

```php
<?php

return [
    'statement_cache_size' => (int)env('ARCHETYPE_STMT_CACHE', 128),
    'mappers_path' => base_path('mappers'),
    'generated_path' => base_path('app/Generated'),
];
```

Чтобы Laravel видел generated-классы, добавьте путь в `composer.json`:

```json
{
  "autoload": {
    "classmap": [
      "app/Generated/"
    ]
  }
}
```

После генерации обновляйте autoload:

```bash
composer dump-autoload
```

---

## 🔨 Artisan-команда для codegen

```php
<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

final class ArchetypeCodegenCommand extends Command
{
    protected $signature = 'archetype:codegen
                            {--in= : Путь к XML или директории}
                            {--out= : Путь для generated-классов}
                            {--strict : Сначала запустить diagnostics --strict}';

    protected $description = 'Генерация кода Archetype из XML-маппинга';

    public function handle(): int
    {
        $in = (string)($this->option('in') ?: config('archetype.mappers_path', base_path('mappers')));
        $out = (string)($this->option('out') ?: config('archetype.generated_path', base_path('app/Generated')));
        $bin = $this->resolveArchetypeBin();

        if ($this->option('strict')) {
            $diagnostics = sprintf(
                'php %s diagnostics --in %s --strict',
                escapeshellarg($bin),
                escapeshellarg($in),
            );
            passthru($diagnostics, $code);
            if ($code !== 0) {
                return $code;
            }
        }

        $codegen = sprintf(
            'php %s codegen --in %s --out %s',
            escapeshellarg($bin),
            escapeshellarg($in),
            escapeshellarg($out),
        );

        passthru($codegen, $code);
        return $code;
    }

    private function resolveArchetypeBin(): string
    {
        $vendorBin = base_path('vendor/bin/archetype');
        if (is_file($vendorBin)) {
            return $vendorBin;
        }

        return base_path('bin/archetype');
    }
}
```

Использование:

```bash
php artisan archetype:codegen
php artisan archetype:codegen --strict
php artisan archetype:codegen --in=mappers --out=app/Generated
```

---

## 🎮 Использование в контроллере

```php
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\User\User;
use App\User\UserRepository;
use Archetype\Mapper\EntityManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class UserController extends Controller
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManager $em,
    ) {
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->users->getUser($id));
    }

    public function store(Request $request): JsonResponse
    {
        $user = new User();
        $user->id = (int)$request->input('id');
        $user->email = (string)$request->input('email');
        $user->name = (string)$request->input('name');

        $this->em->add($user);
        $this->em->flush();

        return response()->json($user, 201);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $user = $this->users->getUser($id);
        $user->name = (string)$request->input('name', $user->name);

        $this->em->persist($user);
        $this->em->flush();

        return response()->json($user);
    }
}
```

---

## 🧪 Тестирование

1. Unit: подменяйте интерфейс репозитория через `$this->app->instance(UserRepository::class, $mock)`.
2. Integration: используйте отдельную тестовую БД и тот же Service Provider.
3. Перед интеграционными тестами запускайте генерацию:

```bash
php artisan archetype:codegen --strict
```

---

## ⚠️ Частые ошибки

1. `Class ...Registry not found`

Причина: не запускали codegen или не обновили autoload после генерации.

2. Разный mapper-объект для чтения и записи

Причина: `UserRepository` создаётся отдельно через `UserRegistry::create(...)`, а `UnitOfWork` работает с mapper из `MapperRegistry`.

Решение: bind интерфейс через `MapperRegistry::getMapper(User::class)`.

3. Неверный драйвер из `database.connections.*`

Причина: в provider не обработан текущий `driver`.

Решение: явно поддержать `pgsql` и `mysql/mariadb` в `ClientRegistry`.

---

## 🔗 См. также

- [Интеграция с Symfony](integration-symfony.md)
- [Конфигурация](../reference/configuration.md)
- [Unit of Work](../reference/unit-of-work.md)
- [CLI-команды](../reference/cli-reference.md)
- [Тестирование](testing.md)
