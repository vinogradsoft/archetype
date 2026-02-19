# Concurrency (retry + locks)

Короткий reference по конкурентности в Archetype: какие ретраи включены по умолчанию, и как работают optimistic/pessimistic lock.

## Default retry policy в UoW

`UnitOfWork` по умолчанию включает безопасный ретрай для `flush()`:
- `maxRetries=1`
- `baseDelayMs=0`
- `maxDelayMs=0`
- `jitter=0.0`

Ретраи срабатывают только для retriable DB-ошибок:
- SQLSTATE: `40001` (serialization failure), `40P01` (deadlock, Postgres)
- Driver code: `1213` (deadlock, MySQL), `1205` (lock wait timeout)

Важно:
- retry оборачивает весь `flush()` в новую транзакцию;
- если в `flush()` есть внешние side-effects (например HTTP), учитывайте риск дубликатов;
- отключить retry можно явно: `UnitOfWork::setRetryPolicy(null)`.

### Матрица режимов flush (retry + transaction envelope)

- `per_flush`: UoW открывает/коммитит транзакцию, retry включен.
- `join_existing` при `tx level = 0`: эквивалент `per_flush` (transaction envelope + retry).
- `join_existing` при `tx level > 0`: UoW не открывает новую транзакцию и не ретраит (решение у внешнего транзакционного контекста).
- `no_transaction`: без transaction envelope и без retry.
- `fastSingleStatement`:
  - при выполнении guard-условий fast-path: без transaction envelope и без retry;
  - при fallback (guard не прошли): поведение как у `per_flush` (transaction envelope + retry).

Метрики retry:

```php
$uow->flush();
$stats = $uow->retryStats();
// ['lastFlushRetries' => 0, 'totalRetries' => 2]
```

## Fast-path single-statement flush

Опционально можно включить fast-path для одиночной операции:

```php
use Archetype\Mapper\FlushOptions;

$uow->flush(FlushOptions::fastSingleStatement());
```

Как это работает:
- fast-path включается только явно через `FlushOptions::fastSingleStatement()`;
- применяется только если в очереди UoW ровно одна операция (insert/update/delete) и нет orphan-removal;
- применяется только на верхнем уровне транзакции (`tx level = 0`);
- конкретный mapper должен явно подтвердить поддержку через `FastPathWriteGraphMapper`;
- если любое guard-условие не выполнено — UoW автоматически делает обычный `per_flush` путь (с транзакцией и retry).

Итого: это opt-in ускорение без изменения default-семантики `flush()`.

## Optimistic lock

`optimisticLock` применяется на уровне `<update>`:
- XML: `optimisticLock="true"` + `versionProperty="..."`;
- в SQL добавляется проверка версии в `WHERE`;
- при `versionBump="true"` версия инкрементируется на успешном update;
- если `rowCount=0`, выбрасывается ошибка optimistic lock.

## Pessimistic lock

`pessimistic` применяется на уровне `<select>`:
- `lock="update|share"` → `FOR UPDATE` / `FOR SHARE`;
- `lockWait="nowait|skip_locked"` добавляет `NOWAIT` / `SKIP LOCKED`.

Практика:
- использовать только в транзакции;
- `skip_locked` подходит для воркеров/очередей;
- `nowait` подходит для fail-fast сценариев.

## Тестовое покрытие

- Retry policy: `tests/Unit/RetryPolicyTest.php`
- UoW retry (serialization/deadlock): `tests/Unit/UnitOfWorkRetryPolicyTest.php`
- UoW fast-path single-statement: `tests/Unit/UnitOfWorkFlushOptionsTest.php`
- Pessimistic lock e2e: `tests/E2E/DbE2ePessimisticLockTest.php`
- Optimistic lock integration: `tests/Integration/CodegenOptimisticLockTest.php`
