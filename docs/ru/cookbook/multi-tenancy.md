# Мультитенантность

Практический рецепт для tenant-изоляции в Archetype: встроенная tenant policy (`tenantColumn/tenantParam`) и альтернатива через schema-per-tenant.

**Задача.** гарантировать tenant-изоляцию на уровне mapper-слоя (минимизировать риск “забыли tenant-фильтр”).

**Ограничения.** при top-level `UNION/INTERSECT/EXCEPT` auto-append policy не работает; для таких statement используйте `applyTenantScope="false"` и фильтрацию вручную в каждой ветке.

### Пример из жизни

Сценарий: SaaS-платформа для управления проектами. Каждая компания — отдельный tenant, данные хранятся в одной БД.

- Без tenant policy разработчик забывает добавить `WHERE tenant_id = ?` в один из SELECT — и пользователь видит задачи чужой компании. Это не баг с ошибкой 500, это утечка данных — самый неприятный класс инцидентов.
- С `tenantColumn="tenant_id"` + `tenantParam="tenantId"` фильтр добавляется автоматически к каждому `select/update/delete`, а `tenant_id` вставляется в каждый `insert`:

```php
// tenantId обязателен в сигнатуре — его невозможно «забыть»
$tasks = $taskRepo->findTasks(tenantId: $currentTenant->id);
```

- Для административного dashboard, где нужен cross-tenant доступ, вы явно отключаете policy: `applyTenantScope="false"`. Это сознательное решение, видимое в XML, а не случайное отсутствие фильтра.

Итого: tenant-изоляция становится контрактом на уровне маппера. Parser не даст скомпилировать маппер без `tenantParam` в интерфейсе — защита работает на этапе codegen, а не в продакшене.

## Рекомендуемый подход

Для большинства проектов используйте встроенную policy:

- mapper-level `tenantColumn` + `tenantParam`;
- автоматическое добавление tenant-условия/значения в SQL;
- явное отключение через `applyTenantScope="false"` только там, где это действительно нужно.

Это уменьшает риск «забыли tenant-фильтр в одном запросе».

## Встроенная tenant policy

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

Политика действует в статическом и динамическом SQL, в том числе в `bulkParam`. При нескольких строках `VALUES` каждая строка получает значение `tenantId`. Указывайте список колонок явно. Автоматическое дополнение `INSERT ... SELECT` не поддерживается.

Не указывайте `tenant_id` в списке колонок `INSERT` при активной политике. Генератор отвергнет повторную колонку. Если список колонок вычисляется при выполнении, проверка пройдёт после сборки запроса, до обращения к базе.

Если `WHERE` содержит `OR`, условие арендатора действует на обе ветви, в том числе после подстановки SQL-фрагмента. Например, поиск по двум идентификаторам даст следующий фильтр.

```sql
WHERE (id = :first OR id = :second) AND tenant_id = :tenantId
```

## Контракт интерфейса и `tenantParam`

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

## Точечное отключение policy

Для административных/cross-tenant запросов можно отключить tenant-scope на конкретном statement.

```xml
<select id="findUsersNoTenant" resultType="array" applyTenantScope="false">
  SELECT id, email FROM users ORDER BY id
</select>
```

Важно: после отключения вы полностью отвечаете за tenant-ограничения в этом запросе.

## Ограничения и edge cases

1. Top-level `UNION/INTERSECT/EXCEPT` не поддерживается вместе с auto-append policy-фильтрами (включая tenant-scope).
2. Если statement уже содержит ручной tenant-фильтр и policy не отключена, условие может дублироваться.
3. `tenantColumn` должен быть SQL-identifier (`column` или `table.column`).
4. `tenantParam` — только identifier, без dotted-path.

Практика: если используете set-операторы, отключайте `applyTenantScope` и добавляйте tenant-фильтрацию вручную в каждую ветку.

## Schema per tenant (альтернатива)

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

## Заметки по безопасности

Мультитенантность — один из самых критичных аспектов безопасности в SaaS-приложениях. Утечка данных между tenant-ами — это не просто баг, это инцидент с юридическими последствиями.

**От чего защищает встроенная policy:**

- **Случайный cross-tenant доступ.** Без policy каждый SELECT/UPDATE/DELETE должен содержать ручной `WHERE tenant_id = ?`. Один пропущенный фильтр — и данные одного клиента видны другому. Policy устраняет этот класс ошибок: фильтр добавляется автоматически, а `tenantParam` обязателен в сигнатуре метода.
- **INSERT без tenant.** Policy автоматически добавляет `tenant_id` в INSERT — невозможно создать запись без привязки к tenant-у.
- **Неконтролируемое отключение.** `applyTenantScope="false"` задаётся явно в XML и видно на code review. Это сознательное исключение, а не случайность.

**Что стоит проверять:**

- В CI: `diagnostics --strict` поймает маппер с `tenantColumn` без `tenantParam` в интерфейсе.
- При `applyTenantScope="false"` убедитесь, что statement доступен только администраторам / системным процессам.
- Для `UNION/INTERSECT/EXCEPT` добавляйте tenant-фильтр вручную в каждую ветку — auto-append в этом случае не работает.
- При schema-per-tenant (`${schema}`) используйте только `textSubstitution="identifier"` — режим `raw` допускает SQL-инъекцию через имя схемы.

## См. также

- [XML-маппинг (основы)](../reference/xml-mapping.md)
- [Расширенная конфигурация](../reference/configuration.md)
- [Динамический SQL](../reference/dynamic-sql-reference.md)
- [Безопасность](../reference/security.md)
- [Главная](../index.md)
