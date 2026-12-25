# Как сохранить только выбранные поля

[Практические задачи](README.md) · [Unit of Work](../tutorials/using-unit-of-work.md) · [Динамический SET](../reference/dynamic-sql-reference.md#маска-полей-для-частичного-обновления)

Пользователь исправил имя и указал новый адрес почты. Имя можно сохранить сразу, а адрес ещё нужно подтвердить. Как поведёт себя `flush()`, если в объект уже попали оба изменения?

Передадим в `markDirty()` список из одного поля. Проверим строку после первого сохранения, а затем вызовем `flush()` ещё раз. Второй вызов объясняет, почему неподтверждённые данные лучше хранить отдельно.

## Подготовьте запрос

Понадобятся класс `User` и [`users-db.php` из урока про CRUD](../tutorials/first-crud.md#данные-для-следующих-уроков). В новом интерфейсе у метода записи два аргумента. Объект содержит значения, массив `fields` определяет, каким столбцам их присвоить.

### `src/Profile/Edits.php`

```php
<?php
declare(strict_types=1);

namespace App\Profile;

use App\User\User;

interface Edits
{
    public function getUser(int $id): ?User;
    public function updateUser(User $user, array $fields): void;
    public function stored(int $id): array;
}
```

### `mappers/profile.xml`

```xml
<mapper namespace="App\Profile" interface="App\Profile\Edits">
  <resultMap id="UserMap" type="App\User\User" update="updateUser">
    <id property="id" column="id" cast="int"/>
    <result property="email" column="email"/>
    <result property="name" column="name"/>
  </resultMap>
  <select id="getUser" resultMap="UserMap">
    SELECT id, email, name FROM users WHERE id = #{id}
  </select>
  <update id="updateUser">
    UPDATE users
    <set>
      <if test="fields.email">email = #{user.email},</if>
      <if test="fields.name">name = #{user.name},</if>
    </set>
    WHERE id = #{user.id}
  </update>
  <select id="stored" resultType="array">
    SELECT name, email FROM users WHERE id = #{id}
  </select>
</mapper>
```

Метод `stored()` возвращает строки из базы. Повторный `getUser()` мог бы вернуть тот же объект из [карты идентичности](../reference/identity-map.md) вместе с обоими изменениями.

## `markDirty` с явным списком полей

Выполните `php vendor/bin/archetype codegen --in mappers/profile.xml --out var/generated` и сохраните скрипт.

### `profile.php`

```php
<?php
declare(strict_types=1);

use App\Profile\ProfileRegistry;
use App\User\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

[$db, $clients] = require __DIR__ . '/users-db.php';
$mappers = new MapperRegistry([
    User::class => static fn(SessionContext $context) => ProfileRegistry::create($clients, $context),
]);
$profiles = $mappers->getMapper(User::class);
$work = new UnitOfWork($mappers, $db->getTransactionManager());
$user = $profiles->getUser(7) ?? throw new RuntimeException('Missing user');

$user->name = 'Alex Lee';
$user->email = 'new@example.org';
$work->markDirty($user, ['name']);
$work->flush();
echo implode(' / ', $profiles->stored(7)[0]), PHP_EOL;

$work->flush();
echo implode(' / ', $profiles->stored(7)[0]), PHP_EOL;
```

Запустите `php profile.php` и сравните адреса.

```text
Alex Lee / alex@example.org
Alex Lee / new@example.org
```

**Список полей действует на одну запись.** При первом `flush()` маппер обновляет `name` и фиксирует новое имя в снимке. В снимке по-прежнему остался старый адрес. В объекте уже лежит новый. При втором `flush()` Unit of Work замечает разницу и сохраняет адрес.

Если до подтверждения адрес должен оставаться прежним, держите предложенное значение в отдельной переменной или восстановите исходный адрес в объекте. Чтобы проверить обычное автоматическое отслеживание, уберите вызов `markDirty()`. Уже первая строка вывода покажет оба новых значения.

## Как выбираются поля

- `markDirty($user, ['name'])` и `markDirty($user, ['name' => true])` выбирают ветку `fields.name`, даже если имя совпадает со снимком. Неизвестный ключ вызовет ошибку. Для статического `UPDATE` без поддержки выбора полей явная маска приведёт к ошибке при записи.
- `markDirty($user)` сравнивает объект со снимком. Без различий обновление пропускается. Если снимка нет или маппер не поддерживает выбор полей, возможна полная запись.
- Для загруженных объектов `flush()` обычно сам выполняет сравнение. Если вы отключили его через `setAutoDetectChanges(false)`, вызывайте `markDirty($user)` после редактирования. Для объекта без снимка вызовите `snapshot($user)` **до** изменений.
- Полная запись через `persist()` имеет приоритет над частичной для того же объекта. Не добавляйте её к `markDirty()`, если хотите ограничить набор столбцов.

## Как ограничить набор доступных полей

В этом примере его задают свойства `resultMap` без идентификатора и присваивания в `set`. Если чтение и запись устроены по-разному, подключите `writeMap`. Например, у пользователя может быть дополнительное поле `status`, которое разрешено передавать только при создании.

```xml
<writeMap id="UserWrite" type="App\User\User">
  <field property="id" column="id" write="never"/>
  <field property="name" column="name" write="update"/>
  <field property="status" column="status" write="insert"/>
  <field property="email" column="email" write="both"/>
</writeMap>
```

Чтобы использовать такую карту, добавьте `writeMap="UserWrite" writeParam="user"` в `update`. Для обновления доступны поля с `write="update"` и `write="both"`. Передать `status` в `markDirty()` не получится.

Условие `fields.name` включает ветку целиком. Если поместить туда `status = #{user.status}`, компилятор отклонит весь маппинг. Колонку `status` по-прежнему можно читать в выражении справа от `=` или в `WHERE`.

Если имя и адрес всегда меняются вместе, их можно записать одной веткой.

```xml
<set>
  <if test="fields.name">name = #{user.name}, email = #{user.email},</if>
</set>
```

Теперь при `markDirty($user, ['name'])` маппер запишет оба значения и обновит оба поля снимка. Повторный `flush()` без новых изменений пропустит запись. Для независимого изменения адреса и имени оставьте два отдельных `if`, как в начале примера.

Если изменить только адрес, `flush()` и `markDirty($user)` найдут его присваивание в ветке `fields.name`. Перед сохранением группы загрузите оба свойства. Передать `['email']` явно по-прежнему нельзя, пока у адреса нет своей ветки.

Если добавить отдельную ветку `fields.email` для адреса, при изменении одного адреса маппер выберет её. При одновременном изменении имени и адреса ему достаточно группы в том же `SET`. В явной маске оба ключа включат обе ветки целиком. PostgreSQL отклонит такой запрос из-за повторного присваивания `email`.

Используйте простое условие вида `fields.name`. Составное условие вроде `fields.name and user.id == 2` могло бы пропустить запрошенное присваивание. Генератор отклонит его в графе записи. Для встроенного объекта используйте ключи столбцов с префиксом, например `fields.price_amount` и `fields.price_currency`.

Оставьте все присваивания внутри `<set>`. Если проверка не проходит, разделите ветку, перенесите присваивание в разрешённую операцию или исправьте физическое имя колонки в [карте записи](../reference/xml-mapping-reference.md#writemap). Сохраните исходные ограничения и перегенерируйте мапперы.

## Если два человека меняют одно поле

Частичное обновление позволяет оставить соседние столбцы нетронутыми. Для двух изменений одного и того же имени понадобится проверка версии. Ниже показан другой вариант запроса для модели и таблицы со столбцом `version`.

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

Маппер добавит поле версии в непустую маску. При откате транзакции с поддержкой `TransactionHookExecutor` он восстановит прежнюю версию в объекте, а Unit of Work восстановит снимок. Как обработать конфликт и когда перечитать объект, разобрано в [оптимистической блокировке](../reference/optimistic-locking.md).
