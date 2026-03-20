# 🌐 HTTP-транспорт для микросервисов

Практический рецепт для `registerHttp`: выполнение mapper-statement через HTTP-клиент (`HttpClient`) с OAuth2 Client Credentials.

**Задача:** выполнять statement не локально, а через удалённый SQL-gateway, сохранив единый mapper-интерфейс.

**Минимальный рецепт:** `ClientRegistry::registerHttp(...)` + `client="users-api"` на нужных statement.

**Границы:** нет транзакций/locks/upsert/returning; endpoint-ы фиксированы (`/select|/insert|/update|/delete`); для prod обязателен safety-профиль и policy-check.

### Пример из жизни

Сценарий: у вас микросервисная архитектура. Сервис «Заказы» должен читать пользователей из сервиса «Аккаунты», у которого своя БД.

- Раньше вы вручную писали HTTP-клиент, парсили JSON, маппили на DTO. При добавлении нового поля нужно было менять и HTTP-запрос, и маппинг, и тесты.
- С HTTP-транспортом Archetype сервис «Аккаунты» выставляет SQL-gateway (фиксированные `/select`, `/insert`, ...), а сервис «Заказы» использует тот же mapper-интерфейс, что и для локальной БД:

```php
// В сервисе "Заказы" — тот же интерфейс, что работал бы с локальной БД
$user = $userRepo->getUser(42); // HTTP POST -> users-api/select
```

- OAuth2 Client Credentials обеспечивает авторизацию между сервисами, токен кэшируется автоматически.

Итого: при переходе модуля в отдельный микросервис вам не нужно переписывать бизнес-логику. Меняется только конфигурация клиента: `registerPdoPg` → `registerHttp`.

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
    'base_uri' => 'https://api.example.com',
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
    'base_uri' => 'https://api.example.com',
    'oauth' => [
        'token_url' => 'https://auth.example.com/oauth/token',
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

## ⚠️ Ограничения

1. У HTTP-клиента нет транзакций (`NoopTransactionExecutor`).
2. Capability-ограничения: нет `locks`, `upsert`, `returning`; есть `stream` и `bulk`.
3. Endpoint-ы фиксированы (`/select`, `/insert`, `/update`, `/delete`) и не настраиваются.

---

## 🛡️ Заметки по безопасности

HTTP-транспорт отправляет SQL и bind-параметры по сети. Это принципиально другая модель угроз по сравнению с локальным PDO.

**От чего защищают встроенные механизмы:**

- **SSRF (Server-Side Request Forgery).** Без ограничений злоумышленник может подставить `base_uri`, указывающий на внутренний сервис (`http://169.254.169.254/...`). Включайте `strict_dns_resolution=true` и `allow_private_network=false` в production.
- **Утечка credentials.** OAuth `client_secret` и токены передаются в заголовках. Используйте только `https` для `base_uri` и `oauth.token_url`.
- **Неконтролируемые хосты.** `host_allowlist` ограничивает набор хостов, к которым клиент может подключаться. Без allowlist любой redirect может увести запрос на чужой сервер.

**Production-профиль:**

```php
use Archetype\Database\HttpClientPolicy;

HttpClientPolicy::assertProductionSafe([
    'base_uri' => 'https://api.example.com',
    'strict_dns_resolution' => true,
    'allow_private_network' => false,
    'host_allowlist' => ['api.example.com', 'auth.example.com'],
    'oauth' => [
        'token_url' => 'https://auth.example.com/oauth/token',
        'client_id' => 'orders-service',
        'client_secret' => '***',
    ],
], 'users-api');
```

Вызывайте `assertProductionSafe()` при старте приложения или в CI — метод выбросит исключение, если конфиг не соответствует безопасным defaults.

**Что будет, если игнорировать:**

- `allow_private_network=true` в production — риск SSRF к metadata-сервисам облака (AWS IMDSv1, GCP metadata).
- `http://` вместо `https://` — SQL и bind-значения передаются открытым текстом.
- Пустой `host_allowlist` — redirect от скомпрометированного gateway уведёт запрос куда угодно.

---

## 🔗 См. также

- [Расширенная конфигурация](../reference/configuration.md)
- [Ограничения](../reference/limitations.md)
- [Транзакции](../reference/transactions.md)
- [Безопасность](../reference/security.md)
- [Главная](../index.md)
