# 🔒 Пессимистичные блокировки

Пессимистичный lock в Archetype задаётся только на `<select>` через `lock`/`lockWait` и превращается в SQL-хвост `FOR UPDATE`/`FOR SHARE` с опциями ожидания.

---

## 📋 Содержание

1. [Что поддерживается](#-что-поддерживается)
2. [XML-атрибуты `<select>`](#-xml-атрибуты-select)
3. [Какой SQL генерируется](#-какой-sql-генерируется)
4. [Динамический SQL, criteria, pagination](#-динамический-sql-criteria-pagination)
5. [Capability guard по провайдеру](#-capability-guard-по-провайдеру)
6. [Ограничения и ошибки parser](#-ограничения-и-ошибки-parser)
7. [Рабочие примеры](#-рабочие-примеры)
8. [Когда использовать](#-когда-использовать)
9. [Заметки по безопасности](#-заметки-по-безопасности)

---

## 🎯 Что поддерживается

Archetype поддерживает два режима блокировки:

- `lock="update"` -> `FOR UPDATE`
- `lock="share"` -> `FOR SHARE`

И два режима ожидания:

- `lockWait="nowait"` -> `NOWAIT`
- `lockWait="skip_locked"` -> `SKIP LOCKED`

`lockWait` работает только вместе с `lock`.

---

## 📝 XML-атрибуты `<select>`

| Атрибут | Значения | Комментарий |
|---------|----------|-------------|
| `lock` | `update \| share` | Разрешён только для `<select>` |
| `lockWait` | `nowait \| skip_locked` | Требует `lock` |

Нюанс parser:
- `lockWait` нормализуется (`skip-locked`, `skip locked` -> `skip_locked`).

---

## ⚙️ Какой SQL генерируется

Lock-клауза собирается из IR как:

- `update` -> `FOR UPDATE`
- `share` -> `FOR SHARE`
- `+ nowait` -> `... NOWAIT`
- `+ skip_locked` -> `... SKIP LOCKED`

Archetype добавляет lock в конец SQL через runtime helper `appendLock(...)`.

---

## 🔄 Динамический SQL, criteria, pagination

Lock применяется и для динамических запросов, и для Query API:

- сначала строится итоговый SQL (dynamic nodes, policy clauses, text substitution, projection/criteria/pagination);
- после этого добавляется `FOR UPDATE/SHARE` (lock всегда идёт в самом конце).

Это важно для запросов, где SQL меняется на runtime: lock всё равно попадёт в финальную строку.

Нюанс реализации:

- если запрос статический и не использует `criteria/pagination`, lock может быть “приклеен” ещё на этапе codegen (результат тот же);
- если используется `criteria` или `pagination`, lock добавляется уже после `apply()` этих объектов.

---

## 🧩 Capability guard по провайдеру

Для каждого statement с lock в сгенерированном коде есть проверка capability:

- `ProviderCapabilities::FEATURE_LOCKS`

Если клиент БД не поддерживает lock, выбрасывается runtime-ошибка до выполнения запроса.

---

## ⚠️ Ограничения и ошибки parser

- `lock` и `lockWait` доступны только на `<select>`.
- `lockWait` без `lock` -> ошибка парсинга.
- Неподдерживаемые значения `lock`/`lockWait` -> ошибка парсинга.
- `cacheTtl` нельзя комбинировать с `lock`.

Практика:
- lock имеет смысл использовать внутри явной транзакции (`beginTransaction ... commit/rollBack`), иначе эффект блокировки в autocommit-сценариях обычно краткоживущий.

---

## ✅ Рабочие примеры

`FOR UPDATE NOWAIT`:

```xml
<select id="getUserNowait" resultMap="UserMap" lock="update" lockWait="nowait">
  SELECT id, name FROM users WHERE id = #{id}
</select>
```

Ожидаемый SQL:

```sql
SELECT id, name FROM users WHERE id = ? FOR UPDATE NOWAIT
```

`FOR SHARE SKIP LOCKED` с динамическим `where`:

```xml
<select id="findUsersSkipLocked" resultMap="UserMap" lock="share" lockWait="skip_locked">
  SELECT id, name, status FROM users
  <where>
    <if test="status != null">AND status = #{status}</if>
  </where>
</select>
```

Ожидаемый SQL (если `status` передан):

```sql
SELECT id, name, status FROM users WHERE status = ? FOR SHARE SKIP LOCKED
```

---

## 📊 Когда использовать

### Пример из жизни

Очередь задач в таблице `jobs`:

- несколько воркеров конкурентно забирают задания
- нельзя, чтобы два воркера обработали одну и ту же запись

Типовой паттерн:

1. Открыть транзакцию.
2. Выбрать “следующую” задачу: `FOR UPDATE SKIP LOCKED` + `ORDER BY` + `LIMIT 1`.
3. Обновить статус/lock owner в той же транзакции.
4. Commit.

Без блокировок вы быстро получите race conditions, двойную обработку и “потерянные апдейты”.

- `FOR UPDATE`:
  денежные операции, счётчики, сценарии с обязательной сериализацией изменений.
- `FOR UPDATE NOWAIT`:
  когда важно быстро вернуть ошибку вместо ожидания блокировки.
- `FOR UPDATE/SHARE SKIP LOCKED`:
  воркеры очередей и конкурентный разбор задач.
- `FOR SHARE`:
  проверка согласованности перед последующим действием без эксклюзивного захвата.

---

## 🔐 Заметки по безопасности

- Блокировки легко превратить в DoS: если вы берёте `FOR UPDATE` “на широкий SELECT” (без узкого `WHERE`) и держите транзакцию долго, вы блокируете чужие операции.
- `SKIP LOCKED` без детерминированного `ORDER BY` может вести к starvation: одни и те же записи будут постоянно пропускаться/выбираться хаотично. Для очередей обычно нужен стабильный порядок (`created_at`, `id`).
- В связке с “tenant scope”/policy where: lock защищает от гонок, но не заменяет фильтры доступа. Всегда убеждайтесь, что `WHERE tenant_id = ...` применяется до lock (в Archetype lock добавляется в конце, после всех where-правил).

---

## 🔗 См. также

- [Транзакции](transactions.md)
- [XML-маппинг (справочник)](xml-mapping-reference.md)
- [Оптимистичные блокировки](optimistic-locking.md)
- [Диагностика](diagnostics.md)
