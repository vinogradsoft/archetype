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

Lock применяется и для динамических запросов:

- сначала строится итоговый SQL (`if/where/choose/...`, затем `criteria/pagination`, если есть);
- после этого добавляется `FOR UPDATE/SHARE`.

Это важно для запросов, где SQL меняется на runtime: lock всё равно попадёт в финальную строку.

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

- `FOR UPDATE`:
  денежные операции, счётчики, сценарии с обязательной сериализацией изменений.
- `FOR UPDATE NOWAIT`:
  когда важно быстро вернуть ошибку вместо ожидания блокировки.
- `FOR UPDATE/SHARE SKIP LOCKED`:
  воркеры очередей и конкурентный разбор задач.
- `FOR SHARE`:
  проверка согласованности перед последующим действием без эксклюзивного захвата.

---

## 🔗 См. также

- [Транзакции](transactions.md)
- [XML mapping reference](xml-mapping-reference.md)
- [Оптимистичные блокировки](optimistic-locking.md)
- [Диагностика](diagnostics.md)
