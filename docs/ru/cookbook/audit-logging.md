# Кто создал запись и кто изменил её последним

[Практические задачи](README.md) · [Маппинг XML](../reference/xml-mapping-reference.md) · [Журнал SQL](../reference/logging.md)

Сотрудник 501 открыл заявку. Сначала её взял в работу сотрудник 610, а закрыл 720. По строке в таблице можно узнать, кто открыл и кто закрыл заявку. Сведения о промежуточной правке исчезнут при следующем обновлении.

Если этих двух отметок достаточно, укажите столбцы аудита один раз на уровне маппера. Для полной истории изменений понадобится отдельный журнал.

## Откуда взять автора

Приложение знает, какой сотрудник прошёл аутентификацию. Передайте его ID в метод репозитория. Для фоновой задачи выберите системную учётную запись. Произвольному значению из тела HTTP-запроса доверять нельзя.

В интерфейсе есть параметр `$actorId`, хотя в SQL ниже вы не увидите `#{actorId}`. Связь между ними задаёт `auditActorParam="actorId"`.

### `src/Audit/Tickets.php`

```php
<?php
declare(strict_types=1);

namespace App\Audit;

interface Tickets
{
    public function open(int $id, string $status, int $actorId): void;
    public function changeStatus(int $id, string $status, int $actorId): void;
    public function historyFields(int $id): array;
}
```

### `mappers/audit.xml`

```xml
<mapper namespace="App\Audit" interface="App\Audit\Tickets"
        auditCreatedAtColumn="created_at" auditCreatedByColumn="created_by"
        auditUpdatedAtColumn="updated_at" auditUpdatedByColumn="updated_by"
        auditActorParam="actorId">
  <insert id="open">
    INSERT INTO tickets (id, status) VALUES (#{id}, #{status})
  </insert>
  <update id="changeStatus">
    UPDATE tickets SET status = #{status} WHERE id = #{id}
  </update>
  <select id="historyFields" resultType="array">
    SELECT status, created_by, updated_by, created_at, updated_at
    FROM tickets WHERE id = #{id}
  </select>
</mapper>
```

При вставке маппер заполнит обе пары столбцов. При обновлении он добавит в `SET` только время и автора последнего изменения. Время берётся из `CURRENT_TIMESTAMP` на сервере базы данных. Если вы храните только время, можно опустить атрибуты `*ByColumn` и `auditActorParam`.

## Проверьте результат после двух правок

Сохраните файлы в [учебном приложении](../tutorials/first-crud.md#данные-для-следующих-уроков) и выполните `php vendor/bin/archetype codegen --in mappers/audit.xml --out var/generated`. Скрипт создаёт отдельную таблицу в памяти.

### `audit.php`

```php
<?php
declare(strict_types=1);

use App\Audit\AuditRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('CREATE TABLE tickets (
    id INTEGER PRIMARY KEY, status TEXT NOT NULL,
    created_at TEXT NOT NULL, created_by INTEGER NOT NULL,
    updated_at TEXT NOT NULL, updated_by INTEGER NOT NULL
)');
$tickets = AuditRegistry::create($clients, new SessionContext());
$tickets->open(15, 'new', 501);
$tickets->changeStatus(15, 'in_progress', 610);
$tickets->changeStatus(15, 'closed', 720);
$row = $tickets->historyFields(15)[0];
echo $row['status'], ' ', $row['created_by'], ' ', $row['updated_by'], PHP_EOL;
```

При запуске `php audit.php` вы увидите `closed 501 720`. Вызов с ID 610 был успешным, но значение столбца `updated_by` уже перезаписано. Время создания и обновления при быстром запуске может совпасть из-за точности часов базы.

## Где действуют правила

- Для столбцов с автором задайте `auditActorParam`. В методах вставки и обновления нужен одноимённый параметр скалярного типа. Генератор проверяет сигнатуру. Кто вправе менять заявку, определяет приложение.
- Для `INSERT ... VALUES` имена столбцов добавляются один раз, а значения — в каждую строку. Это работает и для `foreach`, и для `bulkParam`. При динамическом `UPDATE` маппер дополняет `SET` после выбора полей.
- Не перечисляйте автоматически заполняемые столбцы повторно в `INSERT`. Для автора, времени и [арендатора](multi-tenancy.md) используйте разные столбцы. Вставка из `INSERT ... SELECT` с автоматическим дополнением не поддерживается.
- Для `SELECT` и `DELETE` эти атрибуты ничего не записывают. Они также не охватывают изменения, внесённые напрямую в базе.

Если нужно знать, кто и когда переводил заявку из одного статуса в другой, сохраните каждое событие отдельной строкой вместе со старым и новым статусом. Записывайте событие в [той же транзакции](../reference/transactions.md), что и изменение заявки. Иначе после отката в журнале может остаться событие, которого в действительности не было.
