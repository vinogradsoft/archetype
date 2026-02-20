# 🌐 HTTP-транспорт для микросервисов

Рецепт маппинга REST API через HTTP-клиент Archetype.

---

## 📋 Содержание

1. [Когда использовать](#-когда-использовать)
2. [Настройка HTTP-клиента](#-настройка-http-клиента)
3. [OAuth2 аутентификация](#-oauth2-аутентификация)
4. [Пример маппера](#-пример-маппера)

---

## 🎯 Когда использовать

HTTP-транспорт полезен когда:
- Данные хранятся в другом микросервисе
- Нужен единый интерфейс для работы с данными (SQL и REST)
- Требуется OAuth2 аутентификация между сервисами

---

## 🔧 Настройка HTTP-клиента

```php
$clients = new ClientRegistry();

// Простой HTTP-клиент
$clients->registerHttp('users-api', [
    'base_uri' => 'https://users-api.internal',
    'headers' => [
        'Accept' => 'application/json',
        'X-Service' => 'orders-service',
    ],
]);
```

---

## 🔐 OAuth2 аутентификация

```php
$clients->registerHttp('users-api', [
    'base_uri' => 'https://users-api.internal',
    'oauth' => [
        'token_url'     => 'https://auth.internal/oauth/token',
        'client_id'     => 'orders-service',
        'client_secret' => getenv('OAUTH_CLIENT_SECRET'),
        'extra_form'    => [
            'scope'    => 'users:read users:write',
            'audience' => 'https://users-api.internal',
        ],
    ],
]);
```

Archetype автоматически:
- Получает токен через Client Credentials Grant
- Кэширует токен до истечения
- Обновляет при необходимости
- Добавляет `Authorization: Bearer <token>` к каждому запросу

---

## 📝 Пример маппера

### XML

```xml
<mapper namespace="App\User"
        interface="App\User\UserRepository"
        client="users-api">

  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="name" column="name"/>
    <result property="email" column="email"/>
  </resultMap>

  <select id="getUser" resultMap="UserMap">
    GET /api/users/#{id}
  </select>

  <select id="findUsers" resultMap="UserMap">
    GET /api/users
  </select>
</mapper>
```

### Использование

```php
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [...]);      // Локальная БД
$clients->registerHttp('users-api', [...]);     // Удалённый сервис

$userMapper = UserRegistry::create($clients);
$orderMapper = OrderRegistry::create($clients);

// Данные из REST API
$user = $userMapper->getUser(42);

// Данные из локальной БД
$orders = $orderMapper->getOrdersByUser($user->id);
```

---

## 🔗 См. также

- [Расширенная конфигурация](../reference/configuration.md) — registerHttp, OAuth2
- [Установка](../reference/installation.md) — настройка ClientRegistry
- [Главная](../index.md) — навигация
