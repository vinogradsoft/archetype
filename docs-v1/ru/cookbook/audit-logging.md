# 📝 Аудит изменений

Практический рецепт по встроенной audit-policy: автозаполнение `created_at/updated_at` и `*_by` в `<insert>/<update>`.

---

## 📋 Содержание

1. [Что делает встроенная audit-policy](#-что-делает-встроенная-audit-policy)
2. [Базовая настройка mapper](#-базовая-настройка-mapper)
3. [Контракт интерфейса для `auditActorParam`](#-контракт-интерфейса-для-auditactorparam)
4. [Как меняется SQL (static и dynamic)](#-как-меняется-sql-static-и-dynamic)
5. [Практический пример](#-практический-пример)
6. [Лог SQL как дополнительный аудит](#-лог-sql-как-дополнительный-аудит)
7. [Типовые ошибки](#-типовые-ошибки)

---

## 🎯 Что делает встроенная audit-policy

Mapper-level атрибуты автоматически расширяют SQL для DML:

- `auditCreatedAtColumn` -> в `<insert>` добавляется `CURRENT_TIMESTAMP`.
- `auditUpdatedAtColumn` -> `CURRENT_TIMESTAMP` в `<insert>` и `<update>`.
- `auditCreatedByColumn` -> в `<insert>` добавляется `:auditActorParam`.
- `auditUpdatedByColumn` -> `:auditActorParam` в `<insert>` и `<update>`.

Политика применяется только к `insert/update`. Для `delete/select` audit-колонки не дописываются.

---

## 🧩 Базовая настройка mapper

```xml
<mapper namespace="App\User"
        interface="App\User\Repository"
        auditCreatedAtColumn="created_at"
        auditUpdatedAtColumn="updated_at"
        auditCreatedByColumn="created_by"
        auditUpdatedByColumn="updated_by"
        auditActorParam="actorId">

  <insert id="insertUser">
    INSERT INTO users (id, email)
    VALUES (#{id}, #{email})
  </insert>

  <update id="updateUser">
    UPDATE users
    SET email = #{email}
    WHERE id = #{id}
  </update>
</mapper>
```

Важные правила parser:

- если задан `auditCreatedByColumn` или `auditUpdatedByColumn`, `auditActorParam` обязателен;
- если задан `auditActorParam`, должен быть минимум один из `audit*ByColumn`;
- `auditActorParam` должен быть валидным identifier.

---

## 📐 Контракт интерфейса для `auditActorParam`

Если используется `auditActorParam`, соответствующий параметр должен быть в методах `insert/update`, где применяется policy, и быть scalar-типом.

```php
interface Repository
{
    public function insertUser(int $id, string $email, int $actorId): int;

    public function updateUser(int $id, string $email, int $actorId): int;
}
```

Что валидируется:

- параметр существует (иначе parse error `Unknown parameter ... for auditActorParam`);
- параметр scalar (иначе parse error `auditActorParam ... must be scalar`).

---

## ⚙️ Как меняется SQL (static и dynamic)

Для статического SQL policy встраивается в сгенерированный DataAccess SQL:

- `INSERT INTO ... (...) VALUES (...)` -> дополняются колонка и значение;
- `UPDATE ... SET ... WHERE ...` -> в `SET` добавляются audit-assignments.

Для dynamic SQL (`<if>/<set>/...`) дописывание происходит в runtime через `SqlHelper::appendInsertColumnValue/appendSetAssignment`.

То же поведение используется и в bulk DML (`bulkParam`) для `insert/update`.

---

## ✅ Практический пример

### XML

```xml
<mapper namespace="App\User"
        interface="App\User\Repository"
        auditCreatedAtColumn="created_at"
        auditUpdatedAtColumn="updated_at"
        auditCreatedByColumn="created_by"
        auditUpdatedByColumn="updated_by"
        auditActorParam="actorId">

  <insert id="insertUser">
    INSERT INTO users (id, email)
    VALUES (#{id}, #{email})
  </insert>

  <update id="updateUserDynamic">
    UPDATE users
    <set>
      <if test="email != null">email = #{email}</if>
    </set>
    WHERE id = #{id}
  </update>
</mapper>
```

### Интерфейс

```php
interface Repository
{
    public function insertUser(int $id, string $email, int $actorId): int;

    public function updateUserDynamic(int $id, ?string $email, int $actorId): int;
}
```

### Использование

```php
$repo->insertUser(id: 10, email: 'a@example.com', actorId: 501);
$repo->updateUserDynamic(id: 10, email: 'new@example.com', actorId: 501);
```

Результат: `created_at/updated_at/created_by/updated_by` заполняются автоматически, без ручного дублирования в каждом statement.

---

## 📊 Лог SQL как дополнительный аудит

Для аудита на уровне запросов подключайте `QueryLogger` (особенно для `insert/update/delete`):

```php
use Archetype\Diagnostics\QueryLogger;

$logger = QueryLogger::forProduction(
    static function (string $level, string $kind, string $sql, ?array $bind, string $conn, ?float $ms): void {
        if ($kind === 'insert' || $kind === 'update' || $kind === 'delete') {
            // Пишите в sink (файл/ELK/OTel и т.д.)
        }
    }
);
```

Это не заменяет бизнес-аудит по сущностям, но даёт операционный след SQL-вызовов.

---

## ⚠️ Типовые ошибки

1. `audit*ByColumn` задан, но нет `auditActorParam`.
2. `auditActorParam` есть в mapper, но отсутствует в сигнатуре метода.
3. `auditActorParam` передан как не-scalar тип (`array/object`).
4. Ручное добавление тех же audit-колонок в SQL вместе с policy (получится дублирование).
5. Нестандартный SQL-паттерн без `INSERT ... VALUES` или `UPDATE ... SET` — авто-дописка audit-частей может не сработать.

---

## 🔗 См. также

- [XML-маппинг (основы)](../reference/xml-mapping.md)
- [XML-маппинг (полная спецификация)](../reference/xml-mapping-reference.md)
- [SQL-логирование и метрики](../reference/logging.md)
- [Главная](../index.md)
