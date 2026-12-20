# Как подключить Archetype к Symfony

Начнём с одного обработчика, который меняет почту пользователя. Обработчику нужны репозиторий и Unit of Work. Подключение, создание сгенерированного маппера и выбор транзакции оставим в фабрике сервисов.

Пример рассчитан на обычный HTTP-запрос и PostgreSQL. Для него достаточно контейнера Symfony. Остальная часть приложения может пользоваться привычным набором сервисов.

## Подготовьте репозиторий

Возьмите `src/User/User.php`, `src/User/Repository.php` и `mappers/user.xml` из [урока про CRUD](../tutorials/first-crud.md). В тестовой базе должна быть таблица `users` со столбцами `id`, `email` и `name`. Если таблица уже есть, сначала проверьте соответствие имён в XML.

[Подключите Archetype](../reference/installation.md) и добавьте `var/generated/App/` вторым путём для `App\` в `composer.json`. Сгенерируйте классы до сборки контейнера.

```bash
composer dump-autoload
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

## Соберите сервисы из одного реестра

Вызов `UserRegistry::create()` создаёт маппер для одного пространства имён. `MapperRegistry` связывает мапперы приложения с классами сущностей. В методе `users()` мы передаём маппер из этого реестра в сгенерированный `UserRepository`. Именно `UserRepository` реализует интерфейс `App\User\Repository`. Тот же реестр передаём в Unit of Work.

### `src/Infrastructure/ArchetypeFactory.php`

```php
<?php
declare(strict_types=1);

namespace App\Infrastructure;

use App\User\Repository;
use App\User\User;
use App\User\UserRegistry;
use App\User\UserRepository;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

final class ArchetypeFactory
{
    public static function clients(array $params): ClientRegistry
    {
        $clients = new ClientRegistry();
        $clients->registerPdoPg('default', $params);
        return $clients;
    }

    public static function mappers(ClientRegistry $clients): MapperRegistry
    {
        return new MapperRegistry([
            User::class => static fn(SessionContext $context) => UserRegistry::create($clients, $context),
        ]);
    }

    public static function users(MapperRegistry $mappers): Repository
    {
        return new UserRepository($mappers->getMapper(User::class));
    }

    public static function work(MapperRegistry $mappers, ClientRegistry $clients): UnitOfWork
    {
        $db = $clients->get('default');
        return new UnitOfWork($mappers, $db->getTransactionManager());
    }
}
```

Добавьте определения в существующий раздел `services` файла `config/services.yaml`. В примере параметры подключения приходят из переменных окружения приложения. Если у вас уже настроено другое соединение, учтите, что передача тех же параметров создаст отдельное подключение.

```yaml
services:
  Archetype\Database\ClientRegistry:
    factory: ['App\Infrastructure\ArchetypeFactory', 'clients']
    arguments:
      - host: '%env(DB_HOST)%'
        port: '%env(int:DB_PORT)%'
        dbname: '%env(DB_NAME)%'
        username: '%env(DB_USER)%'
        password: '%env(DB_PASSWORD)%'

  Archetype\Mapper\MapperRegistry:
    factory: ['App\Infrastructure\ArchetypeFactory', 'mappers']
    arguments: ['@Archetype\Database\ClientRegistry']

  App\User\Repository:
    factory: ['App\Infrastructure\ArchetypeFactory', 'users']
    arguments: ['@Archetype\Mapper\MapperRegistry']

  Archetype\Mapper\UnitOfWork:
    factory: ['App\Infrastructure\ArchetypeFactory', 'work']
    arguments:
      - '@Archetype\Mapper\MapperRegistry'
      - '@Archetype\Database\ClientRegistry'

  App\Action\ChangeEmail:
    autowire: true
```

## Проверьте обработчик

На вход поступает адрес, уже проверенный приложением. Отсутствие строки и ошибка выполнения SQL требуют разной реакции. Метод вернёт `false` только в первом случае.

### `src/Action/ChangeEmail.php`

```php
<?php
declare(strict_types=1);

namespace App\Action;

use App\User\Repository;
use Archetype\Mapper\UnitOfWork;

final readonly class ChangeEmail
{
    public function __construct(private Repository $users, private UnitOfWork $work)
    {
    }

    public function __invoke(int $id, string $email): bool
    {
        $user = $this->users->getUser($id);
        if ($user === null) {
            return false;
        }

        $user->email = $email;
        $this->work->flush();
        return true;
    }
}
```

Проверьте сборку контейнера. Затем в тестовой базе подготовьте пользователя с `id = 7` и убедитесь, что строка видна соединению Archetype.

```bash
php bin/console lint:container
```

Если приложение ещё не использует обработчик, сделайте его доступным в тестовом контейнере, чтобы его определение сохранилось при сборке.

В интеграционном тесте на базе `KernelTestCase` можно прочитать результат напрямую со стороны базы. Так тест заметит ситуацию, когда объект в памяти изменился, а SQL не выполнился.

```php
self::bootKernel();
$container = static::getContainer();
$changeEmail = $container->get(\App\Action\ChangeEmail::class);
self::assertTrue($changeEmail(7, 'new@example.org'));

$db = $container->get(\Archetype\Database\ClientRegistry::class)->get('default');
$rows = $db->select('SELECT email FROM users WHERE id = 7');
self::assertSame('new@example.org', $rows[0]['email']);
```

Если контейнер не находит `UserRegistry`, сверьте пространство имён в XML и [пути автозагрузки](../reference/installation.md#автозагрузка-сгенерированных-классов). Если запрос чтения прошёл, но обновление не выполнилось, проверьте, что в карте есть `update="updateUser"` и что все сервисы используют общий `MapperRegistry`.

## Если обработчик работает в очереди

В одном процессе могут последовательно выполняться задания для разных пользователей. Не переносите загруженные объекты, незавершённые изменения и снимки между заданиями. Выделите каждому заданию свой набор сервисов или явно [очищайте состояние Unit of Work](../reference/unit-of-work.md) на границе обработки. Проверьте также путь с исключением.

[Проверка SQL и маппинга](testing.md) · [Транзакции](../reference/transactions.md) · [Настройка Laravel](integration-laravel.md)
