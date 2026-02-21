# 🏢 Мультитенантность

Практический рецепт для tenant-изоляции в Archetype: встроенная tenant policy (`tenantColumn/tenantParam`) и альтернатива через schema-per-tenant.

---

## 📋 Содержание

1. [Рекомендуемый подход](#-рекомендуемый-подход)
2. [Встроенная tenant policy](#-встроенная-tenant-policy)
3. [Контракт интерфейса и `tenantParam`](#-контракт-интерфейса-и-tenantparam)
4. [Точечное отключение policy](#-точечное-отключение-policy)
5. [Ограничения и edge cases](#-ограничения-и-edge-cases)
6. [Schema per tenant (альтернатива)](#-schema-per-tenant-альтернатива)

---

## 🎯 Рекомендуемый подход

Для большинства проектов используйте встроенную policy:

- mapper-level `tenantColumn` + `tenantParam`;
- автоматическое добавление tenant-условия/значения в SQL;
- явное отключение через `applyTenantScope="false"` только там, где это действительно нужно.

Это уменьшает риск «забыли tenant-фильтр в одном запросе».

---

## 🧩 Встроенная tenant policy

### XML

```xml
<mapper namespace="App\User"
        interface="App\User\Repository"
        tenantColumn="tenant_id"
        tenantParam="tenantId">

  <select id="findUsers" resultType="array">
    SELECT id, email FROM users ORDER BY id
  </select>

  <insert id="insertUser">
    INSERT INTO users (id, email) VALUES (#{id}, #{email})
  </insert>

  <update id="renameUser">
    UPDATE users SET email = #{email} WHERE id = #{id}
  </update>

  <delete id="deleteUser">
    DELETE FROM users WHERE id = #{id}
  </delete>
</mapper>
```

### Что добавится автоматически

- `select/update/delete`: `... AND tenant_id = :tenantId` (или `WHERE tenant_id = :tenantId`, если `WHERE` ещё нет).
- `insert`: колонка `tenant_id` и значение `:tenantId` будут добавлены в `INSERT ... VALUES`.

Policy применяется и для static SQL, и для dynamic SQL (`<if>/<where>/<set>/...`), а также в bulk DML (`bulkParam`).

---

## 📐 Контракт интерфейса и `tenantParam`

Если policy активна для statement, параметр `tenantParam` должен быть в сигнатуре метода и быть scalar-типом.

```php
interface Repository
{
    /** @return array<int, array<string,mixed>> */
    public function findUsers(int $tenantId): array;

    public function insertUser(int $id, string $email, int $tenantId): int;

    public function renameUser(int $id, string $email, int $tenantId): int;

    public function deleteUser(int $id, int $tenantId): int;
}
```

Parser валидирует:

- `tenantColumn` и `tenantParam` задаются только вместе;
- `tenantParam` существует в интерфейсе;
- тип `tenantParam` scalar.

---

## 🔧 Точечное отключение policy

Для административных/cross-tenant запросов можно отключить tenant-scope на конкретном statement.

```xml
<select id="findUsersNoTenant" resultType="array" applyTenantScope="false">
  SELECT id, email FROM users ORDER BY id
</select>
```

Важно: после отключения вы полностью отвечаете за tenant-ограничения в этом запросе.

---

## ⚠️ Ограничения и edge cases

1. Top-level `UNION/INTERSECT/EXCEPT` не поддерживается вместе с auto-append policy-фильтрами (включая tenant-scope).
2. Если statement уже содержит ручной tenant-фильтр и policy не отключена, условие может дублироваться.
3. `tenantColumn` должен быть SQL-identifier (`column` или `table.column`).
4. `tenantParam` — только identifier, без dotted-path.

Практика: если используете set-операторы, отключайте `applyTenantScope` и добавляйте tenant-фильтрацию вручную в каждую ветку.

---

## 🗂️ Schema per tenant (альтернатива)

Когда нужна физическая изоляция на уровне схемы, используйте `${...}` только в `identifier`-режиме.

```xml
<mapper namespace="App\User" textSubstitution="identifier">
  <select id="findUsers" resultType="array">
    SELECT id, email FROM ${schema}.users
  </select>
</mapper>
```

```php
interface Repository
{
    /** @return array<int, array<string,mixed>> */
    public function findUsers(string $schema): array;
}
```

Для строгой изоляции на уровне подключения используйте разные клиенты в `ClientRegistry` (или `registerReadWrite` на каждый tenant).

---

## 🔗 См. также

- [XML-маппинг (основы)](../reference/xml-mapping.md)
- [Расширенная конфигурация](../reference/configuration.md)
- [Динамический SQL](../reference/dynamic-sql-reference.md)
- [Безопасность](../reference/security.md)
- [Главная](../index.md)
