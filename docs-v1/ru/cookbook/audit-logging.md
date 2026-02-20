# 📝 Аудит изменений

Рецепты для created_at/updated_at, логирование изменений через QueryLogger.

---

## 📋 Содержание

1. [created_at / updated_at](#-created_at--updated_at)
2. [Логирование SQL](#-логирование-sql)
3. [Таблица аудита](#-таблица-аудита)

---

## 📅 created_at / updated_at

### Через writeMap

```xml
<writeMap id="UserWrite" type="App\User">
  <field property="id" column="id" write="never"/>
  <field property="name" column="name"/>
  <field property="email" column="email"/>
  <field property="createdAt" column="created_at" write="insert"/>
  <field property="updatedAt" column="updated_at" write="update"/>
</writeMap>
```

- `created_at` записывается **только при INSERT**
- `updated_at` записывается **только при UPDATE**

### Через SQL (NOW())

Проще — установить значение в SQL:

```xml
<insert id="insertUser" keyProperty="user.id">
  INSERT INTO users (name, email, created_at, updated_at)
  VALUES (#{user.name}, #{user.email}, NOW(), NOW())
  RETURNING id
</insert>

<update id="updateUser">
  UPDATE users
  SET name = #{user.name},
      email = #{user.email},
      updated_at = NOW()
  WHERE id = #{user.id}
</update>
```

### Через DEFAULT в БД

```sql
CREATE TABLE users (
    id         SERIAL PRIMARY KEY,
    name       VARCHAR(100) NOT NULL,
    email      VARCHAR(200) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMP NOT NULL DEFAULT NOW()
);

-- Триггер для updated_at (PostgreSQL)
CREATE OR REPLACE FUNCTION update_timestamp()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER users_updated_at
  BEFORE UPDATE ON users
  FOR EACH ROW EXECUTE FUNCTION update_timestamp();
```

---

## 📊 Логирование SQL

### QueryLogger для аудита

```php
$logger = new QueryLogger(
    sink: function (string $level, string $kind, string $sql, ?array $bind, string $conn, ?float $ms): void {
        if ($kind !== 'select') {
            // Логируем только DML (insert, update, delete)
            $log = sprintf(
                "[%s] %s %s bind=%s duration=%.3fms",
                date('Y-m-d H:i:s'),
                $kind,
                $sql,
                json_encode($bind),
                $ms ?? 0
            );
            file_put_contents('var/log/audit.log', $log . "\n", FILE_APPEND);
        }
    },
    sampleRate: 1.0,   // логировать все запросы
    minLevel: 'debug',
);
```

### Мониторинг через QueryMetrics

```php
$metrics = new QueryMetrics();

// ... выполняем операции ...

$snapshot = $metrics->snapshot();
echo "INSERT: {$snapshot['byKind']['insert']['count']}\n";
echo "UPDATE: {$snapshot['byKind']['update']['count']}\n";
echo "DELETE: {$snapshot['byKind']['delete']['count']}\n";
```

---

## 📋 Таблица аудита

Для полноценного аудита — отдельная таблица изменений:

### Таблица

```sql
CREATE TABLE audit_log (
    id         SERIAL PRIMARY KEY,
    entity     VARCHAR(100) NOT NULL,
    entity_id  VARCHAR(50) NOT NULL,
    action     VARCHAR(10) NOT NULL,  -- insert, update, delete
    changes    JSONB,
    user_id    INT,
    created_at TIMESTAMP NOT NULL DEFAULT NOW()
);
```

### Запись аудита через маппер

```xml
<insert id="insertAudit">
  INSERT INTO audit_log (entity, entity_id, action, changes, user_id)
  VALUES (#{entity}, #{entityId}, #{action}, #{changes}::jsonb, #{userId})
</insert>
```

### Использование

```php
// После обновления пользователя
$mapper->updateUser($user);
$mapper->insertAudit(
    entity: 'User',
    entityId: (string) $user->id,
    action: 'update',
    changes: json_encode(['name' => $user->name]),
    userId: $currentUserId,
);
```

---

## 🔗 См. также

- [SQL-логирование](../reference/logging.md) — QueryLogger, QueryMetrics
- [Частичные обновления](partial-updates.md) — writeMap с write-режимами
- [Главная](../index.md) — навигация
