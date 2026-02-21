# 🌐 HTTP-транспорт для микросервисов

Практический рецепт для `registerHttp`: выполнение mapper-statement через HTTP-клиент (`HttpClient`) с OAuth2 Client Credentials.

---

## 📋 Содержание

1. [Когда использовать](#-когда-использовать)
2. [Как это работает в рантайме](#-как-это-работает-в-рантайме)
3. [Базовая настройка `registerHttp`](#-базовая-настройка-registerhttp)
4. [OAuth2 Client Credentials](#-oauth2-client-credentials)
5. [Mapper с HTTP-клиентом](#-mapper-с-http-клиентом)
6. [Ограничения и безопасность](#-ограничения-и-безопасность)

---

## 🎯 Когда использовать

HTTP-клиент полезен, когда SQL выполняется не локально, а в удалённом data-сервисе (SQL-gateway), и вы хотите оставить единый mapper-интерфейс.

Важно: это не «прямой REST-mapper». Встроенный `HttpClient` отправляет statement в фиксированные endpoint-ы `/select`, `/insert`, `/update`, `/delete`.

---

## ⚙️ Как это работает в рантайме

Для любого statement с `client="..."` на HTTP-клиенте отправляется POST JSON:

- URI: `{base_uri}/select|insert|update|delete`
- body: `{"query": "...", "bind": {...}}`

`query` — SQL/текст statement из XML после подстановок и bind-нормализации.

Ожидаемый формат ответа:

- `select`: `{"rows": [...]}` или `{"data": [...]}`
- `insert`: `{"rowCount": n, "lastInsertId": "...", "rows": [...]}`
- `update/delete`: `{"rowCount": n}`

---

## 🔧 Базовая настройка `registerHttp`

```php
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();

$clients->registerHttp('users-api', [
    'base_uri' => 'https://api.internal',
    'headers' => [
        'Accept' => 'application/json',
        'X-Service' => 'orders-service',
    ],
]);
```

Поддерживаемые ключи конфигурации:

- `base_uri` (обязателен)
- `headers`
- `logger`
- `transport` (`HttpTransportInterface`) или legacy `http_client`
- `oauth`
- `allow_private_network`
- `strict_dns_resolution`
- `host_allowlist`

---

## 🔐 OAuth2 Client Credentials

```php
$clients->registerHttp('users-api', [
    'base_uri' => 'https://api.internal',
    'oauth' => [
        'token_url' => 'https://auth.internal/oauth/token',
        'client_id' => 'orders-service',
        'client_secret' => $_ENV['OAUTH_CLIENT_SECRET'],
        'extra_form' => ['scope' => 'users:read users:write'],
        'include_error_body_in_exception' => false,
    ],
]);
```

Поведение:

- токен запрашивается по `grant_type=client_credentials`;
- кэшируется до истечения (`expires_in`, с защитным leeway);
- при `401` делается refresh и повтор запроса;
- токен ставится в `Authorization: Bearer ...`.

---

## 📝 Mapper с HTTP-клиентом

`client` задаётся на уровне statement (не на уровне `<mapper>`).

```xml
<mapper namespace="App\User" interface="App\User\Repository">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
  </resultMap>

  <select id="findUsers" client="users-api" resultMap="UserMap">
    SELECT id, email FROM users WHERE status = #{status}
  </select>

  <update id="renameUser" client="users-api">
    UPDATE users SET email = #{email} WHERE id = #{id}
  </update>
</mapper>
```

```php
interface Repository
{
    /** @return User[] */
    public function findUsers(string $status): array;

    public function renameUser(int $id, string $email): int;
}
```

---

## ⚠️ Ограничения и безопасность

1. У HTTP-клиента нет транзакций (`NoopTransactionExecutor`).
2. Capability-ограничения: нет `locks`, `upsert`, `returning`; есть `stream` и `bulk`.
3. Endpoint-ы фиксированы (`/select`, `/insert`, `/update`, `/delete`) и не настраиваются.
4. Для прода используйте жёсткий профиль:
   - `strict_dns_resolution=true`
   - `allow_private_network=false`
   - заполненный `host_allowlist`
   - `https` для `base_uri` и `oauth.token_url`
5. Можно валидировать конфиг заранее:

```php
use Archetype\Database\HttpClientPolicy;

HttpClientPolicy::assertProductionSafe([
    'base_uri' => 'https://api.internal',
    'strict_dns_resolution' => true,
    'host_allowlist' => ['api.internal', 'auth.internal'],
    'oauth' => [
        'token_url' => 'https://auth.internal/oauth/token',
        'client_id' => 'orders-service',
        'client_secret' => '***',
    ],
], 'users-api');
```

---

## 🔗 См. также

- [Расширенная конфигурация](../reference/configuration.md)
- [Ограничения](../reference/limitations.md)
- [Транзакции](../reference/transactions.md)
- [Безопасность](../reference/security.md)
- [Главная](../index.md)
