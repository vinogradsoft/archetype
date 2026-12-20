# Оптимистическая блокировка

[Справочник](README.md) · [Unit of Work](unit-of-work.md) · [Пессимистическая блокировка](pessimistic-locking.md)

Два редактора открыли профиль Alex с версией 1. Первый сохранил имя Alex Lee, и в базе уже версия 2. Если второй отправит свои правки с прежней версией, полезнее показать ему конфликт, чем молча стереть работу коллеги.

Для этого в `UPDATE` нужны две части. В `WHERE` сравните версию из формы с версией строки. В `SET` увеличьте версию при успешной записи. Обе части вы пишете сами.

| Как вызван запрос | Если версия совпала | Если запрос затронул ноль строк |
|---|---|---|
| Через `UnitOfWork` с `optimisticLock="true"` | При наличии `versionProperty` маппер увеличит версию и в объекте | `flush()` выбросит `OptimisticLockException` |
| Напрямую, `updateUser($user): int` | Метод вернёт число затронутых строк. Версия в объекте останется прежней | Метод вернёт `0`. Конфликт обрабатывает вызывающий код |

## Как воспроизвести конфликт

Используем [`users-db.php`](../tutorials/first-crud.md#данные-для-следующих-уроков) со знакомой таблицей в памяти. Добавим колонку `version` только в этом примере. Чтобы не зависеть от скорости двух запросов, последовательно загрузим два экземпляра одного профиля и сохраним их по очереди.

### `src/Editing/Profile.php`

```php
<?php
declare(strict_types=1);

namespace App\Editing;

final class Profile
{
    public int $id;
    public string $name;
    public int $version;
}
```

### `src/Editing/Repository.php`

```php
<?php
declare(strict_types=1);

namespace App\Editing;

interface Repository
{
    public function getUser(int $id): Profile;
    public function updateUser(Profile $user): int;
}
```

### `mappers/editing.xml`

```xml
<mapper namespace="App\Editing" interface="App\Editing\Repository">
  <resultMap id="ProfileMap" type="App\Editing\Profile" update="updateUser">
    <id property="id" column="id" cast="int"/>
    <result property="name" column="name"/>
    <result property="version" column="version" cast="int"/>
  </resultMap>

  <select id="getUser" resultMap="ProfileMap">
    SELECT id, name, version FROM users WHERE id = #{id}
  </select>

  <update id="updateUser" optimisticLock="true" versionProperty="version">
    UPDATE users
    SET name = #{user.name}, version = #{user.version} + 1
    WHERE id = #{user.id} AND version = #{user.version}
  </update>
</mapper>
```

Атрибут `update="updateUser"` связывает карту с операцией записи. Благодаря ему `UnitOfWork` знает, какой запрос выполнить. Проверка числа строк находится в сгенерированных методах записи объекта или отдельных полей (`update*Self` и `update*Fields`).

### `conflict.php`

```php
<?php
declare(strict_types=1);

use App\Editing\EditingRegistry;
use App\Editing\Profile;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\OptimisticLockException;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('ALTER TABLE users ADD COLUMN version INTEGER NOT NULL DEFAULT 1');

$first = EditingRegistry::create($clients, new SessionContext());
$second = EditingRegistry::create($clients, new SessionContext());
$alex = $first->getUser(7);
$other = $second->getUser(7);

$work = new UnitOfWork(
    new MapperRegistry([Profile::class => $first], $first->sessionContext()),
    $db->getTransactionManager(),
);
$alex->name = 'Alex Lee';
$work->persist($alex);
$work->flush();
echo $alex->name, ' / ', $alex->version, PHP_EOL;

$other->name = 'Alex Fox';
$otherWork = new UnitOfWork(
    new MapperRegistry([Profile::class => $second], $second->sessionContext()),
    $db->getTransactionManager(),
);
try {
    $otherWork->persist($other);
    $otherWork->flush();
} catch (OptimisticLockException) {
    echo 'Conflict / ', $other->version, PHP_EOL;
}

$current = EditingRegistry::create($clients, new SessionContext())->getUser(7);
echo $current->name, ' / ', $current->version, PHP_EOL;
```

```sh
php vendor/bin/archetype codegen --in mappers/editing.xml --out var/generated
php conflict.php
```

```text
Alex Lee / 2
Conflict / 1
Alex Lee / 2
```

Два контекста дают две независимые [карты идентичности](identity-map.md). В одном контексте обе переменные могли бы указывать на один объект, даже при чтении через разные мапперы. Для последней проверки создаётся новый контекст, чтобы увидеть строку из базы.

**Проверьте прямой вызов.** Замените создание `$otherWork` и весь блок `try/catch` одной строкой `echo $second->updateUser($other), PHP_EOL;`. Посередине появится `0`. Сравнение версии в SQL по-прежнему защитило строку, а исключение теперь никто не создаёт.

## Как обработать конфликт

В форме редактирования сохраните версию, которую получил пользователь при открытии. Если перед записью взять последнюю версию из базы и безусловно подставить её в `WHERE`, проверка пропустит чужое изменение.

При конфликте перечитайте актуальную запись и предложите сравнить правки. В HTTP API для этого часто возвращают код 409. Не повторяйте старое изменение с новой версией без решения пользователя или явного правила слияния.

По одному счётчику строк нельзя узнать, менял ли запись другой пользователь. Строка могла быть удалена или стать недоступной. Проверяйте права отдельно и включайте ограничения организации в запрос записи. Подробнее — в [примере с несколькими организациями](../cookbook/multi-tenancy.md).

## Как задать версию

У `<update>` атрибут `optimisticLock="true"` включает проверку количества строк при записи через `UnitOfWork`. Если операций обновления несколько, такую проверку можно назначить только одной из них. Две проверки в одной цепочке приведут к ошибке генерации.

В `versionProperty` укажите имя свойства версии. Атрибут допустим только вместе с `optimisticLock="true"`. Без `versionProperty` останется проверка числа строк, а за обновление версии в объекте отвечает приложение.

### Частичное обновление

Если метод принимает [маску полей](dynamic-sql-reference.md#маска-полей-для-частичного-обновления), маппер при записи через `UnitOfWork` добавит к непустой маске поле из `versionProperty`. В `<set>` нужна отдельная ветка для этого поля. Ниже показана замена `<update>` для метода с дополнительным аргументом `array $fields`.

```xml
<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  <set>
    <if test="fields.name">name = #{user.name},</if>
    <if test="fields.version">version = #{user.version} + 1,</if>
  </set>
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

После успешной записи маппер сохраняет новую версию в снимке. Следующее сравнение не вызовет лишний `UPDATE` из-за версии. При конфликте исключение `Archetype\Mapper\OptimisticLockException` указывает класс и имя запроса. Версия в объекте и снимок остаются прежними.

### Откат транзакции

Представьте, что в одной транзакции обновляются два профиля. У первого версия уже выросла с 2 до 3, а второй вызвал конфликт. После отката у первого снова будет версия 2. Остальные правки останутся в памяти. Если запись нужно повторить после временной ошибки, в `WHERE` попадёт версия 2.

Для восстановления нужен исполнитель с поддержкой `TransactionHookExecutor` и активная [транзакция](transactions.md) на клиенте из `<update>`. Перед каждым увеличением маппер запоминает прежнюю версию. При откате изменения версий отменяются в обратном порядке до начала транзакции или соответствующей точки сохранения. При закрытии точки сохранения через `commit()` обработчик отката переходит на внешний уровень.

Маппер возвращает значение тем же способом, которым присваивает версию. Если для этого указан сеттер, он должен принимать и предыдущее значение. Без активной транзакции или поддержки обработчиков исполнителем автоматического восстановления версии нет.
