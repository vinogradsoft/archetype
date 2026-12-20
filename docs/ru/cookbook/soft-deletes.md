# Мягкое удаление и восстановление записи

[Практические задачи](README.md) · [Правила чтения в XML](../reference/xml-mapping-reference.md)

Пользователь закрыл учётную запись. В обычном списке её больше нет, но поддержка ещё может найти запись и восстановить её. Для этого достаточно хранить дату удаления в столбце `deleted_at`. Пока он равен `NULL`, учётная запись активна.

В Archetype за видимость строк отвечает `softDeleteColumn`. Само удаление вы описываете отдельно. Для обратимой операции нужен `UPDATE`, который установит дату. Написанный вручную `DELETE` по-прежнему удалит строку из таблицы.

## Опишите два режима чтения

Список `accounts()` показывает только активные записи. Для экрана поддержки можно вызвать `accounts(true)`. Флаг включает в результат и активные, и удалённые записи. Если нужен только архив, задайте отдельный запрос с `softDelete="false"` и явным `WHERE deleted_at IS NOT NULL`.

### `src/Accounts/Directory.php`

```php
<?php
declare(strict_types=1);

namespace App\Accounts;

interface Directory
{
    public function accounts(bool $withDeleted = false): array;
    public function closeAccount(int $id): void;
    public function restoreAccount(int $id): void;
}
```

### `mappers/accounts.xml`

```xml
<mapper namespace="App\Accounts" interface="App\Accounts\Directory"
        softDeleteColumn="deleted_at">
  <select id="accounts" resultType="array" withDeletedParam="withDeleted">
    SELECT id, name, deleted_at FROM users ORDER BY id
  </select>
  <update id="closeAccount">
    UPDATE users SET deleted_at = CURRENT_TIMESTAMP
    WHERE id = #{id} AND deleted_at IS NULL
  </update>
  <update id="restoreAccount">
    UPDATE users SET deleted_at = NULL
    WHERE id = #{id} AND deleted_at IS NOT NULL
  </update>
</mapper>
```

Для обычного чтения маппер добавит `deleted_at IS NULL` перед `ORDER BY`. Значение `true` отключит этот фильтр для одного вызова. Если метод вообще не должен показывать удалённые записи, уберите `withDeletedParam` и соответствующий аргумент интерфейса.

Условие `deleted_at IS NULL` в `closeAccount` мы добавили сами. Оно сохраняет дату первого закрытия, даже если команда придёт повторно.

## Проверьте видимость записи

В [приложении из урока про CRUD](../tutorials/first-crud.md#данные-для-следующих-уроков) выполните `php vendor/bin/archetype codegen --in mappers/accounts.xml --out var/generated`. В учебной базе столбца `deleted_at` пока нет. Добавим его перед обращением к мапперу.

### `accounts.php`

```php
<?php
declare(strict_types=1);

use App\Accounts\AccountsRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('ALTER TABLE users ADD COLUMN deleted_at TIMESTAMP DEFAULT NULL');
$directory = AccountsRegistry::create($clients, new SessionContext());

$directory->closeAccount(9);
echo implode(', ', array_column($directory->accounts(), 'name')), PHP_EOL;
echo implode(', ', array_column($directory->accounts(true), 'name')), PHP_EOL;
$directory->restoreAccount(9);
echo implode(', ', array_column($directory->accounts(), 'name')), PHP_EOL;
```

Запустите `php accounts.php`. Во второй строке Maya видна благодаря флагу, а в третьей — потому что мы восстановили запись.

```text
Alex, Ada
Alex, Maya, Ada
Alex, Maya, Ada
```

## Если таблица устроена иначе

Для столбца `is_deleted` с логическими значениями используйте `globalFilter="is_deleted = FALSE"` на маппере. В таком случае закрытие записывает `TRUE`, восстановление — `FALSE`. Управлять этим фильтром можно через `applyGlobalFilter`. Аргумент `withDeletedParam` относится к правилу `softDeleteColumn`.

## Что ещё проверить

- Закрытие учётной записи не меняет автоматически связанные заказы и комментарии. Решите, на каких экранах они должны оставаться видимыми, и проверьте соответствующие [запросы со связями](../reference/association-mapping.md).
- Для запроса с `UNION`, `INTERSECT` или `EXCEPT` на верхнем уровне укажите фильтр в каждой ветке и отключите автоматический фильтр этого запроса.
- Передавайте `true` только после проверки прав на просмотр архива. Если требуется окончательное удаление, выделите отдельный метод с явным `DELETE` и проверьте поведение внешних ключей.
