# Как перенести один запрос с Doctrine на Archetype

Выберите метод, результат которого легко сравнить. Например, `findActiveUsers('example.org')` должен вернуть активных пользователей с этой частью адреса в порядке убывания ID. Остальная часть приложения пока продолжит работать через Doctrine.

Главный вопрос на этом этапе — получит ли вызывающий код тот же результат. Если вместе со сменой ORM поменять ещё и правила поиска, причину расхождения будет труднее найти.

## Что делает исходный метод

Вот фрагмент репозитория Doctrine. Обратите внимание на то, где к строке добавляются знаки `%` и как упорядочен результат.

```php
public function findActiveUsers(string $emailPart): array
{
    return $this->createQueryBuilder('u')
        ->andWhere('u.active = :active')
        ->andWhere('u.email LIKE :q')
        ->setParameter('active', true)
        ->setParameter('q', '%' . $emailPart . '%')
        ->orderBy('u.id', 'DESC')
        ->getQuery()
        ->getResult();
}
```

Метод ожидает часть адреса. Пустая строка превращается в шаблон `%%`. Символы `%` и `_` в аргументе сохраняют специальный смысл для `LIKE`. Эти детали тоже входят в поведение исходного метода.

## Как выразить тот же запрос в XML

Проверим поиск на [учебной таблице пользователей](../tutorials/first-crud.md#данные-для-следующих-уроков). Пример использует класс `App\User\User` из этого урока. Поле `active` потребуется для фильтрации. Если вызывающий код читает его и из объекта, добавьте соответствующее свойство и `<result>`.

### `src/DirectorySearch/Repository.php`

```php
<?php
declare(strict_types=1);

namespace App\DirectorySearch;

use App\User\User;

interface Repository
{
    /** @return list<User> */
    public function findActiveUsers(string $emailPart): array;
}
```

### `mappers/directory-search.xml`

```xml
<mapper namespace="App\DirectorySearch" interface="App\DirectorySearch\Repository">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id" cast="int"/>
    <result property="email" column="email"/>
    <result property="name" column="name"/>
  </resultMap>
  <select id="findActiveUsers" resultMap="UserMap" readOnly="true">
    <bind name="pattern" value="'%' + emailPart + '%'"/>
    SELECT id, email, name
    FROM users
    WHERE active = TRUE AND email LIKE #{pattern}
    ORDER BY id DESC
  </select>
</mapper>
```

`<bind>` собирает шаблон из аргумента метода. В SQL уходит параметр `#{pattern}`. Вызывающий код по-прежнему передаёт `'example.org'`. Мы выбрали `readOnly="true"`, поскольку в этом сценарии нужна только выдача поиска. Если приложение затем меняет полученные объекты и вызывает `flush()`, отдельно проверьте [отслеживание изменений](../reference/unit-of-work.md).

## Сравните выдачу

В учебном скрипте добавим столбец только во временную базу SQLite. У всех троих пользователей почта на `example.org`, а у Maya отключим учётную запись.

### `directory-search.php`

```php
<?php
declare(strict_types=1);

use App\DirectorySearch\DirectorySearchRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('ALTER TABLE users ADD COLUMN active BOOLEAN NOT NULL DEFAULT TRUE');
$db->update('UPDATE users SET active = FALSE WHERE id = 9');
$users = DirectorySearchRegistry::create($clients, new SessionContext());

foreach (['example.org', 'alex', 'maya', ''] as $part) {
    $ids = array_column($users->findActiveUsers($part), 'id');
    echo json_encode($ids, JSON_THROW_ON_ERROR), PHP_EOL;
}
```

```bash
php vendor/bin/archetype diagnostics --in mappers/directory-search.xml --no-sql --strict
php vendor/bin/archetype codegen --in mappers/directory-search.xml --out var/generated
php directory-search.php
```

```text
[12,7]
[7]
[]
[12,7]
```

Если в первой строке окажется `[7,12]`, фильтр сработал, но потерялась сортировка. Если в третьей встретится `9`, запрос выдаёт неактивных пользователей. Последняя строка фиксирует, что происходит, когда поле поиска пусто.

В вашем проекте вызовите оба репозитория на одном наборе данных в одной СУБД. Сравните значения, которые читает приложение, включая `null`, порядок и повторы. Добавьте адреса с разным регистром, `%` и `_`. Чувствительность `LIKE` к регистру зависит в том числе от настроек базы.

## Куда перенести остальные части репозитория

| Что есть в приложении | С чего начать в Archetype |
| --- | --- |
| Запросы через DQL или QueryBuilder | [SQL в маппере](../reference/xml-mapping.md) и [условия](../tutorials/dynamic-sql.md) |
| Описание полей и связей | [Карта результата](../reference/result-mapping.md) и [загрузка связей](../tutorials/working-with-relations.md) |
| Отслеживание изменений и запись | [Unit of Work](../tutorials/using-unit-of-work.md) и явные запросы для вставки, обновления и удаления |
| Обработчики событий | [События и момент их вызова](../reference/events-dispatcher.md) |
| Кэширование | [Кэш результатов](../reference/caching.md) и [кэш второго уровня](../reference/l2-cache.md) |
| Миграции схемы | Существующий инструмент миграций и [проверка схемы](../reference/schema-tools.md) |

## Когда переносить запись

После сравнения запросов переключите одну зависимость в контейнере [Symfony](integration-symfony.md) или [Laravel](integration-laravel.md). Сохраните возможность вернуть чтение на прежнюю реализацию, пока проверяете выдачу.

Для записи выберите одну операцию целиком. Например, создание заказа и его позиций должно завершаться общей фиксацией или общим откатом. Два независимых подключения к одной базе не дают такой гарантии. Определите, кто открывает [транзакцию](../reference/transactions.md), и попробуйте вызвать ошибку на второй позиции. После отката проверьте обе таблицы.

Если два сотрудника могут изменить одну запись, воспроизведите конфликт на разных соединениях и проверьте [блокировку по версии](../reference/optimistic-locking.md). Убирать старую реализацию стоит, когда больше нет её вызовов, а проверки чтения, сохранения и отката входят в обычный запуск тестов.
