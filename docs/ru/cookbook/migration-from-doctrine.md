# 🔄 Миграция с Doctrine на Archetype

Практический план перехода модуль за модулем без «big bang».

**Задача:** переехать с Doctrine без остановки разработки и без “big bang” переписывания.

**Минимальный рецепт:** фиксируйте интерфейсы репозиториев, переводите bounded context за bounded context, подключайте `diagnostics --strict` и codegen в CI с первого модуля.

**Границы:** `withTransaction` на нескольких источниках не 2PC; миграцию нужно строить так, чтобы модули могли жить на разных реализациях репозитория через DI.

### Пример из жизни

Сценарий: монолит на Doctrine, 40+ сущностей. Модуль «Отчёты» генерирует тяжёлые SQL с window-функциями и CTE, которые невозможно выразить через DQL.

- Вы уже написали raw SQL через `$connection->executeQuery(...)`, но потеряли маппинг, типизацию и change tracking.
- Вместо переписывания всего монолита вы берёте один bounded context — «Отчёты» — и переводите его на Archetype:
  - Фиксируете интерфейс `ReportRepository` (те же методы, что были).
  - Пишете XML-маппер с нужным SQL (CTE, window functions — без ограничений).
  - Подключаете generated-реализацию через DI, Doctrine для остальных модулей остаётся.
- Через месяц переводите следующий модуль. Doctrine и Archetype живут рядом через интерфейсы.

```php
// DI конфиг: для ReportRepository — Archetype, для UserRepository — пока Doctrine
$services->set(ReportRepository::class)
    ->factory([ArchetypeFactory::class, 'createReportRepository']);
```

Итого: миграция идёт итерациями. Каждый модуль можно перевести, протестировать и выкатить отдельно. Нет дня X, когда «всё переключается».

---

## 📋 Содержание

1. [Ключевые отличия](#-ключевые-отличия)
2. [Маппинг концепций Doctrine → Archetype](#-маппинг-концепций-doctrine--archetype)
3. [Стратегия миграции по шагам](#-стратегия-миграции-по-шагам)
4. [Пример до/после](#-пример-допосле)
5. [Транзакции и конкурентность](#-транзакции-и-конкурентность)
6. [Чеклист релиза модуля](#-чеклист-релиза-модуля)

---

## 🎯 Ключевые отличия

- В Doctrine маппинг чаще в атрибутах/аннотациях, в Archetype основной контракт — XML.
- В Doctrine типичный путь чтения — DQL/QueryBuilder, в Archetype — явный SQL + dynamic SQL.
- В Archetype код репозиториев генерируется заранее (`codegen`), рантайм проще и предсказуемее.
- Write-путь в Archetype обычно строится через `UnitOfWork`/`EntityManager` и generated `WriteGraphMapper`.

---

## 🧭 Маппинг концепций Doctrine → Archetype

| Doctrine | Archetype |
|---------|-----------|
| `EntityManager` | `EntityManager` (обёртка) + `UnitOfWork` |
| Repository class | интерфейс + XML + generated `*Mapper/*Repository` |
| Mapping attributes | XML: `<resultMap>`, `<select>`, `<insert>/<update>/<delete>`, `<writeMap>` |
| DQL / QueryBuilder | SQL в XML + `<if>/<where>/<foreach>/<trim>/<set>` |
| Change tracking | `snapshot(...)` и `markDirty(...)` + `persist(...)` |
| Lifecycle listeners/callbacks | `EventManager` + события `Events::*` |
| 2nd-level cache | нет встроенного distributed L2; есть in-process result cache (`cacheTtl`) и `SharedIdentityMap` |
| Migrations | отдельный инструмент миграций + `schema`/`diagnostics` как проверочный слой |

---

## 🛠️ Стратегия миграции по шагам

### 1. Зафиксируйте контракт репозитория

Сначала фиксируйте не реализацию, а интерфейс:

- какие методы реально нужны приложению;
- какие параметры и типы возвращаются;
- где нужны lock/retry/partial-update.

Это позволяет безопасно заменить backend реализации в DI.

### 2. Выберите один bounded context

Не мигрируйте весь монолит сразу. Возьмите модуль (например, `User`) и доведите его до production-ready:

- XML mapper;
- codegen;
- DI-подключение generated репозитория;
- интеграционные тесты.

### 3. Поднимите codegen+diagnostics в пайплайне

```bash
php vendor/bin/archetype diagnostics --in mappers --strict
php vendor/bin/archetype codegen --in mappers --out src/Generated
```

Если у проекта есть локальная обёртка `bin/archetype`, используйте её.

### 4. Включите Archetype через DI, оставив Doctrine в остальных модулях

Рабочая схема для перехода:

- модуль `A` уже читает/пишет через Archetype;
- модули `B/C` пока остаются на Doctrine;
- переключение по сервисам/интерфейсам, а не через глобальный флаг ORM.

### 5. Переведите write-path на `EntityManager`/`UnitOfWork`

Базовый путь записи:

1. загрузили агрегат через generated репозиторий;
2. изменили поля;
3. `persist(...)` или `delete(...)` в `EntityManager`;
4. `flush()`.

Для partial-update используйте `markDirty(...)` и `writeMap` (см. [✏️ Частичные обновления](partial-updates.md)).

### 6. Удалите Doctrine-часть из мигрированного модуля

После стабилизации модуля:

- удалите Doctrine mapping и старые repositories для этого модуля;
- оставьте интеграционные тесты SQL-контракта;
- зафиксируйте новые правила в CI (`diagnostics --strict`, `codegen`, tests).

---

## 🧪 Пример до/после

### До (Doctrine QueryBuilder)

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
    public function findActiveUsers(string $emailLike): array;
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
      <if test="emailLike != null and emailLike != ''">
        AND email LIKE #{emailLike}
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

## 🔒 Транзакции и конкурентность

При миграции важно сразу согласовать правила:

- optimistic lock: `<update optimisticLock="true" versionProperty="version">`;
- pessimistic lock: `<select lock="update|share" lockWait="nowait|skip_locked">`;
- retry для transient ошибок: `RetryPolicy` в `UnitOfWork`.

Если write-path критичный, добавляйте эти правила в первый же релиз модуля, а не «потом».

---

## ✅ Чеклист релиза модуля

- `diagnostics --strict` проходит.
- codegen выполняется в CI и локально воспроизводим.
- интеграционные тесты модуля зелёные.
- write-path покрыт блокировками/стратегией конкуренции.
- Doctrine-компоненты удалены для мигрированного модуля.

---

## 🔗 См. также

- [Интеграция с Laravel](integration-laravel.md)
- [Интеграция с Symfony](integration-symfony.md)
- [⚖️ Archetype vs Doctrine ORM](../reference/comparison-doctrine.md)
- [Unit of Work](../reference/unit-of-work.md)
- [XML-маппинг (полная спецификация)](../reference/xml-mapping-reference.md)
- [Транзакции](../reference/transactions.md)
