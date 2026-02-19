# Мини‑FAQ: типовые ошибки и настройка

Короткие подсказки по самым частым ошибкам и базовым настройкам.

## Генерация и XML

**`Interface not found: ...` / `Not an interface: ...`**  
Проверь, что интерфейс репозитория существует, в правильном namespace и доступен через autoload (composer dump‑autoload).

**`Interface method has no statement: ...`**  
В интерфейсе есть метод, но в XML нет statement с таким `id`. Добавь statement или убери метод из интерфейса.
Если используешь `--profile`, убедись что есть statement с этим `profile` или fallback без `profile`.

**`Unsupported return type for select/insert/update: ...`**  
Тип в интерфейсе не поддерживается. Сверь с требованиями `xml-spec-v1.md` (returnType/resultType).

**`Unknown resultMap id: ...` / `Duplicate resultMap ...`**  
Проверь, что `resultMap` объявлен и уникален.

**`Duplicate statement id: ...` / `Duplicate statement id: ... (profile ...)` / `Duplicate propertyMap id: ...`**  
Исправь дубликаты `id` в XML. Для `profile` допускается один statement на `id`+`profile`.

**`Invalid profile name: ...`**  
Имя профиля должно быть валидным идентификатором (`[a-zA-Z_][a-zA-Z0-9_]*`).

## Embeddables / Value Objects

**`Unknown embeddableMap: ...`**  
`<embeddable property="..." map="...">` ссылается на несуществующий `embeddableMap`.  
Проверь id карты и что она объявлена в этом же mapper.

**`embeddableMap ... cannot set both nullIfAll and nullIfAny`**  
Нельзя одновременно включать `nullIfAll` и `nullIfAny`. Выбери одно поведение.

**`Constructor property '...' not found in embeddableMap ...`**  
В `<constructor>` указано свойство, которого нет в `<result>` embeddable‑карты.  
Проверь имена свойств и порядок аргументов.

**`Invalid embeddable property ... in resultMap`**  
`property` невалидный (не идентификатор) или конфликтует с уже объявленными полями.

**`Missing required field: ...`**  
В embeddable стоит `required="true"`, но колонка вернула `NULL`.  
Либо сделай поле nullable, либо убери `required`, либо обеспечь данные в запросе.

## Cast / Enum / Strict

**`Enum '...' not found for cast`**  
Проверь, что enum‑класс существует и доступен автолоадом. Формат: `cast="enum:Full\\Enum"`.

**`Enum '...' is not backed; specify cast method`**  
Enum не backed. Укажи метод: `cast="enum:Full\\Enum::fromName"` или используй class‑cast.

**`Strict int/float/string/bool cast failed ...`**  
`strict:` не делает принудительное приведение, а валидирует тип/формат.  
Если данные приходят строкой — используй обычный `int|float|string|bool` или поправь SQL.

**`Invalid batchChunk value` / `batchChunk is only allowed ...`**  
`batchChunk` разрешён только для коллекций с batch‑операциями или batch‑select.  
Проверь `batch="true"` и что отношение — `<collection>`.

**`SQL profile not found` (проявляется как `Interface method has no statement`)**  
Если в `bin/archetype codegen --profile=...` нет statement с таким profile и нет fallback, генерация падает.

## UoW / Identity Map

**`Mapper must implement AttachMergeMapper for attach/merge`**  
Для `attach/merge` маппер должен реализовать `AttachMergeMapper` (сгенерённые это делают).  
Если маппер не сгенерён — добавь интерфейс или не используй attach/merge.

**`Identity map already has a different instance.`**  
В одном UoW нельзя иметь разные объекты с одним id. Используй `merge`, или очисти identity map/UoW.

**`Mapper does not support updateFields for X`**  
Ты передал `markDirty($entity, $fields)`, но у маппера нет partial‑update.  
Добавь `writeMap/write=update` или убери `$fields`.

**`Invalid dirty field name: ...`**  
Поле должно быть валидным идентификатором и известным write‑map. Проверь имя.

**`Invalid relation name` / `Unsupported orphan relation`**  
`removeOrphans` допускает только имена отношений из XML и корректный pattern.

## Select / Result

**`No rows returned for ...`**  
Select ожидал строку, но ничего не нашёл.  
Сделай nullable return type или обрабатывай отсутствие.

**`Null value returned for ...` (scalar)**  
Select вернул NULL, а тип ожидает скаляр.  
Исправь SQL/данные или сделай nullable.

## Generated ID / optimistic lock

**`Generated id was not assigned ...`**  
Для `idStrategy=generated` нужен `selectKey` или `returning`, либо insert должен вернуть id.

**`Optimistic lock failed ...`**  
Версия устарела. Перечитай сущность и повтори обновление.

## Настройка клиентов

**PDO клиенты**  
В `ClientRegistry::registerPdoPg/My` можно указать:
- `statement_cache` (bool) или `statement_cache_size` (int)
- `emulate_prepares` (bool)
- `returning_mode` / `returningMode`: `off|auto|on`
- `strict_capabilities` / `strictCapabilities` (bool)
- `logger` (callable) — см. `docs/reference/sql-logging_RU.md`

По умолчанию cache включен (`statement_cache_size=128`), это рекомендуемый режим для production.

Для MariaDB по `RETURNING` лучше оставить `returning_mode=auto` (или явно `off`, если версия/окружение без поддержки).

## Диагностика

**`bin/archetype diagnostics --strict --json`**  
`--strict` останавливается на первой ошибке, `--json` печатает отчёт для CI.  
Если нет env для БД — SQL‑валидация будет пропущена.

**HTTP клиент**  
Смотри `ClientRegistry::registerHttp`, поддерживает OAuth2 client_credentials.

## Тесты и окружение

**E2E тесты**  
Используют env‑переменные для Postgres/MySQL.  
Смотри `docs/guide/e2e-db-tests_RU.md`.

---

Если нужно — добавлю конкретные примеры с кусками XML.
