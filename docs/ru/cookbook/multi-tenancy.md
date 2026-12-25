# Как разделить данные компаний в одной таблице

[Практические задачи](README.md) · [Настройка подключений](../reference/configuration.md) · [Ограничения маппинга](../reference/limitations.md)

Две компании завели задачу с номером 7. Менеджер первой компании меняет название. Если в `UPDATE` оставить только `WHERE id = 7`, новое название получат обе задачи.

В общей таблице ключ задачи состоит из двух частей — `tenant_id` и `id`. Опишем границу компании в маппинге и проверим, что запись второй компании останется прежней.

## Передайте компанию в метод

В приложении берите идентификатор компании из контекста, для которого уже проверены права пользователя. В примере `tenantId` передаётся в каждый метод явно. Маппер может проверить наличие аргумента и привязать значение к SQL. Решение о том, с какой компанией разрешено работать, принимает приложение.

### `src/Tasks/Repository.php`

```php
<?php
declare(strict_types=1);

namespace App\Tasks;

interface Repository
{
    public function tasks(int $tenantId): array;
    public function addTask(int $id, string $title, int $tenantId): void;
    public function saveTask(int $id, string $title, int $tenantId): int;
    public function renameTask(int $id, string $title, int $tenantId): void;
    public function deleteTask(int $id, int $tenantId): void;
}
```

### `mappers/tasks.xml`

```xml
<mapper namespace="App\Tasks" interface="App\Tasks\Repository"
        tenantColumn="tenant_id" tenantParam="tenantId">
  <select id="tasks" resultType="array">
    SELECT id, title FROM tasks ORDER BY id
  </select>
  <insert id="addTask">
    INSERT INTO tasks (id, title) VALUES (#{id}, #{title})
  </insert>
  <insert id="saveTask" upsert="pg" upsertConflict="tenant_id,id" upsertUpdate="title" returning="id">
    INSERT INTO tasks (id, title) VALUES (#{id}, #{title})
  </insert>
  <update id="renameTask">
    UPDATE tasks SET title = #{title} WHERE id = #{id}
  </update>
  <delete id="deleteTask">
    DELETE FROM tasks WHERE id = #{id}
  </delete>
</mapper>
```

Задавайте `tenantColumn` и `tenantParam` вместе. Первый атрибут задаёт столбец, второй — имя скалярного аргумента без обращения к свойствам через точку. При генерации Archetype проверяет, есть ли этот аргумент у методов, к которым применяется правило.

В `INSERT` маппер добавит столбец `tenant_id` и значение аргумента. Повторять его в списке столбцов не нужно. В `SELECT`, `UPDATE` и `DELETE` появится дополнительное условие. Если исходный фильтр содержит `OR`, область компании должна охватывать обе ветки. Вот как выглядит такое условие в итоговом SQL.

```sql
WHERE (id = :first OR id = :second) AND tenant_id = :tenantId
```

## Проверьте две компании с одинаковым номером задачи

Используйте [приложение на SQLite](../tutorials/first-crud.md#данные-для-следующих-уроков). Выполните `php vendor/bin/archetype codegen --in mappers/tasks.xml --out var/generated`.

### `tasks.php`

```php
<?php
declare(strict_types=1);

use App\Tasks\TasksRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('CREATE TABLE tasks (
    tenant_id INTEGER NOT NULL, id INTEGER NOT NULL, title TEXT NOT NULL,
    PRIMARY KEY (tenant_id, id)
)');
$tasks = TasksRegistry::create($clients, new SessionContext());
$tasks->addTask(7, 'Draft', 1);
$tasks->saveTask(7, 'Review', 2);
$tasks->saveTask(7, 'Ready', 1);
echo $tasks->tasks(1)[0]['title'], PHP_EOL;
echo $tasks->tasks(2)[0]['title'], PHP_EOL;
$tasks->deleteTask(7, 1);
echo count($tasks->tasks(1)), ' / ', count($tasks->tasks(2)), PHP_EOL;
```

Запустите `php tasks.php`. Первый вызов `saveTask()` вставляет задачу второй компании, второй обновляет заголовок в первой. Оба возвращают 7. После удаления у второй компании по-прежнему есть задача.

```text
Ready
Review
0 / 1
```

Здесь методы возвращают строки. Если возвращаете сущности, включите обе части ключа в `resultMap` либо разделяйте состояние мапперов по компаниям. Иначе объект с тем же локальным ID может уже находиться в [карте идентичности](../reference/identity-map.md). При загрузке связей учитывайте оба столбца и в условии соединения, и в [ключе пакетной загрузки](../reference/batch-select.md).

## Выберите ключ для UPSERT

В PostgreSQL и SQLite метод `saveTask()` выполняет одну команду. Для задачи первой компании она выглядит так.

```sql
INSERT INTO tasks (id, title, tenant_id) VALUES (:id, :title, :tenantId)
ON CONFLICT (tenant_id, id) DO UPDATE SET title = EXCLUDED.title RETURNING id
```

Включите `tenant_id` в уникальный ключ таблицы и в `upsertConflict`. Для `DO UPDATE` компилятор проверяет наличие этой колонки в цели конфликта и запрещает её в `upsertUpdate`. Если убрать `upsertUpdate`, при конфликте БД пропустит строку. Для этого варианта объявите результат `?int`. Глобальная уникальность может раскрыть занятость значения в другой компании даже при `DO NOTHING`.

В MySQL и MariaDB любой уникальный индекс может определить строку для обновления. При автоматическом ограничении компании компилятор отклоняет `upsert="mysql"`, включая самообновление с пустым списком. Используйте ограниченные компанией `UPDATE` и `INSERT` с обработкой одновременных записей в приложении. При самостоятельной реализации проверьте [все уникальные ключи и поведение при конфликте](../reference/xml-mapping-reference.md#пакетная-вставка-и-конфликты-ключей).

## Как передать организацию при отложенной записи

В примере выше каждый метод получает компанию явно. Для `add()`, `persist()` и других операций графа [создайте сессию с проверенными значениями](../reference/unit-of-work.md#организация-и-автор-записи) и меняйте автора через `setActor()` до постановки следующей операции. При смене компании замените сессию. `PolicyScopeProvider` добавляет условие чтения и не определяет автора.

## Как проверить организацию у подтипов одной связи

Допустим, папка содержит объекты `Asset`, `Photo` и `Clip`. В базовой карте колонке `org` соответствует свойство `organisation`, у фотографии — `account`, у видеозаписи — `company`. Для `Photo` маппер проверяет `account`, даже если унаследованное поле `organisation` пусто. Карту определяет точный класс объекта. Порядок `case` у `discriminator` можно менять.

При действующем ограничении по организации маппер сверяет каждый дочерний объект с контекстом до первой записи и повторяет проверку перед `link`, поэлементным `unlink` или `detach`. Обычное поле может содержать `null`. Если организация входит в ID, задайте её заранее. Для `unlinkByOwner` и других операций только по владельцу дочерний объект не нужен.

При переходе на новую версию проверьте карты и заново сгенерируйте мапперы.

1. Для каждого класса оставьте одну карту в пределах связи. На эту карту могут ссылаться несколько `case`.
2. Укажите один путь к организации в `resultMap` и подходящей по аргументу и типу `writeMap`. Если колонка не указана в обеих картах, компилятор ищет поле с именем из `tenantParam`.
3. Если базовая карта требует организацию, задайте путь в каждом подтипе. У общей базовой карты ограничение может быть только у отдельного подтипа. Когда у ребёнка есть собственные операции записи с ограничением по организации, путь должен определяться и для каждой такой операции связи с его участием.

## Где нужна ручная проверка SQL

- В запросе с `JOIN` укажите, какие таблицы связаны одним `tenant_id`. Условие на основной таблице само по себе не определяет, какие строки дочерней таблицы относятся к компании.
- Если верхний уровень запроса содержит `UNION`, `INTERSECT` или `EXCEPT`, автоматическое дополнение недоступно. Задайте ограничение в каждой ветке и передайте `tenantId` через `#{tenantId}`. Для такого запроса правило можно отключить атрибутом `applyTenantScope="false"`.
- Выборка по всем компаниям тоже требует явного исключения. Выделите её в отдельный административный метод и проверяйте право на его вызов.

## Если у каждой компании своя схема

Имя схемы является частью SQL. Обычный параметр `#{...}` для него не подходит. Сначала найдите разрешённую схему по ID компании в конфигурации приложения. Затем передайте это имя в запрос с `textSubstitution="identifier"`.

```xml
<select id="tasksInSchema" resultType="array" textSubstitution="identifier">
  SELECT id, title FROM ${schema}.tasks ORDER BY id
</select>
```

Это фрагмент отдельного маппера без `tenantColumn`. Метод `tasksInSchema(string $schema): array` получает готовое имя. Синтаксически корректное имя может указывать на чужую схему, поэтому проверка [текстовых подстановок](../reference/dynamic-sql-reference.md) дополняет проверку прав доступа в [приложении](../reference/security.md).
