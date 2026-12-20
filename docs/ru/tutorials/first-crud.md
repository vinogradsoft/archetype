# Создание, чтение, изменение и удаление записей

[Учебные примеры](README.md) · [Первый маппер](getting-started.md)

Добавим в приложение из первого урока отдельный репозиторий пользователей. Все пять запросов будут выполняться в SQLite в памяти. Для запуска нужны [настройки Composer из первого урока](getting-started.md) и установленные зависимости.

## Контракт репозитория

Создайте каталог `src/User/` и сохраните в нём два файла. Обратите внимание на разницу между `getUser()` и `listUsers()`. Если таблица пуста, первый метод вернёт `null`, а второй — пустой массив. Поэтому у `getUser()` указан тип `?User`, а у `listUsers()` есть аннотация с типом элементов.

### `src/User/User.php`

```php
<?php
declare(strict_types=1);

namespace App\User;

final class User
{
    public int $id;
    public string $email;
    public string $name;
}
```

### `src/User/Repository.php`

```php
<?php
declare(strict_types=1);

namespace App\User;

interface Repository
{
    public function getUser(int $id): ?User;

    /** @return User[] */
    public function listUsers(): array;

    public function insertUser(User $user): void;
    public function updateUser(User $user): void;
    public function deleteUser(int $id): void;
}
```

## SQL и маппинг

Приложение само назначает идентификатор. Запросы используют `#{user.id}` для свойства объекта и `#{id}` для отдельного аргумента. Обратите внимание, что у каждого запроса есть одноимённый метод интерфейса.

### `mappers/user.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\User" interface="App\User\Repository">
  <resultMap id="UserMap" type="App\User\User" idStrategy="assigned"
             insert="insertUser" update="updateUser" delete="deleteUser">
    <id property="id" column="id" cast="int"/>
    <result property="email" column="email"/>
    <result property="name" column="name"/>
  </resultMap>

  <select id="getUser" resultMap="UserMap">
    SELECT id, email, name FROM users WHERE id = #{id}
  </select>

  <select id="listUsers" resultMap="UserMap" readOnly="true">
    SELECT id, email, name FROM users ORDER BY id
  </select>

  <insert id="insertUser">
    INSERT INTO users (id, email, name)
    VALUES (#{user.id}, #{user.email}, #{user.name})
  </insert>

  <update id="updateUser">
    UPDATE users SET email = #{user.email}, name = #{user.name}
    WHERE id = #{user.id}
  </update>

  <delete id="deleteUser">
    DELETE FROM users WHERE id = #{id}
  </delete>
</mapper>
```

В списке задано `readOnly="true"`. Обычный запрос может повторно вернуть уже загруженный экземпляр из [карты идентичности](../reference/identity-map.md). Список только для чтения создаёт объекты по строкам запроса, поэтому мы проверяем результат UPDATE в самой базе.

## Генерация кода

Проверьте новый маппинг и сгенерируйте классы для пользователей. Файлы метеостанции можно оставить на месте.

```sh
php vendor/bin/archetype diagnostics --in mappers/user.xml --no-sql --strict
php vendor/bin/archetype codegen --in mappers/user.xml --out var/generated
```

Откройте `var/generated/App/User/`. В скрипте мы будем вызывать методы `UserMapper` напрямую. Его собирает `UserRegistry::create($clients, new SessionContext())`. Если обработчик принимает именно интерфейс `App\User\Repository`, передайте ему `new \App\User\UserRepository($users)`, где `$users` — уже созданный маппер. Так устроены примеры для [Laravel](../cookbook/integration-laravel.md) и [Symfony](../cookbook/integration-symfony.md).

## Выполнение запросов

Создайте `crud.php` рядом с `run.php`. Здесь каждую запись выполняет прямой вызов метода. Например, `updateUser($saved)` сразу отправляет `UPDATE` в базу. Дополнительный `flush()` для него не нужен. В [уроке про Unit of Work](using-unit-of-work.md) мы соберём несколько изменений и сохраним их вместе.

### `crud.php`

```php
<?php
declare(strict_types=1);

use App\User\User;
use App\User\UserRegistry;
use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;

require __DIR__ . '/vendor/autoload.php';

$db = new PdoClient(new class([]) extends AbstractPdoDatabaseAccess {
    public function getDsn(): string
    {
        return 'sqlite::memory:';
    }
});
$db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, name TEXT NOT NULL)');

$clients = new ClientRegistry();
$clients->register('default', static fn() => $db);
$users = UserRegistry::create($clients, new SessionContext());

$user = new User();
$user->id = 7;
$user->email = 'alex@example.org';
$user->name = 'Alex';
$users->insertUser($user);
$saved = $users->getUser(7) ?? throw new RuntimeException('Insert failed');
echo $saved->email, PHP_EOL;

$saved->name = 'Alex Lee';
$users->updateUser($saved);
echo $users->listUsers()[0]->name, PHP_EOL;

$users->deleteUser(7);
echo $users->getUser(7) === null ? 'deleted' : 'found', PHP_EOL;
```

Запустите `php crud.php`. Сначала программа выведет адрес из новой записи, затем имя после изменения. Последняя строка означает, что поиск по ID после удаления вернул `null`.

```text
alex@example.org
Alex Lee
deleted
```

**Проверьте, откуда берётся второе имя.** Временно уберите вызов `$users->updateUser($saved);`. Хотя в `$saved->name` уже записано `Alex Lee`, список покажет `Alex`. Верните вызов и запустите скрипт ещё раз.

При повторном запуске скрипт создаёт новую базу. Если загрузчик не находит `UserRegistry`, проверьте [пути PSR-4](../reference/installation.md#автозагрузка-сгенерированных-классов) и повторите генерацию. Чтобы перейти к постоянной базе данных, настройте [подключение](../reference/configuration.md) и создайте таблицу через миграцию приложения.

## Данные для следующих уроков

Дальше мы будем менять одних и тех же пользователей в разных примерах. Чтобы каждый раз начинать с известного состояния, сохраните один вспомогательный файл рядом с `crud.php`. Он возвращает клиент SQLite и реестр, через который мапперы получат этот же клиент.

### `users-db.php`

```php
<?php
declare(strict_types=1);

use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;

require_once __DIR__ . '/vendor/autoload.php';

$db = new PdoClient(new class([]) extends AbstractPdoDatabaseAccess {
    public function getDsn(): string
    {
        return 'sqlite::memory:';
    }
});
$db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, name TEXT NOT NULL)');
$db->update("INSERT INTO users (id, email, name) VALUES
    (7, 'alex@example.org', 'Alex'),
    (9, 'maya@example.org', 'Maya'),
    (12, 'ada@example.org', 'Ada')");

$clients = new ClientRegistry();
$clients->register('default', static fn() => $db);
return [$db, $clients];
```

Каждый новый запуск начинается с трёх строк. В [уроке про динамический SQL](dynamic-sql.md) отберём пользователей по имени и списку ID. В [уроке про Unit of Work](using-unit-of-work.md) изменим одну из строк, удалим другую и добавим нового пользователя.
