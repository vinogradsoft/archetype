# 📖 Чтение с реплик

Роутинг запросов между primary и replica: автоматический split через `registerReadWrite` и ручной выбор клиента через `client` в XML.

---

## 📋 Содержание

1. [Подходы](#-подходы)
2. [Вариант A: `registerReadWrite` (рекомендуется)](#-вариант-a-registerreadwrite-рекомендуется)
3. [Вариант B: явный `client` в XML](#-вариант-b-явный-client-в-xml)
4. [Read-after-write и ограничения](#-read-after-write-и-ограничения)

---

## 🎯 Подходы

В Archetype есть 2 практики:

1. `registerReadWrite(...)` в `ClientRegistry`: один логический клиент, который сам отправляет `select` на replica, а DML на primary.
2. Явный `client` на уровне `<mapper>`/statement: полный ручной контроль, если нужно разные базы/кластеры для отдельных запросов.

---

## 🔀 Вариант A: `registerReadWrite` (рекомендуется)

### Настройка

```php
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();

$clients->registerPdoPg('app.primary', [
    'host' => 'db-master.internal',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$clients->registerPdoPg('app.replica', [
    'host' => 'db-replica.internal',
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
- После write включается sticky-окно (`stickySeconds`): чтения временно идут на primary.
- Если активна транзакция (`tx level > 0`), чтения всегда идут на primary.
- Если `replicaName` не задан, чтения тоже идут на primary.

---

## 📝 Вариант B: явный `client` в XML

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

---

## ⚠️ Read-after-write и ограничения

- Реплика может отставать от primary.
- Для критичного read-after-write:
  - либо используйте split-клиент со `stickySeconds`,
  - либо явно направляйте конкретный SELECT на primary (`client="master"`).
- Слишком маленький `stickySeconds` может дать stale-read при высокой реплика-лаг задержке.
- Слишком большой `stickySeconds` уменьшает разгрузку replica.

---

## 🔗 См. также

- [Расширенная конфигурация](../reference/configuration.md)
- [XML-маппинг (основы)](../reference/xml-mapping.md)
- [Главная](../index.md)
