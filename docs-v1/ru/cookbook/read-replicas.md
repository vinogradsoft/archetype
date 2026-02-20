# 📖 Чтение с реплик

Рецепты маршрутизации запросов: чтение с реплик, запись в мастер.

---

## 📋 Содержание

1. [Подход](#-подход)
2. [Настройка клиентов](#-настройка-клиентов)
3. [Атрибут client в XML](#-атрибут-client-в-xml)
4. [Пример](#-пример)

---

## 🎯 Подход

Archetype позволяет привязать каждый SQL-statement к конкретному клиенту через атрибут `client`. Это позволяет направлять SELECT на реплику, а DML — на мастер.

---

## 🔧 Настройка клиентов

```php
$clients = new ClientRegistry();

// Мастер — для записи
$clients->registerPdoPg('master', [
    'host'     => 'db-master.internal',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

// Реплика — для чтения
$clients->registerPdoPg('replica', [
    'host'     => 'db-replica.internal',
    'dbname'   => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);
```

---

## 📝 Атрибут client в XML

```xml
<mapper namespace="App\User"
        interface="App\User\UserRepository"
        client="master">

  <!-- Чтение — с реплики -->
  <select id="getUser" resultMap="UserMap" client="replica">
    SELECT id, name, email FROM users WHERE id = #{id}
  </select>

  <select id="findUsers" resultMap="UserMap" client="replica">
    SELECT id, name, email FROM users
  </select>

  <!-- Запись — на мастер (client по умолчанию из mapper) -->
  <insert id="insertUser">
    INSERT INTO users (name, email) VALUES (#{user.name}, #{user.email})
  </insert>

  <update id="updateUser">
    UPDATE users SET name = #{user.name} WHERE id = #{user.id}
  </update>

  <!-- Чтение после записи — с мастера -->
  <select id="getUserAfterWrite" resultMap="UserMap" client="master">
    SELECT id, name, email FROM users WHERE id = #{id}
  </select>
</mapper>
```

### Правила

- `client` на уровне `<mapper>` — клиент по умолчанию для всех statement
- `client` на уровне statement — переопределяет маппер
- Если `client` не указан нигде — используется `"default"`

---

## 🎯 Пример

```php
$clients = new ClientRegistry();
$clients->registerPdoPg('master', [...]);
$clients->registerPdoPg('replica', [...]);

$mapper = UserRegistry::create($clients);

// SELECT выполняется на replica
$user = $mapper->getUser(1);

// INSERT выполняется на master
$mapper->insertUser($newUser);

// SELECT на master (read-after-write consistency)
$freshUser = $mapper->getUserAfterWrite($newUser->id);
```

### Read-after-write

После записи в мастер реплика может ещё не синхронизироваться. Для критичных случаев используйте `client="master"` для SELECT сразу после записи.

---

## 🔗 См. также

- [Расширенная конфигурация](../reference/configuration.md) — ClientRegistry
- [XML-маппинг (основы)](../reference/xml-mapping.md) — атрибут client
- [Главная](../index.md) — навигация
