# 🟥 Интеграция с Laravel

Рецепт подключения Archetype к Laravel-проекту: Service Provider, конфигурация, Artisan-команды.

---

## 📋 Содержание

1. [Подход](#-подход)
2. [Service Provider](#-service-provider)
3. [Конфигурация](#-конфигурация)
4. [Artisan-команда для codegen](#-artisan-команда-для-codegen)
5. [Использование в контроллерах](#-использование-в-контроллерах)
6. [Тестирование](#-тестирование)

---

## 🎯 Подход

Archetype — самостоятельная библиотека без зависимости от фреймворка. Интеграция с Laravel сводится к:

1. **Регистрация сервисов** в DI-контейнере через Service Provider
2. **Конфигурация** подключений из `.env` / `config/`
3. **Artisan-команда** для генерации кода

---

## 🏗️ Service Provider

### Создание

```php
// app/Providers/ArchetypeServiceProvider.php

namespace App\Providers;

use Archetype\Database\ClientRegistry;
use Archetype\Mapper\EntityManager;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\SharedSnapshotMap;
use Archetype\Mapper\UnitOfWork;
use App\User\UserRegistry;
use App\Order\OrderRegistry;
use Illuminate\Support\ServiceProvider;

class ArchetypeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ClientRegistry — singleton на весь запрос
        $this->app->singleton(ClientRegistry::class, function () {
            $clients = new ClientRegistry();

            $clients->registerPdoPg('default', [
                'host'     => config('archetype.db.host'),
                'port'     => config('archetype.db.port', 5432),
                'dbname'   => config('archetype.db.database'),
                'username' => config('archetype.db.username'),
                'password' => config('archetype.db.password'),
                'statement_cache_size' => config('archetype.statement_cache_size', 128),
            ]);

            return $clients;
        });

        // SharedIdentityMap — singleton (один на запрос)
        $this->app->singleton(SharedIdentityMap::class);
        $this->app->singleton(SharedSnapshotMap::class);

        // MapperRegistry
        $this->app->singleton(MapperRegistry::class, function ($app) {
            $clients = $app->make(ClientRegistry::class);
            $identityMap = $app->make(SharedIdentityMap::class);
            $snapshotMap = $app->make(SharedSnapshotMap::class);

            return new MapperRegistry(
                mappers: [
                    \App\User\User::class => fn() => UserRegistry::create($clients),
                    \App\Order\Order::class => fn() => OrderRegistry::create($clients),
                ],
                identityMap: $identityMap,
                snapshotMap: $snapshotMap,
            );
        });

        // UnitOfWork
        $this->app->singleton(UnitOfWork::class, function ($app) {
            $clients = $app->make(ClientRegistry::class);
            $registry = $app->make(MapperRegistry::class);

            return new UnitOfWork(
                $registry,
                $clients->get('default')->getTransactionManager(),
            );
        });

        // EntityManager
        $this->app->singleton(EntityManager::class, function ($app) {
            return new EntityManager($app->make(UnitOfWork::class));
        });

        // Отдельные маппер-интерфейсы (по необходимости)
        $this->app->singleton(\App\User\UserRepository::class, function ($app) {
            $clients = $app->make(ClientRegistry::class);
            return UserRegistry::create($clients);
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../../config/archetype.php' => config_path('archetype.php'),
        ], 'archetype-config');
    }
}
```

### Регистрация

```php
// bootstrap/providers.php (Laravel 11+)
return [
    App\Providers\ArchetypeServiceProvider::class,
];
```

Для Laravel 10 и ниже — в `config/app.php`:

```php
'providers' => [
    // ...
    App\Providers\ArchetypeServiceProvider::class,
],
```

---

## ⚙️ Конфигурация

### config/archetype.php

```php
return [
    'db' => [
        'host'     => env('ARCHETYPE_DB_HOST', '127.0.0.1'),
        'port'     => env('ARCHETYPE_DB_PORT', 5432),
        'database' => env('ARCHETYPE_DB_DATABASE', 'myapp'),
        'username' => env('ARCHETYPE_DB_USERNAME', 'postgres'),
        'password' => env('ARCHETYPE_DB_PASSWORD', ''),
    ],

    'statement_cache_size' => env('ARCHETYPE_STMT_CACHE', 128),

    // Директории для кодогенерации
    'mappers_dir'   => base_path('mappers'),
    'output_dir'    => base_path('var/generated'),
];
```

### .env

```env
ARCHETYPE_DB_HOST=127.0.0.1
ARCHETYPE_DB_PORT=5432
ARCHETYPE_DB_DATABASE=myapp
ARCHETYPE_DB_USERNAME=postgres
ARCHETYPE_DB_PASSWORD=secret
```

### Использование Laravel DB-подключения

Если хотите использовать то же подключение, что и Laravel:

```php
$this->app->singleton(ClientRegistry::class, function () {
    $clients = new ClientRegistry();

    $dbConfig = config('database.connections.pgsql');

    $clients->registerPdoPg('default', [
        'host'     => $dbConfig['host'],
        'port'     => $dbConfig['port'],
        'dbname'   => $dbConfig['database'],
        'username' => $dbConfig['username'],
        'password' => $dbConfig['password'],
    ]);

    return $clients;
});
```

---

## 🔨 Artisan-команда для codegen

### Обёртка над CLI

```php
// app/Console/Commands/ArchetypeCodegenCommand.php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ArchetypeCodegenCommand extends Command
{
    protected $signature = 'archetype:codegen
                            {--watch : Следить за изменениями}
                            {--dry-run : Показать без записи}';

    protected $description = 'Генерация кода из XML-маппинга Archetype';

    public function handle(): int
    {
        $mappersDir = config('archetype.mappers_dir', base_path('mappers'));
        $outputDir = config('archetype.output_dir', base_path('var/generated'));

        $cmd = sprintf(
            'php %s codegen --in=%s --out=%s',
            escapeshellarg(base_path('vendor/bin/archetype')),
            escapeshellarg($mappersDir),
            escapeshellarg($outputDir),
        );

        if ($this->option('dry-run')) {
            $cmd .= ' --dry-run';
        }

        $this->info('Запуск генерации кода...');
        passthru($cmd, $exitCode);

        if ($exitCode === 0) {
            $this->info('Генерация завершена.');
        } else {
            $this->error('Генерация завершилась с ошибкой.');
        }

        return $exitCode;
    }
}
```

> 💡 Для package-установки используйте `vendor/bin/archetype`.  
> Если у вас есть собственная локальная обёртка `bin/archetype`, можно подставить её путь явно.
> Формальное правило: [CLI-команды → Режим запуска CLI](../reference/cli-reference.md#-режим-запуска-cli).

### Использование

```bash
php artisan archetype:codegen
php artisan archetype:codegen --dry-run
```

---

## 🎮 Использование в контроллерах

### Через DI (рекомендуется)

```php
namespace App\Http\Controllers;

use App\User\UserRepository;
use Archetype\Mapper\EntityManager;

class UserController extends Controller
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManager $em,
    ) {}

    public function show(int $id)
    {
        $user = $this->users->getUser($id);
        return response()->json($user);
    }

    public function store(Request $request)
    {
        $user = new \App\User\User();
        $user->name = $request->input('name');
        $user->email = $request->input('email');

        $this->em->add($user);
        $this->em->flush();

        return response()->json($user, 201);
    }

    public function update(int $id, Request $request)
    {
        $user = $this->users->getUser($id);
        $user->name = $request->input('name');

        $this->em->persist($user);
        $this->em->flush();

        return response()->json($user);
    }

    public function destroy(int $id)
    {
        $user = $this->users->getUser($id);

        $this->em->delete($user);
        $this->em->flush();

        return response()->noContent();
    }
}
```

### В маршрутах (для простых случаев)

```php
// routes/web.php
use App\User\UserRepository;

Route::get('/users/{id}', function (int $id, UserRepository $users) {
    return $users->getUser($id);
});
```

---

## 🧪 Тестирование

### В тестах — свежий контейнер

Laravel автоматически пересоздаёт контейнер для каждого теста, поэтому `SharedIdentityMap` и `UnitOfWork` будут чистыми.

### Подмена маппера в тестах

```php
use App\User\UserRepository;

class UserControllerTest extends TestCase
{
    public function test_show_user(): void
    {
        $mockRepo = $this->createMock(UserRepository::class);
        $mockRepo->method('getUser')
            ->with(1)
            ->willReturn(new \App\User\User(id: 1, name: 'Alice'));

        $this->app->instance(UserRepository::class, $mockRepo);

        $response = $this->getJson('/api/users/1');
        $response->assertOk();
        $response->assertJsonFragment(['name' => 'Alice']);
    }
}
```

### Интеграционные тесты

Для тестов с реальной БД используйте `RefreshDatabase` или отдельную тестовую БД:

```php
use Illuminate\Foundation\Testing\RefreshDatabase;

class UserIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_user(): void
    {
        $em = app(EntityManager::class);
        $users = app(UserRepository::class);

        $user = new \App\User\User();
        $user->name = 'Bob';
        $user->email = 'bob@example.com';

        $em->add($user);
        $em->flush();

        $found = $users->getUser($user->id);
        $this->assertSame('Bob', $found->name);
    }
}
```

---

## 📁 Структура проекта

```
laravel-app/
├── app/
│   ├── Console/Commands/
│   │   └── ArchetypeCodegenCommand.php
│   ├── Http/Controllers/
│   │   └── UserController.php
│   ├── Providers/
│   │   └── ArchetypeServiceProvider.php
│   ├── User/
│   │   ├── User.php
│   │   └── UserRepository.php    # Интерфейс
│   └── Order/
│       ├── Order.php
│       └── OrderRepository.php
├── config/
│   └── archetype.php
├── mappers/
│   ├── user.xml
│   └── order.xml
├── var/
│   └── generated/                 # .gitignore
└── ...
```

---

## 🔗 См. также

- [Интеграция с Symfony](integration-symfony.md) — Symfony Bundle
- [Расширенная конфигурация](../reference/configuration.md) — ClientRegistry
- [Тестирование](testing.md) — общие практики
- [Главная](../index.md) — навигация
