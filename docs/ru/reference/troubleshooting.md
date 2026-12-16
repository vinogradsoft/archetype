# Troubleshooting

Быстрый поиск решения по тексту ошибки или симптому.

Если ваша проблема не описана здесь, попробуйте:
1. `php vendor/bin/archetype diagnostics --in mappers --strict --json`
2. [FAQ](faq.md) — частые вопросы по категориям.

## Ошибки codegen и diagnostics

| Сообщение | Причина | Решение |
|-----------|---------|---------|
| `Interface not found: ...` | Интерфейс не существует или не загружен | Проверьте FQCN в `mapper@interface` и autoload |
| `Not an interface: ...` | Указан class вместо interface | `mapper@interface` должен быть именно `interface` |
| `Interface method has no statement: ...` | Метод интерфейса не покрыт XML statement | Добавьте `<select/insert/update/delete>` с таким `id` |
| `Unknown resultMap id: ...` | Опечатка в ссылке на `resultMap` | Проверьте `id` у `<resultMap>` в этом же mapper |
| `Unsupported return type ...` | Return type метода не совместим с XML | Сверьте return type интерфейса с типом statement |
| `Invalid profile name: ...` | Невалидное имя profile | Допустимы: `^[a-zA-Z_][a-zA-Z0-9_]*$` |
| `secret="true" requires ...` | Поле secret без converter | Задайте `secretConverter` на mapper или `converter` на поле |
| `converter and cast are mutually exclusive` | Оба атрибута на одном поле | Уберите один из двух: `cast` или `converter` |
| `Invalid bind expression ...` | Ошибка в `<bind value="...">` | Проверьте синтаксис выражения |
| `Unexpected token in test expression` | Ошибка в `test="..."` | Допустимы: identifiers, literals, boolean ops, comparisons |
| `Cannot redeclare ...` | Коллизия имён generated методов | Переименуйте statement `id` — конфликт с другим id или инфраструктурным методом |
| `stream select does not support relations` | `stream="true"` + relations | Уберите relations из `resultMap` или откажитесь от `stream` |
| `readOnly/noIdentity select does not support relations` | read-only + relations | Используйте обычный select или плоский resultMap |
| `cacheTtl is not allowed with stream/lock` | Несовместимые опции | `cacheTtl` работает только с обычным select |
| `lockWait requires lock` | `lockWait` без `lock` | Добавьте `lock="update"` или `lock="share"` |
| `bulkParam is not compatible with dynamic SQL` | Bulk + dynamic SQL | Bulk DML работает только со статическим SQL |
| `globalFilter must not contain ${...}` | Text substitution в globalFilter | Используйте `#{param}` для bind values |

## Ошибки runtime

| Сообщение | Причина | Решение |
|-----------|---------|---------|
| `Pessimistic lock requires an active transaction` | У выбранного клиента нет открытой транзакции | Вызовите маппер внутри [транзакции этого клиента](pessimistic-locking.md) |
| `Cannot refresh a locked … with unsaved changes or a missing snapshot` | Управляемый объект изменён или потерян снимок | Завершите локальные изменения или используйте отдельное чтение с `noIdentity="true"` для плоской карты |
| `Database client does not support feature '...'` | Capability-guard: statement использует фичу, недоступную клиенту | Проверьте capabilities через `diagnostics`. Пример: HTTP client не поддерживает `locks` |
| `Transaction executor does not support transactions` | Flush/transactional на нетранзакционном клиенте (HTTP/noop) | Используйте PDO client или `FlushOptions::withoutTransaction()` |
| `Optimistic lock failed for ...` | Версия строки изменилась (конкурентная запись) | Перечитайте сущность, примените изменения, повторите update |
| `Column ... not found in row` | SQL не возвращает колонку из resultMap | Проверьте SELECT-список и alias'ы в SQL |
| Connection refused / timeout | БД недоступна | Проверьте host/port/credentials в `registerPdoPg`/`registerPdoMy` |

## UnitOfWork и Identity Map

| Сообщение | Причина | Решение |
|-----------|---------|---------|
| `Id not null.` | `persist()`/`update()` вызван для объекта без ID | Для новых: `add()`/`insert()`. Или настройте `persistMissingId="insert"` |
| `Generated id was not assigned for ...` | Insert с `idStrategy=generated`, но ID не вернулся | Проверьте `keyProperty`, `returning` или `selectKey` |
| `Mapper does not support updateFields for ...` | `markDirty($e, $fields)`, но mapper без partial-update | Настройте `writeMap` и `updateFields` в resultMap |
| `Invalid dirty field name: ...` | Невалидное имя поля в `markDirty` | Допустимы: `^[a-zA-Z_][a-zA-Z0-9_]*$` |
| `Invalid relation name: ...` | `removeOrphans*` с невалидным именем relation | Используйте имя relation из mapper |
| `Identity map already has a different instance.` | Два объекта с одним ID в одном UoW | Используйте `merge()` или работайте с одним экземпляром |
| `Mapper does not implement AttachMergeMapper` | Вызов `attach`/`merge` без поддержки | Настройте mapper для attach/merge |

## Производительность

| Симптом | Вероятная причина | Решение |
|---------|-------------------|---------|
| Много одинаковых SELECT в логах | N+1 при загрузке связей | `batch="true"` на relation или JOIN через `resultMap` |
| Медленный flush с большим количеством сущностей | Много отдельных INSERT/UPDATE | `persistAll` с `bulkOperation` или bulk DML |
| Высокое потребление памяти | identity map/snapshot растут | `readOnly="true"` для read-only select, `clear()` между батчами |
| `cacheTtl` не даёт эффекта | Транзакция, новый локальный кеш или сброс региона после записи | Проверьте `cacheMode`, область жизни фабрики и [правила инвалидации](caching.md#инвалидация) |

## Schema tools

| Сообщение | Причина | Решение |
|-----------|---------|---------|
| `--continue-on-error requires --tx-scope=none` | Несовместимые флаги | Либо уберите `--continue-on-error`, либо добавьте `--tx-scope=none` |
| `Unapproved manual steps` | Manual zone без approval plan | Передайте `--manual-approval-plan plan.json` или уберите `--fail-on-unapproved-manual` |
| `Hook script not found / not executable` | Hook-скрипт отсутствует или нет execute bit | `chmod +x script.sh`, проверьте путь |
| `Hook policy violation: ...` | Script вне разрешённого каталога (`--hook-allow-root`) | Переместите hook или добавьте его каталог в `--hook-allow-root` |

## Быстрый чек перед дебагом

```bash
# 1. Валидация маппинга
php vendor/bin/archetype diagnostics --in mappers --strict --json

# 2. Проверка capabilities (нужна БД)
php vendor/bin/archetype diagnostics --in mappers --strict

# 3. SQL-логирование на dev
# Включите QueryLogger и смотрите повторяющиеся шаблоны
```

Если ошибка только в runtime:
- Включите SQL-логирование: [Логирование](logging.md)
- Проверьте retry-статистику: `$uow->retryStats()`
- Сверьте `profile`/`fetchProfile` и return types интерфейса.

## См. также

- [FAQ](faq.md) — частые вопросы по категориям
- [Ограничения](limitations.md) — жёсткие ограничения текущей версии
- [Диагностика](diagnostics.md) — как использовать `diagnostics`
- [Логирование](logging.md) — SQL-логирование и метрики
