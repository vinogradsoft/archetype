# Чтение с реплик

Роутинг запросов между primary и replica: автоматический split через `registerReadWrite` и ручной выбор клиента через `client` в XML.

**Задача.** разгрузить primary чтениями, но не получить stale-read после записи.

Величина `stickySeconds` зависит от задержки репликации и нагрузки.

### Пример из жизни

Сценарий: интернет-магазин с 10 000 запросов/мин на каталог товаров и 200 запросов/мин на оформление заказов.

- Primary-сервер перегружен чтениями каталога, хотя 95% трафика — это SELECT без записи.
- Вы добавляете реплику и настраиваете `registerReadWrite` с `stickySeconds: 1.0`. Каталог читается с реплики, а при оформлении заказа (write + последующий read подтверждения) чтение автоматически переключается на primary на 1 секунду:

```php
$clients->registerReadWrite(
    name: 'default',
    primaryName: 'app.primary',
    replicaName: 'app.replica',
    stickySeconds: 1.0,
);
```

- Покупатель нажимает «Оформить заказ» → INSERT на primary → следующий SELECT (страница «Ваш заказ») идёт на primary (sticky) → через секунду каталог снова читается с реплики.

Так каталог можно читать с реплики. Окно действует на конкретный экземпляр клиента и только на запросы, дошедшие до БД. Если подтверждение заказа открывается в новом HTTP-запросе с другим клиентом, явно используйте primary и учитывайте состояние кеша.

## Подходы

В Archetype есть 2 практики:

1. `registerReadWrite(...)` в `ClientRegistry`: один логический клиент, который сам отправляет `select` на replica, а DML на primary.
2. Явный `client` на уровне `<mapper>`/statement: полный ручной контроль, если нужно разные базы/кластеры для отдельных запросов.

## Вариант A: `registerReadWrite` (рекомендуется)

### Настройка

```php
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();

$clients->registerPdoPg('app.primary', [
    'host' => 'db-primary.example.com',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$clients->registerPdoPg('app.replica', [
    'host' => 'db-replica.example.com',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$clients->registerReadWrite(
    name: 'default',
    primaryName: 'app.primary',
    replicaName: 'app.replica',
    stickySeconds: 1.0
);
```

### Что делает split-клиент

- `select` и `selectStream` идут на replica.
- `insert`, `update`, `delete` идут на primary.
- Отсчёт `stickySeconds` начинается после успешной записи в autocommit или после внешнего `commit`. Откат и ошибки SQL не продлевают окно.
- С репликой и положительным `stickySeconds` для записи внутри транзакции нужен `TransactionHookExecutor` на primary.
- Если активна транзакция (`tx level > 0`), чтения всегда идут на primary.
- Для [запроса с `lock`](../reference/pessimistic-locking.md) откройте транзакцию
  на этом клиенте. Без неё маппер отклонит вызов до отправки SQL.
- Если `replicaName` не задан, чтения тоже идут на primary.

## Вариант B: явный `client` в XML

Если нужен полный ручной роутинг, регистрируйте отдельные клиенты и указывайте `client` на statement.

```xml
<mapper namespace="App\User"
        interface="App\User\UserRepository"
        client="master">

  <select id="getUser" resultMap="UserMap" client="replica">
    SELECT id, name, email FROM users WHERE id = #{id}
  </select>

  <update id="updateUser">
    UPDATE users SET name = #{user.name} WHERE id = #{user.id}
  </update>

  <select id="getUserAfterWrite" resultMap="UserMap" client="master">
    SELECT id, name, email FROM users WHERE id = #{id}
  </select>
</mapper>
```

Правила разрешения клиента:

- `client` на `<mapper>` задаёт клиент по умолчанию.
- `client` на statement переопределяет значение маппера.
- Если `client` не указан нигде, используется `default`.

## Read-after-write и ограничения

- Реплика может отставать от primary.
- Для критичного read-after-write используйте split-клиент со `stickySeconds` или явно направляйте конкретный SELECT на primary (`client="master"`).
- Слишком маленький `stickySeconds` может дать stale-read при высокой реплика-лаг задержке.
- Слишком большой `stickySeconds` уменьшает разгрузку replica.

## Заметки по безопасности

Read-replica — это не только про производительность, но и про консистентность данных.

**Почему это важно:**

- **Stale read после security-критичного write.** Если пользователь сменил пароль или отозвал токен, а следующий auth-check читает с реплики, которая отстаёт — старый пароль/токен всё ещё «валиден». Для auth/security-критичных запросов направляйте SELECT на primary (`client="master"`) или используйте достаточный `stickySeconds`.
- **Разные права доступа.** Если replica-пользователь имеет расширенные права (например, для аналитики), убедитесь, что application-level код не использует эти права для обычных запросов.
- **Утечка через timing.** При `stickySeconds=0` запрос может попасть на реплику, которая ещё не получила `DELETE`/soft-delete — удалённые данные «всплывут» на короткое время.

**Safe defaults:**

- `stickySeconds: 1.0` — разумный минимум для большинства нагрузок.
- Для auth-критичных путей (смена пароля, отзыв сессии) используйте явный `client="master"`.
- В транзакции чтения автоматически идут на primary — это корректное поведение для write-after-read сценариев.

## См. также

- [Расширенная конфигурация](../reference/configuration.md)
- [XML-маппинг (основы)](../reference/xml-mapping.md)
- [Главная](../index.md)
