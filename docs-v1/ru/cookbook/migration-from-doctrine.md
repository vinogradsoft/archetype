# 🔄 Миграция с Doctrine на Archetype

Пошаговый план перехода с Doctrine ORM на Archetype без «большого взрыва».

---

## 📋 Содержание

1. [Ключевые отличия](#-ключевые-отличия)
2. [Маппинг концепций Doctrine → Archetype](#-маппинг-концепций-doctrine--archetype)
3. [План миграции по шагам](#-план-миграции-по-шагам)
4. [Пример до/после](#-пример-допосле)
5. [Транзакции и блокировки](#-транзакции-и-блокировки)
6. [Чеклист релиза](#-чеклист-релиза)

---

## 🎯 Ключевые отличия

- В Doctrine маппинг обычно живёт в атрибутах/аннотациях/конфигах, в Archetype основной источник — XML.
- В Doctrine широко используется QueryBuilder/DQL, в Archetype вы пишете SQL явно.
- В Archetype много логики переносится в `codegen`: в рантайме меньше динамики и рефлексии.
- Unit of Work в Archetype явный: `add/persist/remove/flush`, `markDirty`, `removeOrphans`.

---

## 🧭 Маппинг концепций Doctrine → Archetype

| Doctrine | Archetype |
|---------|-----------|
| EntityManager | `UnitOfWork` + сгенерированные репозитории |
| Entity Repository | Интерфейс + XML mapper + сгенерированный `*Repository.php` |
| Attributes/Annotations mapping | XML (`<resultMap>`, `<select>`, `<writeMap>`, relations) |
| DQL / QueryBuilder | SQL в XML + dynamic SQL (`<if>`, `<where>`, `<foreach>`) |
| Lazy proxies | Генерируемые lazy-классы (опционально, через `lazy="true"`) |
| Lifecycle hooks | Явные вызовы в приложении/сервисах |
| Migrations | Внешний миграционный процесс + `schema export/diff --sql` (best-effort) |

---

## 🛠️ План миграции по шагам

### 1. Зафиксируйте SQL-контракты репозиториев

Сначала определите, какие методы реально нужны приложению.

- какие `SELECT/INSERT/UPDATE/DELETE` используются;
- какие DTO/Entity возвращаются;
- где есть пагинация, сортировка, блокировки.

### 2. Перенесите один bounded context

Не мигрируйте всё сразу. Возьмите один модуль (например, `User`) и полностью перенесите:

- интерфейс репозитория;
- XML-маппер;
- генерацию кода;
- интеграционные тесты.

### 3. Описывайте SQL прямо в XML

Это обычно самый полезный этап: вы видите реальный SQL и сразу контролируете планы выполнения.

```bash
php bin/archetype diagnostics --in mappers --strict
php bin/archetype codegen --in mappers --out src/Generated
```

> 💡 Если миграция идёт в consumer-проекте, обычно нужен `php vendor/bin/archetype ...`. См. [CLI-команды → Режим запуска CLI](../reference/cli-reference.md#-режим-запуска-cli).

### 4. Подключайте сгенерированные репозитории через DI

Заменяйте Doctrine-репозитории адаптерами/интерфейсами по одному use-case, не ломая весь сервисный слой.

### 5. Переведите запись на UoW

Для операций записи используйте явный сценарий:

- загрузили агрегат;
- изменили состояние;
- `persist(...)` / `remove(...)`;
- `flush()`.

Для частичных апдейтов используйте `markDirty($entity, ['field'])` и `writeMap`.

### 6. Уберите Doctrine по завершении модуля

Когда модуль полностью перешёл:

- исключите старые mapping-файлы Doctrine;
- удалите старые репозитории/конфиг;
- оставьте интеграционные тесты на уровне SQL-контракта.

---

## 🧪 Пример до/после

### До (Doctrine + QueryBuilder)

```php
public function findActiveUsers(string $emailPart): array
{
    return $this->createQueryBuilder('u')
        ->andWhere('u.active = :active')
        ->andWhere('u.email LIKE :q')
        ->setParameter('active', true)
        ->setParameter('q', '%' . $emailPart . '%')
        ->orderBy('u.id', 'DESC')
        ->getQuery()
        ->getResult();
}
```

### После (Archetype XML + generated repository)

Интерфейс:

```php
interface UserRepository
{
    /** @return User[] */
    public function findActiveUsers(string $emailPart): array;
}
```

XML:

```xml
<mapper namespace="App\User" interface="App\User\UserRepository">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
    <result property="active" column="active" cast="bool"/>
  </resultMap>

  <select id="findActiveUsers" resultMap="UserMap">
    SELECT id, email, active
    FROM users
    <where>
      active = true
      <if test="emailPart != null and emailPart != ''">
        AND email LIKE #{emailPart}
      </if>
    </where>
    ORDER BY id DESC
  </select>
</mapper>
```

Использование:

```php
$users = $userRepository->findActiveUsers('%@example.com%');
```

---

## 🔒 Транзакции и блокировки

Во время миграции важно сразу зафиксировать политику конкуренции:

- оптимистичные блокировки: `optimisticLock="true" versionProperty="version"` на `<update>`;
- пессимистичные блокировки: `lock="update|share" lockWait="nowait|skip_locked"` на `<select>`;
- retry-политика: через `RetryPolicy` и `TransactionExecutor`.

Это помогает избежать регрессий в write-path после ухода с Doctrine.

---

## ✅ Чеклист релиза

- `diagnostics --strict` проходит без ошибок.
- Интеграционные тесты на Postgres/MySQL зелёные.
- SQL-логирование включено для наблюдаемости.
- Для критичных update-путей включены optimistic lock или другая стратегия.
- Все Doctrine-репозитории в мигрируемом модуле удалены или отключены.

---

## 🔗 См. также

- [Быстрый старт](../tutorials/getting-started.md)
- [Первое CRUD-приложение](../tutorials/first-crud.md)
- [Unit of Work](../reference/unit-of-work.md)
- [XML-маппинг (полная спецификация)](../reference/xml-mapping-reference.md)
