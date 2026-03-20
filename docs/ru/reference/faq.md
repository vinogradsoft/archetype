# ❓ FAQ

Короткие ответы по частым проблемам в текущей версии Archetype: parser/codegen, runtime, UnitOfWork, performance и транзакции.

---

## 📋 Содержание

1. [Общие вопросы](#-общие-вопросы)
2. [Генерация и XML-маппинг](#-генерация-и-xml-маппинг)
3. [UnitOfWork и Identity Map](#-unitofwork-и-identity-map)
4. [Производительность: N+1, batch, cache](#-производительность-n1-batch-cache)
5. [Транзакции, locks и retry](#-транзакции-locks-и-retry)
6. [Быстрый чек перед дебагом](#-быстрый-чек-перед-дебагом)

---

## 🧭 Общие вопросы

### Почему XML + codegen, а не runtime mapping?

Это выбор в пользу **контракта и предсказуемости**:
- mapper — это явный артефакт, который можно валидировать до деплоя (`diagnostics`);
- репозитории и data-access слой генерируются заранее, поэтому runtime проще;
- SQL контролируемый (и не “прячется” в runtime метаданных).

См. также: [🩺 Диагностика и валидация](diagnostics.md), [📌 Ограничения](limitations.md).

### С чего начинать в новом проекте?

Минимальный путь:
1. [🎓 Быстрый старт](../tutorials/getting-started.md)
2. [🛠️ Первое CRUD-приложение](../tutorials/first-crud.md)
3. [✅ Путь в прод (checklist)](../tutorials/path-to-production.md)

### Как обновлять сгенерированный код?

- Если меняли XML, запускайте `codegen` заново.
- Перед codegen полезно прогонять `diagnostics --strict`, чтобы ловить ошибки раньше.

См. также: [🖥️ CLI-команды](cli-reference.md).

### Как проверять мапперы в CI “как gate”, а не формально?

Минимум:
- `diagnostics --no-sql --strict` чтобы ловить ошибки парсинга/контрактов.

Если в CI есть БД:
- запускайте `diagnostics --strict` (SQL prepare для статических SQL);
- при необходимости добавляйте `--schema` как best-effort проверку схемы.

Если вы хотите фейлить пайплайн при “нет DB env”, используйте `--json` и проверяйте `sql.skipped=false`.

См. также: [🩺 Диагностика и валидация](diagnostics.md).

### Как дебажить SQL и понять, что происходит в рантайме?

Практика:
- включите SQL-логирование на dev;
- посмотрите warnings/errors в `diagnostics`;
- если похоже на N+1, проверьте batch-select и лог повторяющихся select.

См. также: [📊 SQL-логирование и метрики](logging.md), [📦 Batch-select и N+1](batch-select.md).

### Как безопасно использовать `${...}` для сортировки/колонок?

Не прокидывайте в `${...}` пользовательский ввод напрямую.
Используйте `textSubstitution="identifier"` и allowlist-хелперы `SqlHelper` (external key -> заранее известный safe fragment).

См. также: [🛡️ Безопасность](security.md).

### Что делать, если нужно “production-safe” wiring (HTTP/logging/schema hooks)?

Используйте policy-guards на этапе bootstrap/CI: они помогают fail-fast ловить опасную конфигурацию до runtime.

См. [подготовку к запуску в продакшене](../tutorials/path-to-production.md).

---

## 🧩 Генерация и XML-маппинг

### `Interface not found: ...` / `Not an interface: ...`

Проверьте `mapper@interface` и автозагрузку (`vendor/autoload.php`).
Интерфейс должен существовать и быть именно интерфейсом.

### `Interface method has no statement: ...`

В интерфейсе есть метод, но в XML нет statement с таким `id` (или для выбранного `profile`).

Что проверить:
- `id` statement полностью совпадает с именем метода.
- Если используете `--profile`, есть statement с этим `profile` или fallback без profile.

### `Unknown resultMap id: ...`

Обычно это опечатка в `resultMap`, relation `resultMap` или в select-ссылках.
Проверьте, что `resultMap` объявлен в этом же mapper и `id` уникален.

### `Unsupported return type ...`

Сигнатура метода интерфейса и XML-конфигурация не совпали по контракту.
Частые причины:
- `select` c `resultMap`/`resultType` возвращает неподдерживаемый тип;
- `insert/update/delete` ожидают другой формат результата;
- union-тип возврата интерфейса не поддерживается.

### `Invalid profile name: ...`

`profile` должен быть валидным идентификатором: `^[a-zA-Z_][a-zA-Z0-9_]*$`.

### `cacheTtl is not allowed with stream select ...` / `cacheTtl is not allowed with lock select ...`

`cacheTtl` разрешён только для обычного `select` без `stream` и без `lock`.

### `lockWait requires lock ...` / `Unsupported lock wait ...`

`lockWait` работает только вместе с `lock="update|share"`.
Допустимые значения `lockWait`: `nowait`, `skip_locked` (а также формы `skip-locked`, `skip locked`).

### `batchChunk ...` ошибки

`batchChunk` должен быть положительным integer и допустим только в batch-сценариях:
- relation batch-select (`batch="true"`),
- или batch-операции relation write graph (`insertBatch/updateBatch/deleteBatch/detachBatch`).

### `stream select does not support relations ...` / `readOnly/noIdentity select does not support relations ...`

Для `stream`, `readOnly` и `noIdentity` нельзя использовать `resultMap` с `association/collection`.
Используйте плоский `resultMap` без relations или отдельный `select`.

### `secret="true" requires mapper secretConverter ...`

Если поле помечено `secret="true"`, на уровне `<mapper>` должен быть указан `secretConverter`.

### `Invalid bind expression ...` / `Unexpected token in test expression`

Ошибка в выражениях `<bind value="...">` или `test="..."` у dynamic SQL.
Проверьте синтаксис выражения и используемые функции/операторы.

---

## 🔁 UnitOfWork и Identity Map

### `Id not null.`

`persist()`/`update()` требуют непустой id для update-пути.
Для id в текущей логике пустыми считаются `null`, `''`, `0` (и для composite id - любой пустой компонент).

Что делать:
- для новых сущностей используйте `add()`/`insert()`;
- или настройте `idStrategy=generated` + корректный способ присвоения id (`selectKey`/`returning`).

### `Generated id was not assigned for ...`

Insert для `idStrategy=generated` не вернул/не присвоил id.
Проверьте `selectKey`, `returning` и то, что SQL/драйвер действительно возвращают ключ.

### `Mapper does not support updateFields for ...`

Вы передали поля в `markDirty($entity, $fields)`, но у mapper нет partial-update (`writeMap`/`updateFields`).

### `Invalid dirty field name: ...`

В `markDirty(..., $fields)` имя поля невалидно. Разрешены только идентификаторы вида `^[a-zA-Z_][a-zA-Z0-9_]*$`.

### `Invalid relation name: ...` / `Unsupported orphan relation: ...`

`removeOrphans*` принимает только валидные relation-имена из mapper.
Нельзя передавать nested-пути и произвольные строки.

### `Identity map already has a different instance.`

В одном UoW уже есть объект с тем же identity key.
Используйте `merge()` для повторного присоединения или работайте с одним экземпляром сущности в контексте UoW.

---

## ⚡ Производительность: N+1, batch, cache

### Как понять, что у меня N+1?

Признак: много однотипных `select` с разными bind в рамках одного use-case.
Практика:
- включите `QueryLogger` и смотрите повторяющиеся шаблоны;
- при необходимости подключите `QueryNPlusOneDetector`.

### Как убрать N+1 в relations?

Для relation-select используйте batch:

```xml
<collection property="items"
            select="findItemsByOwnerIds"
            column="owner_id"
            batch="true"
            batchChunk="200"/>
```

Для composite column mapping при batch-select требуется `selectBatchId`.

### Почему `cacheTtl` не даёт ожидаемого эффекта?

Важно:
- result cache работает только для `select` с `cacheTtl`;
- кэш хранится в памяти сгенерённого data-access класса (in-process);
- любой `insert/update/delete` этого mapper очищает его result cache.

### Что с statement cache?

Для PDO-клиентов настройте `statement_cache_size` (`>= 0`) или `statement_cache`.
Для production обычно имеет смысл положительный размер cache.

---

## 🔒 Транзакции, locks и retry

### `Optimistic lock failed for ...`

Кто-то уже изменил строку между чтением и обновлением.
Стандартный сценарий:
1. перечитать актуальное состояние;
2. повторно применить изменения;
3. выполнить update снова.

### `Database client does not support feature 'locks|upsert|returning|stream|bulk'`

Сгенерённый код проверяет capability клиента перед выполнением statement.
Проверьте:
- выбранный `client` у statement;
- `diagnostics` runtime capabilities (`tx/locks/upsert/returning/stream/bulk`);
- совместимость конкретной БД/драйвера с используемой фичей.

### `Transaction executor '...' does not support transactions (...)`

Транзакционный путь (`flush`, `transactional`, bulk operation) вызван на executor без поддержки транзакций (например HTTP/noop).
Нужен транзакционный DB client, либо `FlushOptions::withoutTransaction()` для нетранзакционного flush-сценария.

### Что делать при deadlock/serialization conflict?

`UnitOfWork` по умолчанию использует безопасный retry-policy:
- `RetryPolicy::forDeadlocks(maxRetries: 1, baseDelayMs: 0, maxDelayMs: 0, jitter: 0.0)`.

Можно настроить агрессивнее:

```php
use Archetype\Database\RetryPolicy;

$uow->setRetryPolicy(
    RetryPolicy::forDeadlocks(
        maxRetries: 3,
        baseDelayMs: 50,
        maxDelayMs: 1000,
        jitter: 0.2
    )
);
```

### `withTransaction` на нескольких клиентах — это атомарно?

Нет, это best-effort координация через `CompositeTransactionManager`, не 2PC.
При частичном сбое commit между источниками возможен partial commit.

---

## ✅ Быстрый чек перед дебагом

1. Прогоните валидацию:

```bash
php bin/archetype diagnostics --in mappers --strict --json
```

2. Проверьте runtime capabilities в выводе diagnostics.
3. Сверьте `profile/fetch-profile`, `resultMap`, return types интерфейса и XML `id`.
4. Для runtime-конфликтов проверьте логи SQL и retry-статистику UoW (`retryStats()`).

---

## 🔗 См. также

- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [Динамический SQL](dynamic-sql-reference.md)
- [Unit of Work](unit-of-work.md)
- [Batch-select и N+1](batch-select.md)
- [Кэширование](caching.md)
- [Транзакции](transactions.md)
- [Оптимистичные блокировки](optimistic-locking.md)
- [Пессимистичные блокировки](pessimistic-locking.md)
- [Диагностика](diagnostics.md)
