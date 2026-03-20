# 📝 Аудит изменений

Практический рецепт по встроенной audit-policy: автозаполнение `created_at/updated_at` и `*_by` в `<insert>/<update>`.

**Задача:** автоматически проставлять audit-поля (timestamps и actor) на write-пути.

**Минимальный рецепт:** задать `audit*Column` + `auditActorParam` на `<mapper>`.

**Границы:** policy применяется только к `insert/update` и требует присутствия `auditActorParam` в сигнатуре методов, если используются `*_by` колонки.

---

## 📋 Содержание

1. [Что делает встроенная audit-policy](#-что-делает-встроенная-audit-policy)
2. [Когда применять](#-когда-применять)
3. [Какие проблемы решает](#-какие-проблемы-решает)
4. [Базовая настройка mapper](#-базовая-настройка-mapper)
5. [Контракт интерфейса для `auditActorParam`](#-контракт-интерфейса-для-auditactorparam)
6. [Как меняется SQL (static и dynamic)](#-как-меняется-sql-static-и-dynamic)
7. [Практический пример](#-практический-пример)
8. [Лог SQL как дополнительный аудит](#-лог-sql-как-дополнительный-аудит)
9. [Типовые ошибки](#-типовые-ошибки)

---

## 🎯 Что делает встроенная audit-policy

Mapper-level атрибуты автоматически расширяют SQL для DML:

- `auditCreatedAtColumn` -> в `<insert>` добавляется `CURRENT_TIMESTAMP`.
- `auditUpdatedAtColumn` -> `CURRENT_TIMESTAMP` в `<insert>` и `<update>`.
- `auditCreatedByColumn` -> в `<insert>` добавляется `:auditActorParam`.
- `auditUpdatedByColumn` -> `:auditActorParam` в `<insert>` и `<update>`.

Политика применяется только к `insert/update`. Для `delete/select` audit-колонки не дописываются.

---

## 🧭 Когда применять

Эта policy подходит, когда вам нужен базовый, дешёвый в поддержке аудит write-пути:

- У вас есть стандартные колонки `created_at/updated_at` и вы хотите гарантировать, что они заполняются везде, включая bulk и dynamic SQL.
- Вам нужно фиксировать actor (кто сделал изменение) в `created_by/updated_by` без копипасты `, updated_by = :actorId` в каждом `UPDATE`.
- У вас много мапперов/statement-ов, и вы хотите единый “проектный стандарт” аудита на уровне маппинга, а не на уровне договорённостей в коде.
- Вы хотите, чтобы audit-поля заполнялись в БД (через `CURRENT_TIMESTAMP`), а не зависели от времени на приложении.

Если вам нужно хранить “что именно изменилось” (diff), старые/новые значения, причину/контекст, подпись события, неизменяемый журнал для комплаенса, это уже другой уровень аудита (см. “Какие проблемы решает” и “Границы” выше).

### Пример из жизни

Сценарий: у вас SaaS с админкой, и поддержка часто “чинит руками” данные пользователей.

- Поддержка меняет email/тариф/флаг блокировки.
- Параллельно есть фоновые джобы, которые массово обновляют записи (миграции, перерасчеты), и скрипты, которые запускают разработчики.
- Через неделю приходит вопрос: “Почему у пользователя изменился тариф?” или “Кто поставил блокировку?”

Если audit-поля проставляются вручную в каждом `UPDATE`, это обычно ломается:
- где-то забыли `updated_by` и видно только время;
- где-то забыли `updated_at`;
- в dynamic SQL ветка условия сработала, но audit-поля не попали в `<set>`;
- bulk-операция обновила 1000 строк, а audit-поля вообще не обновились.

С audit-policy вы получаете единый контракт:
- любой `insert/update` автоматически выставит `updated_at` и `updated_by = :actorId`;
- `actorId` вы протягиваете из контекста запроса/джобы в методы репозитория.

Минимальный “сквозной” пример:

```php
// HTTP handler / job
$actorId = $auth->userId(); // или system actor для джоб

// Репозиторий (actorId обязателен в сигнатуре insert/update, где включена policy)
$repo->updateUserDynamic(id: 10, email: 'new@example.com', actorId: $actorId);
```

Итого: вы не получаете полный журнал событий, но быстро и стабильно отвечаете на вопрос “кто и когда последним менял запись” без отдельной инфраструктуры.

---

## 🧩 Какие проблемы решает

Чаще всего audit-policy решает практические проблемы:

- Несогласованность: в одном `UPDATE` забыли `updated_at`, в другом забыли `updated_by`, в третьем сделали иначе.
- Дублирование: одинаковые audit-assignments размазаны по десяткам SQL-строк и сложнее ревьюить реальные изменения в statement.
- Dynamic SQL: при `<set>` и сложных условиях проще забыть audit-поля, чем в “плоском” SQL.
- Bulk DML: вы получаете одинаковое поведение и для `insert/update` bulk-путей без ручной поддержки.
- Инциденты и разбор: `*_by` позволяет быстро ответить “кто последним менял запись” без отдельного event-log.

При этом важно понимать, что это не “полноценный аудит” в смысле immutable-log. Это быстрый слой базовой трассируемости на уровне записи.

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

## 🛡️ Заметки по безопасности

Audit-поля — это базовый уровень трассируемости. Для ряда сценариев этого достаточно, но важно понимать границы.

**Почему это важно:**

- **Расследование инцидентов.** `updated_by` + `updated_at` позволяют ответить «кто и когда последним менял запись» за минуты, а не за часы. Без этих полей придётся поднимать логи БД (если они вообще включены).
- **Compliance.** Для SOC 2, PCI DSS и подобных стандартов базовый audit trail — обязательное требование. Policy гарантирует, что ни один `INSERT/UPDATE` не пройдёт без audit-полей.
- **Подмена `actorId`.** Policy не валидирует, что `actorId` соответствует текущему аутентифицированному пользователю. Это ответственность вашего application layer. Протягивайте `actorId` из middleware/auth context, а не из пользовательского ввода.

**Что audit-policy НЕ даёт:**

- Не хранит старые значения (diff). Для полного журнала изменений нужен отдельный event-log или CDC.
- Не защищает от прямого SQL-доступа к БД (обходящего ORM). Для protection-in-depth рассмотрите DB-level audit (pgaudit, MySQL audit plugin).
- Не логирует `DELETE`. Если нужна трассировка удалений, комбинируйте с soft-delete policy.

---

## 🔗 См. также

- [XML-маппинг (основы)](../reference/xml-mapping.md)
- [XML-маппинг (полная спецификация)](../reference/xml-mapping-reference.md)
- [SQL-логирование и метрики](../reference/logging.md)
- [Главная](../index.md)
