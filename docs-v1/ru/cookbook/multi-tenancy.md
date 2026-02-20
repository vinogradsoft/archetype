# 🏢 Мультитенантность

Рецепты для мультитенантных приложений: колонка tenant_id, схема на тенанта, динамический SQL.

---

## 📋 Содержание

1. [Подходы](#-подходы)
2. [Колонка tenant_id](#-колонка-tenant_id)
3. [Схема на тенанта](#-схема-на-тенанта)

---

## 🎯 Подходы

| Подход | Изоляция | Сложность |
|--------|---------|-----------|
| Колонка `tenant_id` | Логическая | Низкая |
| Схема на тенанта | Физическая | Средняя |
| БД на тенанта | Полная | Высокая |

---

## 🏷️ Колонка tenant_id

Все таблицы содержат колонку `tenant_id`. Каждый запрос фильтрует по текущему тенанту.

### Таблица

```sql
CREATE TABLE users (
    id        SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL,
    name      VARCHAR(100) NOT NULL,
    email     VARCHAR(200) NOT NULL
);

CREATE INDEX users_tenant_id ON users (tenant_id);
```

### XML с динамическим SQL

```xml
<select id="getUsers" resultMap="UserMap">
  SELECT id, name, email FROM users
  WHERE tenant_id = #{tenantId}
</select>

<select id="getUser" resultMap="UserMap">
  SELECT id, name, email FROM users
  WHERE id = #{id} AND tenant_id = #{tenantId}
</select>

<insert id="insertUser">
  INSERT INTO users (tenant_id, name, email)
  VALUES (#{tenantId}, #{user.name}, #{user.email})
</insert>

<update id="updateUser">
  UPDATE users
  SET name = #{user.name}, email = #{user.email}
  WHERE id = #{user.id} AND tenant_id = #{tenantId}
</update>

<delete id="deleteUser">
  DELETE FROM users
  WHERE id = #{id} AND tenant_id = #{tenantId}
</delete>
```

### Интерфейс

```php
interface UserRepository
{
    public function getUser(int $id, int $tenantId): User;

    /** @return User[] */
    public function getUsers(int $tenantId): array;

    public function insertUser(int $tenantId, User $user): void;
    public function updateUser(int $tenantId, User $user): void;
    public function deleteUser(int $id, int $tenantId): void;
}
```

### Обёртка для удобства

```php
class TenantUserRepository
{
    public function __construct(
        private readonly UserMapper $mapper,
        private readonly int $tenantId,
    ) {}

    public function getUser(int $id): User
    {
        return $this->mapper->getUser($id, $this->tenantId);
    }

    /** @return User[] */
    public function getUsers(): array
    {
        return $this->mapper->getUsers($this->tenantId);
    }
}
```

---

## 📂 Схема на тенанта

Каждый тенант — отдельная PostgreSQL-схема (`tenant_1`, `tenant_2`, ...).

### Настройка через textSubstitution

```xml
<mapper namespace="App\User" textSubstitution="identifier">
  <select id="getUsers" resultMap="UserMap">
    SELECT id, name, email FROM ${schema}.users
  </select>

  <insert id="insertUser">
    INSERT INTO ${schema}.users (name, email)
    VALUES (#{user.name}, #{user.email})
  </insert>
</mapper>
```

### PHP — передача схемы

```php
interface UserRepository
{
    /** @return User[] */
    public function getUsers(string $schema): array;
    public function insertUser(string $schema, User $user): void;
}
```

```php
$schema = 'tenant_' . $currentTenantId;
$users = $mapper->getUsers(schema: $schema);
```

### Несколько ClientRegistry

Для полной изоляции — отдельный клиент на тенанта:

```php
$clients->registerPdoPg("tenant_{$tenantId}", [
    'host'     => '127.0.0.1',
    'dbname'   => "app_tenant_{$tenantId}",
    'username' => 'postgres',
    'password' => 'secret',
]);
```

---

## 🔗 См. также

- [Динамический SQL](../reference/dynamic-sql-reference.md) — textSubstitution
- [Безопасность](../reference/security.md) — режимы textSubstitution
- [Расширенная конфигурация](../reference/configuration.md) — ClientRegistry
- [Главная](../index.md) — навигация
