# Как подключить Archetype к Laravel

Представьте, что вы добавляете в приложение одну операцию через Archetype. Обработчик получает пользователя по ID, меняет имя и вызывает `flush()`. Для этого контейнер должен передать ему репозиторий и Unit of Work, которые знают об **одном и том же** загруженном пользователе.

Покажем это на интерфейсе `App\User\Repository` из [урока про CRUD](../tutorials/first-crud.md). Остальные модели приложения могут продолжать работать через Eloquent. Отдельный пакет интеграции с Laravel для этого примера не требуется.

## Подготовьте классы и таблицу

[Подключите библиотеку](../reference/installation.md) и перенесите `User.php` и `Repository.php` в `app/User/`, а файл `user.xml` в `mappers/`. Ваша тестовая база должна содержать таблицу `users` со столбцами `id`, `email` и `name`. В этом примере полагаемся на миграции приложения. Генератор таблицу не создаёт.

Если `App\` в вашем приложении соответствует `app/`, дополните существующую запись в `composer.json` вторым путём. Сохраните остальные пространства имён.

```json
{
  "autoload": {
    "psr-4": {
      "App\\": ["app/", "var/generated/App/"]
    }
  }
}
```

```bash
composer dump-autoload
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

Теперь `App\User\UserRegistry` можно загрузить из `var/generated/App/User/`. При сборке приложения повторяйте генерацию после каждого изменения маппинга или интерфейса. Если в проекте используется закрытый список классов Composer (`--classmap-authoritative`), обновляйте его после генерации.

## Зарегистрируйте сервисы

Ниже провайдер для подключения по имени хоста и порту. Он берёт параметры из `database.connections` и создаёт отдельный клиент Archetype. При такой настройке транзакция Eloquent не охватывает запись через Archetype, даже если оба соединения ведут в одну базу.

### `app/Providers/ArchetypeServiceProvider.php`

```php
<?php
declare(strict_types=1);

namespace App\Providers;

use App\User\Repository;
use App\User\User;
use App\User\UserRegistry;
use App\User\UserRepository;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Illuminate\Support\ServiceProvider;

final class ArchetypeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ClientRegistry::class, static function ($app): ClientRegistry {
            $config = $app->make('config');
            $name = $config->get('database.default');
            $db = $config->get("database.connections.{$name}");
            $driver = $db['driver'] ?? '';
            if (!in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
                throw new \RuntimeException("Unsupported database driver for {$name}");
            }

            $params = [
                'host' => $db['host'],
                'port' => (int) ($db['port'] ?? ($driver === 'pgsql' ? 5432 : 3306)),
                'dbname' => $db['database'],
                'username' => $db['username'],
                'password' => $db['password'],
            ];

            $clients = new ClientRegistry();
            if ($driver === 'pgsql') {
                $clients->registerPdoPg('default', $params);
            } else {
                $params['charset'] = $db['charset'] ?? 'utf8mb4';
                $clients->registerPdoMy('default', $params);
            }

            return $clients;
        });

        $this->app->scoped(MapperRegistry::class, static function ($app): MapperRegistry {
            $clients = $app->make(ClientRegistry::class);
            return new MapperRegistry([
                User::class => static fn(SessionContext $context) => UserRegistry::create($clients, $context),
            ]);
        });

        $this->app->scoped(Repository::class, static function ($app): Repository {
            $mapper = $app->make(MapperRegistry::class)->getMapper(User::class);
            return new UserRepository($mapper);
        });

        $this->app->scoped(UnitOfWork::class, static function ($app): UnitOfWork {
            $db = $app->make(ClientRegistry::class)->get('default');
            return new UnitOfWork(
                $app->make(MapperRegistry::class),
                $db->getTransactionManager(),
            );
        });
    }
}
```

Здесь легко перепутать два сгенерированных класса. `UserRegistry::create()` возвращает `UserMapper`. Интерфейс `App\User\Repository` реализует `UserRepository`, и его конструктору нужен этот маппер. Если вернуть маппер напрямую из фабрики `Repository`, PHP сообщит о несовпадении типов.

Добавьте `App\Providers\ArchetypeServiceProvider::class` в список провайдеров приложения. В проектах с файлом `bootstrap/providers.php` это возвращаемый им массив. Если у вас список хранится в `config/app.php`, используйте раздел `providers`.

Почему здесь `scoped()`? В пределах запроса или задания очереди все потребители получают общий реестр. При переходе к следующему заданию контейнер должен начать с чистого состояния. В долгоживущем процессе убедитесь, что цикл обработки сбрасывает эту область и что другие сервисы не удерживают ссылку на старый репозиторий.

## Проверьте сохранение

В примере имя уже прошло проверку на уровне приложения. Если пользователя нет, обработчик возвращает `false`. Исключение базы данных при этом не превращается в сообщение «пользователь не найден».

### `app/Actions/RenameUser.php`

```php
<?php
declare(strict_types=1);

namespace App\Actions;

use App\User\Repository;
use Archetype\Mapper\UnitOfWork;

final readonly class RenameUser
{
    public function __construct(private Repository $users, private UnitOfWork $work)
    {
    }

    public function __invoke(int $id, string $name): bool
    {
        $user = $this->users->getUser($id);
        if ($user === null) {
            return false;
        }

        $user->name = $name;
        $this->work->flush();
        return true;
    }
}
```

В интеграционном тесте подготовьте строку с `id = 7` и именем Alex. Сделайте её видимой для соединения Archetype. Например, если тестовый фреймворк открывает транзакцию на другом соединении и вставляет строку внутри неё, клиент Archetype может эту строку не увидеть.

```php
$rename = $this->app->make(\App\Actions\RenameUser::class);
self::assertTrue($rename(7, 'Alex Lee'));
$this->assertDatabaseHas('users', ['id' => 7, 'name' => 'Alex Lee']);
```

Если в памяти имя изменилось, а в базе осталось прежним, сравните объекты, которые вернули маппер и репозиторий для одной строки в этом же тесте.

```php
self::assertSame(
    $this->app->make(\Archetype\Mapper\MapperRegistry::class)->getMapper(\App\User\User::class)->getUser(7),
    $this->app->make(\App\User\Repository::class)->getUser(7),
);
```

Провайдер создаёт один `MapperRegistry` на запрос или задание. Фабрика получает его `SessionContext`. Репозиторий использует маппер из этого реестра, поэтому `UnitOfWork` видит снимки с первого чтения. Для следующего запроса контейнер создаст новый контекст.

[Как работает Unit of Work](../tutorials/using-unit-of-work.md) · [Тестирование](testing.md) · [Настройка Symfony](integration-symfony.md)
