# Как выполнять запросы через HTTP

У сервиса заказов нет прямого подключения к базе пользователей. Вместо него доступен внутренний шлюз, который принимает SQL и параметры, выполняет запрос и возвращает строки в JSON. В таком случае метод `findUsers('active')` можно оставить в PHP-интерфейсе, а для его выполнения выбрать HTTP-клиент.

Сначала проверьте контракт шлюза. Если другой сервис предоставляет только `GET /users/{id}`, этот транспорт ему не подойдёт. Archetype отправляет SQL, поэтому на стороне сервиса нужен обработчик именно такого протокола. Готовый сервер в поставку не входит.

## Что получит шлюз

Каждая операция отправляет `POST` на фиксированный путь относительно `base_uri`. Поле `query` содержит подготовленный текст запроса, `bind` содержит значения параметров. Например, запрос без параметров может выглядеть так.

```json
{"query":"SELECT id, email FROM users ORDER BY id","bind":{}}
```

| Путь | Пример ответа |
| --- | --- |
| `/select` | `{"rows":[{"id":7,"email":"alex@example.org"}]}` или `{"data":[]}` |
| `/insert` | `{"rowCount":1,"lastInsertId":"7","rows":[]}` |
| `/update` | `{"rowCount":1}` |
| `/delete` | `{"rowCount":1}` |

Для `/update` и `/delete` клиент берёт `rowCount`, при его отсутствии или `null` проверяет `affected`, затем возвращает ноль. При ответе `{"rowCount":0,"affected":3}` результат равен нулю.

Для первой проверки удобно вернуть из шлюза одну известную строку. Если клиент получил ответ, но свойство объекта осталось пустым, сравните имена полей JSON с `column` в карте результата.

## Как зарегистрировать клиента

Пример предполагает, что шлюз использует OAuth 2.0 Client Credentials. Замените оба адреса и передайте секрет через окружение приложения. Вызов `assertProductionSafe()` проверяет ту же конфигурацию, которую получит клиент.

```php
use Archetype\Database\ClientRegistry;
use Archetype\Database\HttpClientPolicy;

$clients = new ClientRegistry();
$config = [
    'base_uri' => 'https://api.example.com',
    'headers' => ['X-Service' => 'orders-service'],
    'max_response_bytes' => 4 * 1024 * 1024,
    'strict_dns_resolution' => true,
    'allow_private_network' => false,
    'host_allowlist' => ['api.example.com', 'auth.example.com'],
    'oauth' => [
        'token_url' => 'https://auth.example.com/oauth/token',
        'client_id' => 'orders-service',
        'client_secret' => $_ENV['OAUTH_CLIENT_SECRET'],
        'extra_form' => ['scope' => 'users:read users:write'],
        'include_error_body_in_exception' => false,
    ],
];

HttpClientPolicy::assertProductionSafe($config, 'users-api');
$clients->registerHttp('users-api', $config);
$gateway = $clients->get('users-api');
```

Вызов `get()` создаёт клиент и проверяет DNS обоих хостов. POST пока не отправляется. В этом примере встроенный транспорт соединяется напрямую с одним из проверенных IP. Для своего транспорта передайте реализацию `HttpTransportInterface` в `$config['transport']` до проверки политики. См. [режимы выбора адреса](../reference/configuration.md#выбор-адреса-для-api-и-oauth).

При первом запросе клиент получает токен по `grant_type=client_credentials`, сохраняет его на время действия и отправляет в заголовке `Authorization: Bearer …`. При ответе `401` он обновляет токен и повторяет запрос. Перед каждой отправкой клиент заново проверяет адрес назначения. Для шлюза без OAuth пропустите блок `oauth`.

Встроенный транспорт требует абсолютный HTTP- или HTTPS-адрес с хостом. Клиент и транспорт проверяют имена заголовков и отклоняют значения с CR, LF или NUL. Перед повтором запроса клиент проверяет и новый заголовок `Authorization`.

В сообщении об ошибке Archetype экранирует переносы строк и убирает из адреса запроса учётные данные, параметры после `?` и фрагмент после `#`. Не помещайте секреты в путь. Исходное исключение сторонней библиотеки в цепочке причин может содержать необработанный текст.

## Размер ответа

Предел `max_response_bytes` действует отдельно для каждого ответа шлюза и сервера OAuth, включая ошибки и передачу без `Content-Length`. По умолчанию допускается до 4 МиБ включительно. Учитываются все байты тела вместе с JSON-обёрткой. Встроенный транспорт прекращает чтение до добавления порции, выходящей за предел. При `Archetype\Database\HttpResponseTooLarge` клиент не разбирает тело, не обновляет токен и не повторяет запрос. Если превышен предел ответа OAuth, клиент не сохраняет полученный токен и не отправляет запрос данных. Шлюз мог успеть выполнить запись до отказа при чтении ответа. Проверьте результат перед повторной отправкой.

Для крупных выборок задайте стабильный порядок и ограничьте размер страницы, например `WHERE id > #{lastId} ORDER BY id LIMIT 500`. Учитывайте ширину строки. Даже при `selectStream()` HTTP-клиент сначала получает тело целиком. При разборе JSON память нужна и для тела, и для PHP-массивов. Единого верхнего предела расхода памяти такая настройка не задаёт.

## Как направить запросы на шлюз

Ниже приведены фрагменты для приложения с классом `App\Directory\User`, у которого есть свойства `int $id` и `string $email`. Клиента выбирают для каждого запроса отдельно. Здесь оба метода обращаются к шлюзу, поэтому `client="users-api"` указан и у `<select>`, и у `<update>`.

### `src/Directory/Repository.php`

```php
<?php
declare(strict_types=1);

namespace App\Directory;

interface Repository
{
    /** @return list<User> */
    public function findUsers(string $status): array;

    public function changeEmail(int $id, string $email): int;
}
```

### `mappers/directory.xml`

```xml
<mapper namespace="App\Directory" interface="App\Directory\Repository">
  <resultMap id="UserMap" type="App\Directory\User">
    <id property="id" column="id" cast="int"/>
    <result property="email" column="email"/>
  </resultMap>
  <select id="findUsers" client="users-api" resultMap="UserMap">
    SELECT id, email FROM users WHERE status = #{status}
  </select>
  <update id="changeEmail" client="users-api">
    UPDATE users SET email = #{email} WHERE id = #{id}
  </update>
</mapper>
```

После [генерации](../reference/cli-reference.md) создайте маппер с тем же реестром клиентов.

```php
$directory = \App\Directory\DirectoryRegistry::create($clients, new \Archetype\Mapper\SessionContext());
$users = $directory->findUsers('active');
```

## Что проверить перед записью

При временных ошибках, включая `429` и `5xx`, клиент может повторить отправку. Если шлюз выполнил запись, а ответ потерялся, повторное присвоение того же адреса и повторное увеличение баланса будут иметь разные последствия. Для операций, которые нельзя выполнять дважды, заранее определите, как шлюз распознаёт повтор.

HTTP-клиент не поддерживает транзакции, блокировки, `upsert` и `returning`. Два успешных вызова по HTTP остаются отдельными операциями. Если их нужно зафиксировать вместе, граница транзакции должна находиться там, где выполняется SQL.

Можно выполнять пакетные запросы и перебирать строки через `selectStream()`. HTTP-клиент сначала получает и разбирает весь ответ. Для больших выборок ограничьте размер страницы.

[Конфигурация клиентов](../reference/configuration.md) · [Ограничения](../reference/limitations.md) · [Обработка закрытых данных](../reference/security.md)
