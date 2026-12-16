# Оптимистичные блокировки

Оптимистичный lock в Archetype настраивается через `<update optimisticLock="true">` и работает через write-graph путь (`UnitOfWork`).

## Что делает optimistic lock

Optimistic lock в Archetype завязан на write-graph (Unit of Work). Для statement с `optimisticLock="true"` runtime проверяет `rowCount` результата update:

- `rowCount > 0` -> update считается успешным;
- `rowCount == 0` -> бросается `\Archetype\Mapper\OptimisticLockException`.

Это обнаруживает конфликт конкурентного обновления (обычно когда версия в `WHERE` уже не совпадает).

Важно:

- Archetype не “добавляет версию в SQL” автоматически. Защиту от lost update вы обеспечиваете самим SQL (обычно `... WHERE id = ... AND version = ...`).
- Если вы вызываете update-метод напрямую (не через UnitOfWork/write graph), то исключение не бросается: вы получите обычный результат с `rowCount` и сами решаете, что делать.

## XML-атрибуты

Опции доступны только для `<update>`:

| Атрибут | Значение |
|---------|----------|
| `optimisticLock` | `true/false` |
| `versionProperty` | имя свойства версии (identifier) |

Правило parser:
- `versionProperty` допустим только вместе с `optimisticLock="true"`.

Минимальный пример:

```xml
<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  SET name = #{user.name},
      version = #{user.version} + 1
  WHERE id = #{user.id}
    AND version = #{user.version}
</update>
```

## Где именно выполняется проверка

Проверка optimistic lock генерируется в write-graph методах:
- `update*Self(...)`;
- `update*Fields(...)`.

Именно эти методы вызывает `UnitOfWork` при `persist()/markDirty()/flush()`.

Нюанс:
- обычный statement-метод `updateUser(...)` сам по себе optimistic-check не делает;
- lock-семантика ожидается через UoW/write-graph путь.

## `versionProperty` и авто-инкремент в объекте

Если указан `versionProperty`:

- перед update считывается текущее значение версии из сущности;
- после успешного update в объект записывается `version + 1`.

При активной транзакции с `TransactionHookExecutor` маппер запоминает значение
до каждого увеличения версии. Если отменить запись, версия в объекте вернётся
к значению на момент открытия транзакции или соответствующей точки сохранения.
Закрытие точки сохранения через `commit()` переносит обработчик отката на внешний
уровень. Несколько обновлений одного объекта отменяются в обратном порядке.

Например, при записи двух объектов первый `UPDATE` увеличил версию с 2 до 3,
а второй вызвал конфликт. После отката у первого объекта снова версия 2.
Изменения остальных полей сохраняются в памяти. При повторе после временной
ошибки `UnitOfWork` передаст в `WHERE` версию 2.

Обработчик привязан к клиенту из `<update>` и использует заданный в маппинге
способ присваивания. Пользовательский сеттер должен принимать предыдущее значение.
Без активной транзакции или при использовании исполнителя без поддержки
`TransactionHookExecutor` автоматическое восстановление версии недоступно.

Если `versionProperty` не указан:
- будет только проверка `rowCount`;
- авто-обновления поля версии в объекте не происходит.

## Partial update (`fields.*`)

Если задан `versionProperty`, сгенерированный маппер добавляет имя
версии к непустой маске полей. В простом `<set>`, составленном из проверок
`fields.*`, укажите отдельное присваивание для версии. Если такого ключа
нет, генерация завершается ошибкой.

После успешной записи маппер сохраняет новую версию в снимке.
Следующее сравнение не вызовет лишний `UPDATE` из-за изменения версии.
Если проверка числа строк выявит конфликт, маппер выбросит
`OptimisticLockException` с именем класса и идентификатором запроса.
Версия в объекте и снимок останутся прежними.

Пример SQL-шаблона:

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

## Ограничения и ошибки

- Для одного update-chain допускается только один statement с `optimisticLock="true"` (иначе ошибка генерации).
- Parser не проверяет бизнес-смысл SQL: защиту от lost update вы обеспечиваете сами через `WHERE ... version = ...`.
- `versionProperty` должен быть валидным identifier.
- Тип конфликтного исключения: `\Archetype\Mapper\OptimisticLockException`.

## Рабочий пример

```xml
<resultMap id="UserMap" type="App\User" update="updateUser">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <result property="version" column="version"/>
</resultMap>

<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users
  SET name = #{user.name},
      version = #{user.version} + 1
  WHERE id = #{user.id}
    AND version = #{user.version}
</update>
```

```php
use Archetype\Mapper\OptimisticLockException;

try {
    $user->name = 'Alice';
    $uow->persist($user);
    $uow->flush();
} catch (OptimisticLockException $e) {
    // конфликт конкурентного обновления
}
```

## Когда использовать

### Пример из жизни

Есть форма “Редактировать профиль”, которую могут открыть и сохранить в разное время два оператора.
Вы не хотите “тихо перетереть” изменения второго сохранения первым.

Оптимистичная блокировка в этом случае работает как “контроль версий”:

1. При чтении вы отдаёте `version` вместе с данными.
2. При сохранении делаете `UPDATE ... WHERE id = :id AND version = :version`.
3. Если `rowCount == 0`, значит кто-то уже изменил запись: вы возвращаете конфликт (например, HTTP 409) и предлагаете перезагрузить данные.

Используйте optimistic lock, когда:

- конфликт редкий, и вы хотите избегать блокировок (`FOR UPDATE`).
- важна защита от lost update.

## Заметки по безопасности

- Optimistic lock решает гонки обновления, но не заменяет авторизацию. Если у вас есть tenant/policy scope, убедитесь, что они участвуют в `WHERE` (явно или через policy/tenant scope), иначе можно обновить “чужую” запись.
- Не полагайтесь только на `rowCount` как на “проверку прав”: `rowCount == 0` означает и “конфликт версии”, и “не найдено/нет доступа”. В публичных API обычно нельзя раскрывать, какая из причин сработала.
- Если вы обновляете несколько таблиц/объектов одной командой, держите в голове, что optimistic lock проверяется ровно для одного statement в update-chain (по правилам генератора).

## См. также

- [Unit of Work](unit-of-work.md)
- [XML-маппинг (справочник)](xml-mapping-reference.md)
- [Частичные обновления](../cookbook/partial-updates.md)
- [Пессимистичные блокировки](pessimistic-locking.md)
