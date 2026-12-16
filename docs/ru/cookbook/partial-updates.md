# Частичные обновления

Практика обновления только нужных полей через `markDirty`, `snapshot`, динамический `<set>` и `writeMap`.

**Задача.** обновлять только изменённые поля (и избегать “UPDATE всех колонок”).

**Ограничения.** без `fields.*` условий в SQL partial-путь не работает; explicit-режим требует allowlist и поддержки field-update у mapper.

### Пример из жизни

Сценарий: в CRM-системе карточка клиента содержит 30+ полей. Менеджер меняет только телефон, но UPDATE отправляет все 30 значений.

- При полном UPDATE вы рискуете перезаписать изменения, сделанные параллельно другим менеджером (например, он обновил email, пока вы меняли телефон).
- С partial-update в SQL уходит только `SET phone = ?`:

```php
$client = $clientRepo->getClient(42);

$client->phone = '+7-999-123-45-67';

$uow->flush();
// UPDATE clients SET phone = ? WHERE id = ? — только изменённое поле
```

- `flush()` автоматически обнаружит изменения через snapshot-diff (snapshot снимается при загрузке в generated mapper).
- Если менеджер ничего не изменил и нажал «Сохранить», diff пустой — UPDATE вообще не выполняется. Меньше нагрузки на БД, меньше lock-конфликтов.

Итого: partial-update — это не просто оптимизация. Это защита от конкурентной перезаписи данных в сценариях, где несколько пользователей редактируют одну запись.

## Когда partial-update действительно работает

Обычно UPDATE обновляет все разрешённые поля. Partial-update нужен, когда вы хотите точно контролировать этот набор.

Базовые условия:

- В `resultMap` есть `update="..."` statement.
- В SQL update есть динамический `<set>` с проверками `fields.*`.
- Для write-path используется `markDirty($entity, [...])` или `markDirty($entity)` + `snapshot`.
- Для explicit partial (`markDirty(..., [...])`) mapper должен поддерживать field-update (`supportsFieldUpdate=true`).

Что делает UoW:

`markDirty($entity, ['name'])` регистрирует explicit partial-update, валидирует поля по allowlist (`updateFieldsAllowlist`) и при отсутствии field-update у mapper завершится ошибкой на `flush()`.

`markDirty($entity)` при наличии snapshot делает diff и обновляет только изменённые поля; если diff пустой, UPDATE пропускается. Без snapshot это обычный update-path (`fields = null`).

## Минимальный XML-шаблон

```xml
<resultMap id="UserMap" type="App\User\User" update="updateUser">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="name" column="name"/>
</resultMap>

<update id="updateUser">
  UPDATE users
  <set>
    <if test="fields.email">email = #{user.email},</if>
    <if test="fields.name">name = #{user.name},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

`fields.*` здесь ключевая часть: без неё partial-путь не будет работать как ожидается.

## `markDirty` с явным списком полей

```php
$user = $userMapper->getUser(1);
$user->name = 'Alice Updated';
$user->email = 'alice@example.test';

$uow->markDirty($user, ['name']);
$uow->flush();
// UPDATE users SET name = ? WHERE id = ?

$uow->markDirty($user);
$uow->flush();
// UPDATE users SET email = ? WHERE id = ?
```

Допустимые форматы:

- список: `['name', 'email']`
- map: `['name' => true, 'email' => true]`

`markDirty($user, ['name'])` запрашивает запись `name` даже при совпадении
со снимком. После этого прежний `email` остаётся в снимке, поэтому второе
сравнение обнаружит изменение. У управляемого объекта при включённом
автоматическом отслеживании достаточно второго `flush()`. Если новый
`email` сохранять не нужно, восстановите в объекте его исходное значение.

## Auto-diff через `snapshot`

### Автоматический режим (рекомендуемый)

По умолчанию `flush()` сам сканирует managed-сущности из identity map и находит изменения.
Если сущность загружена через маппер (snapshot снимается автоматически), вызывать
`markDirty()` не нужно:

```php
$user = $userMapper->getUser(1);

$user->name = 'Alice Updated';

$uow->flush();
// UPDATE users SET name = ? WHERE id = ? — только изменённое поле
```

Если ничего не изменилось — UPDATE не выполняется.

Автоматический скан можно отключить для batch-сценариев:

```php
$uow->setAutoDetectChanges(false);
```

### Ручной auto-diff

При ручном workflow используйте `snapshot()` + `markDirty()`:

```php
$user = $userMapper->getUser(1);
$uow->snapshot($user);

$user->name = 'Alice Updated';

$uow->markDirty($user);
$uow->flush();
```

Поведение:

- Есть snapshot + изменения: уйдёт partial-update по diff.
- Есть snapshot + нет изменений: update не будет.
- Нет snapshot: `markDirty($entity)` пойдёт в обычный update-path (без вычисленного полями diff).
- Если mapper не поддерживает field-update, `markDirty($entity)` всё равно может пройти, но update вызовется без `fields` (обычный update-path).

## `writeMap` и update-allowlist

`writeMap` задаёт, какие поля вообще допустимы для update.

```xml
<writeMap id="UserWrite" type="App\User\User">
  <field property="id" column="id" write="never"/>
  <field property="name" column="name" write="update"/>
  <field property="status" column="status" write="insert"/>
  <field property="email" column="email" write="both"/>
</writeMap>

<update id="updateUser" writeMap="UserWrite" writeParam="user">
  UPDATE users
  <set>
    <if test="fields.name">name = #{user.name},</if>
    <if test="fields.email">email = #{user.email},</if>
  </set>
  WHERE id = #{user.id}
</update>
```

В `markDirty($user, [...])` можно указать поля с `write="update"` или
`write="both"`. Без `writeMap` используются поля `resultMap` кроме идентификатора.
Для [`<set>` с маской полей](../reference/dynamic-sql-reference.md#маска-полей-для-частичного-обновления)
генератор оставляет только те ключи, для которых есть присваивания.
Для выборочной записи через `UnitOfWork` используйте прямые проверки `fields.имя`.
Составные условия, например `fields.name and user.id == 2`, допустимы в
самостоятельных SQL-методах. В графе записи такое условие может пропустить
запрошенное поле, поэтому генератор укажет на ошибку при сборке маппера.

Пример ошибки:

- `markDirty($user, ['status'])` при `write="insert"` -> `RuntimeException` (unknown update field).

## Optimistic lock и `versionProperty`

```xml
<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  <set>
    <if test="fields.name">name = #{user.name},</if>
    <if test="fields.version">version = #{user.version} + 1,</if>
  </set>
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

При частичной записи маппер добавляет поле версии в непустую маску `fields`
и возвращает его вместе с остальными записанными полями. Если транзакцию
откатить, `TransactionHookExecutor` восстановит прежнюю версию в объекте,
а `UnitOfWork` восстановит снимок. Остальные изменения объекта можно записать
повторно. См. [Оптимистические блокировки](../reference/optimistic-locking.md).

## Embeddable-поля в `fields`

Для `embeddable` в partial-update ключи `fields` соответствуют колонкам (с `columnPrefix`), а не dot-path свойств.

Пример:

- `<embeddable property="price" ... columnPrefix="price_">`
- поля в `<if test="...">`: `fields.price_amount`, `fields.price_currency`

## Типовые ошибки и как их избежать

1. В update SQL нет `fields.*`-условий, но используется `markDirty(..., [...])`.
2. В `markDirty` передано поле вне allowlist (`writeMap` / `resultMap`).
3. Используется explicit fields, но mapper не поддерживает field-update (`supportsFieldUpdate=false`) — ошибка на `flush()`.
4. Некорректное имя поля в `markDirty` (невалидный идентификатор) — `RuntimeException`.
5. В update-chain несколько optimistic statements — генерация завершится ошибкой.

## См. также

- [Unit of Work](../reference/unit-of-work.md) — snapshot, markDirty API
- [ResultMap и гидрация](../reference/result-mapping.md) — `resultMap` / write graph
- [XML-маппинг (основы)](../reference/xml-mapping.md) — update оператор
- [Динамический SQL](../reference/dynamic-sql-reference.md) — if, set
- [Главная](../index.md) — навигация
