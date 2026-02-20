# 🔒 Пессимистичные блокировки

Блокировка строк на уровне БД: `FOR UPDATE`, `FOR SHARE`, `NOWAIT`, `SKIP LOCKED`.

---

## 📋 Содержание

1. [Принцип работы](#-принцип-работы)
2. [XML-настройка](#-xml-настройка)
3. [FOR UPDATE](#-for-update)
4. [FOR SHARE](#-for-share)
5. [lockWait](#-lockwait)
6. [С динамическим SQL](#-с-динамическим-sql)
7. [Когда использовать](#-когда-использовать)

---

## 🎯 Принцип работы

Пессимистичная блокировка захватывает строку на уровне БД при SELECT, не давая другим транзакциям её изменить (или прочитать, в зависимости от режима) до завершения текущей транзакции.

```sql
-- Заблокировать строку для обновления
SELECT id, name, balance FROM accounts WHERE id = 1 FOR UPDATE

-- Теперь другие транзакции ждут, пока мы не COMMIT/ROLLBACK
UPDATE accounts SET balance = balance - 100 WHERE id = 1
COMMIT
```

---

## 📝 XML-настройка

### Атрибуты `<select>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `lock` | | Режим блокировки: `update` или `share` |
| `lockWait` | | Поведение при занятой строке: `nowait` или `skip_locked` |

> ⚠️ `lockWait` требует указания `lock`.

Archetype автоматически добавляет `FOR UPDATE` / `FOR SHARE` в конец SQL при генерации кода.

---

## 🔓 FOR UPDATE

Эксклюзивная блокировка — другие транзакции не могут ни изменить, ни заблокировать строку:

```xml
<select id="getAccountForUpdate" resultMap="AccountMap" lock="update">
  SELECT id, name, balance FROM accounts WHERE id = #{id}
</select>
```

Генерируемый SQL:

```sql
SELECT id, name, balance FROM accounts WHERE id = ? FOR UPDATE
```

### Использование

```php
$tx = $client->getTransactionManager();
$tx->beginTransaction();

try {
    // Строка заблокирована — другие ждут
    $account = $mapper->getAccountForUpdate($id);
    $account->balance -= 100;
    $mapper->updateAccount($account);
    $tx->commit();
} catch (\Throwable $e) {
    $tx->rollBack();
    throw $e;
}
```

---

## 👁️ FOR SHARE

Разделяемая блокировка — другие транзакции **могут читать**, но **не могут изменять**:

```xml
<select id="findUsers" resultMap="UserMap" lock="share">
  SELECT id, name FROM users
  <where>
    <if test="status != null">AND status = #{status}</if>
  </where>
</select>
```

Генерируемый SQL:

```sql
SELECT id, name FROM users WHERE status = ? FOR SHARE
```

---

## ⏱️ lockWait

Контролирует поведение при попытке заблокировать уже занятую строку.

### nowait

Не ждать — сразу бросить исключение:

```xml
<select id="getUserNowait" resultMap="UserMap" lock="update" lockWait="nowait">
  SELECT id, name FROM users WHERE id = #{id}
</select>
```

```sql
SELECT id, name FROM users WHERE id = ? FOR UPDATE NOWAIT
```

### skip_locked

Пропустить заблокированные строки (полезно для очередей):

```xml
<select id="getNextTask" resultMap="TaskMap" lock="update" lockWait="skip_locked">
  SELECT id, payload FROM tasks WHERE status = 'pending'
  ORDER BY created_at
  LIMIT 1
</select>
```

```sql
SELECT id, payload FROM tasks WHERE status = 'pending'
ORDER BY created_at LIMIT 1
FOR UPDATE SKIP LOCKED
```

### Таблица режимов

| lockWait | Строка занята | Строка свободна |
|----------|:---:|:---:|
| *(не указан)* | Ожидание | Блокировка |
| `nowait` | Исключение | Блокировка |
| `skip_locked` | Пропуск строки | Блокировка |

---

## 🔄 С динамическим SQL

Блокировки работают и с динамическим SQL. Archetype добавляет `FOR UPDATE/SHARE` **после** построения динамического запроса:

```xml
<select id="findUsers" resultMap="UserMap" lock="share" lockWait="skip_locked">
  SELECT id, name, status FROM users
  <where>
    <if test="status != null">AND status = #{status}</if>
    <if test="name != null">AND name LIKE #{name}</if>
  </where>
</select>
```

Результат (если указан только status):

```sql
SELECT id, name, status FROM users WHERE status = ? FOR SHARE SKIP LOCKED
```

---

## 📊 Когда использовать

### Пессимистичные vs Оптимистичные

| Критерий | Пессимистичные (lock) | Оптимистичные (version) |
|----------|-----------------------|------------------------|
| Конфликты | Предотвращает | Обнаруживает |
| Производительность | Блокирует другие транзакции | Не блокирует |
| Подходит для | Частые конфликты, критичные данные | Редкие конфликты |
| Deadlock | Возможен | Невозможен |

### Типичные сценарии для пессимистичных блокировок

**FOR UPDATE:**
- Снятие/перевод денег (баланс)
- Обновление счётчика
- Эксклюзивный доступ к ресурсу

**FOR UPDATE NOWAIT:**
- API с быстрым ответом (не ждать блокировки)

**FOR UPDATE SKIP LOCKED:**
- Очередь задач (worker берёт первую свободную)
- Параллельная обработка пакетов

**FOR SHARE:**
- Проверка данных перед INSERT в связанную таблицу
- Гарантия что строка не будет удалена во время чтения

---

## 🔗 См. также

- [Оптимистичные блокировки](optimistic-locking.md) — версионирование
- [Транзакции](transactions.md) — beginTransaction, commit, rollBack
- [Динамический SQL](dynamic-sql-reference.md) — if, where
- [Главная](../index.md) — навигация
