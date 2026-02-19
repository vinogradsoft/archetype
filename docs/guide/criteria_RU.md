# Criteria / Query API (RU)

Минимальная схема:
- `<criteria>` в XML описывает доступные поля, операции и сортировки.
- Генерируется объект Criteria + метод `selectByCriteria(...)`.

### Пример
```
<criteria id="UserCriteria" entity="App\User\User">
  <field name="email" column="email" ops="eq,like"/>
  <field name="status" column="status" ops="eq,isnull"/>
  <sort name="created" column="created_at"/>
</criteria>

<select id="findUsers" resultMap="UserMap">
  SELECT id, email, status, created_at
  FROM users
  <where>
    ${criteria.where}
  </where>
  ${criteria.order}
  ${criteria.limit}
</select>
```

Подробности: `docs/reference/xml-spec-v1.md`.

### ABAC scope + keyset (большие выборки)

Для списков на больших таблицах (например, посты) policy лучше применять в SQL:

```xml
<pagination id="PostKeyset" mode="keyset">
  <field name="id" column="id" dir="desc"/>
</pagination>

<select id="findVisiblePosts" resultMap="PostMap" pagination="PostKeyset" policyScopeParam="scope">
  SELECT id, author_id, title
  FROM posts
</select>
```

`policyScopeParam` должен реализовывать `\Archetype\Policy\PolicyScopeProvider` и возвращать `\Archetype\Policy\SqlPolicyScope` (`WHERE` + bind-параметры).

Минимальный индекс для кейса “вижу только свои посты”:
- `CREATE INDEX idx_posts_author_id_id ON posts(author_id, id);`

Для keyset-пагинации индекс должен соответствовать сортировке.
