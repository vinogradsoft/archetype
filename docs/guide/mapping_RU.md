# Mapping (RU)

Кратко: как описывать сущность через XML.

## Минимум
- `<resultMap>` — описывает поля/колонки.
- `<select>` — читающий запрос.
- `<insert>/<update>/<delete>` — DML.

### Минимальный CRUD
```
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
</resultMap>

<select id="getById" resultMap="UserMap">
  SELECT id, email FROM users WHERE id = #{id}
</select>

<insert id="insertUser">
  INSERT INTO users (id, email) VALUES (#{id}, #{email})
</insert>

<update id="updateUser">
  UPDATE users SET email = #{email} WHERE id = #{id}
</update>

<delete id="deleteUser">
  DELETE FROM users WHERE id = #{id}
</delete>
```

### ResultMap + каст
```
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="status" column="status" cast="class:App\User\UserStatus"/>
</resultMap>
```

См. `resources/templates/xml` и `docs/reference/xml-spec-v1.md`.

## Policy: soft delete и глобальные фильтры

Policy настраивается на уровне `<mapper>` и может переопределяться на уровне `<select>`.

### Политика на уровне mapper

```xml
<mapper
  namespace="App\User"
  interface="App\User\Repository"
  softDeleteColumn="deleted_at"
  globalFilter="tenant_id = #{scope.tenantId}"
>
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
  </resultMap>

  <select id="findUsers" resultMap="UserMap" withDeletedParam="withDeleted">
    SELECT id, email FROM users
  </select>
</mapper>
```

Что это даёт:
- `softDeleteColumn="deleted_at"` автоматически добавляет `deleted_at IS NULL` ко всем select
  (если select не отключил soft-delete).
- `withDeletedParam="withDeleted"` позволяет выключить soft-delete для конкретного вызова:
  когда `$withDeleted === true`, условие `deleted_at IS NULL` не добавляется.
- `globalFilter` добавляется как `WHERE`/`AND` автоматически и биндится безопасно.

### Переопределение на уровне select

```xml
<select id="findUsersNoSoftDelete" resultMap="UserMap" softDelete="false">
  SELECT id, email FROM users
</select>

<select id="findUsersNoGlobalFilter" resultMap="UserMap" applyGlobalFilter="false">
  SELECT id, email FROM users
</select>

<select
  id="findUsersByTenant"
  resultMap="UserMap"
  applyGlobalFilter="false"
  globalFilter="tenant_id = #{tenantId}"
>
  SELECT id, email FROM users
</select>
```

Поведение:
- `softDelete="false"` отключает mapper-level soft delete для этого select.
- `applyGlobalFilter="false"` отключает mapper-level `globalFilter`.
- `globalFilter` в select добавляет дополнительный фильтр только для этого select.

### Ограничения policy
- В `globalFilter` используйте только `#{...}` (например `#{tenantId}`, `#{scope.tenantId}`).
- `:param` в `globalFilter` запрещён: генератор требует `#{...}`, чтобы bind создавался автоматически.
- Поддерживается только путь глубиной 1 (`#{obj.prop}`), более глубокий путь не допускается.
- `withDeletedParam` должен ссылаться на `bool` параметр метода репозитория.
