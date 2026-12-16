# ResultMap и гидрация

`resultMap` описывает, как SQL-строка превращается в объект: поля, доступ к свойствам, конструктор и преобразования.

## Базовая структура

```xml
<resultMap id="UserMap" type="App\User\User"
           idStrategy="generated"
           persistMissingId="insert"
           constructor="explicit"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <constructor>
    <arg property="email"/>
  </constructor>

  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="status" column="status" cast="enum:App\User\UserStatus"/>
  <result property="secretEmail" column="secret_email" secret="true"/>
</resultMap>
```

## Атрибуты resultMap

| Атрибут | Обязательный | Значения | Примечание |
|---------|:---:|----------|------------|
| `id` | Да | identifier | Уникальный ID карты |
| `type` | Да | FQCN | Класс сущности |
| `idStrategy` | | `assigned` / `generated` | По умолчанию `assigned` |
| `persistMissingId` | | `error` / `insert` | Только с `idStrategy="generated"` |
| `insert` | | statement id (или CSV) | DML-цепочка INSERT |
| `update` | | statement id (или CSV) | DML-цепочка UPDATE |
| `delete` | | statement id (или CSV) | DML-цепочка DELETE |
| `constructor` | | `auto` / `explicit` / `none` | По умолчанию берётся с mapper-level; если не задано, используется путь без вызова конструктора |
| `readAccess` | | `reflection` / `getter` / `mixed` | Чтение свойств (bind/runtime) |
| `writeAccess` | | `reflection` / `setter` / `mixed` | Запись при гидрации |
| `assign` | | `reflection` / `setter` | Алиас для `writeAccess` |

## Атрибуты id/result

| Атрибут | Обязательный | Примечание |
|---------|:---:|------------|
| `property` | Да | Имя свойства сущности |
| `column` | Да | Колонка SQL-результата |
| `cast` | | Встроенный cast |
| `converter` | | FQCN converter-класса |
| `secret` | | `true/false`; при `true` используется field converter или mapper `secretConverter` |
| `readAccess` | | `reflection` / `getter` / `mixed` |
| `writeAccess` | | `reflection` / `setter` / `mixed` |
| `assign` | | Алиас для `writeAccess` (`reflection`/`setter`) |
| `getter` | | Только при `readAccess="getter"` |
| `setter` | | Только при `writeAccess="setter"` |

## idStrategy и persistMissingId

### `idStrategy`

- `assigned` - ID ожидается от приложения.
- `generated` - ID генерируется БД.

Для `generated` parser требует **ровно один** `<id>`.

### `persistMissingId`

- `error` (по умолчанию) - при `persist()` без ID будет ошибка.
- `insert` - при `persist()` без ID UoW может выполнить insert-путь (если задан `insert` statement).

Ограничения parser:
- `persistMissingId` разрешён только с `idStrategy="generated"`;
- `persistMissingId="insert"` требует `insert="..."` у `resultMap`.

## constructor (auto/explicit/none)

| Режим | Поведение |
|------|-----------|
| `auto` | Параметры `__construct` матчатся по именам `property` из `<id>/<result>/<embeddable>` |
| `explicit` | Аргументы задаются явно через `<constructor><arg property="..."/></constructor>` |
| `none` | Объект создаётся через `newInstanceWithoutConstructor()` |

Если `constructor` не задан ни в `resultMap`, ни в `mapper`, применяется runtime-путь `none`.

Важные проверки:
- `explicit` требует блок `<constructor>`;
- `<arg property="...">` должен ссылаться на существующее поле/embeddable;
- при `auto/explicit` класс должен существовать и иметь public constructor.

## readAccess/writeAccess/assign

Приоритет: field-level > resultMap-level > mapper-level.

### Значения

- `readAccess`: `reflection`, `getter`, `mixed`
- `writeAccess`: `reflection`, `setter`, `mixed`
- `assign`: алиас `writeAccess` (только `reflection|setter`)

### Getter/Setter имена

- по умолчанию getter: `get{Property}()`;
- по умолчанию setter: `set{Property}()`;
- нестандартные имена задаются `getter="..."` / `setter="..."`.

### Чтение ключей и снимков

Для извлечения идентификаторов, снимков и значений графа записи генератор
выбирает способ чтения при сборке маппера. Явный `readAccess="getter"`
вызывает геттер, а `readAccess="reflection"` использует `MapperHelper::readKey`.

При `mixed` или без явного режима генератор читает известное публичное
свойство экземпляра напрямую через `($entity->name ?? null)`. Для
неинициализированного свойства результатом будет `null`. Для непубличных
свойств, свойств с хуками, классов с `__get` или `__isset` и элементов
пакета без известного типа сохраняется чтение через `MapperHelper::readKey`.

При привязке параметров SQL генератор также может подобрать публичный
`getName()` или `isActive()` по соглашению. Если снимок и SQL должны читать
одно и то же вычисленное значение, укажите `readAccess="getter"` явно.

## cast, converter, secret

### Cast

Поддерживаются:
- `int`, `float`, `string`, `bool`
- `strict:int`, `strict:float`, `strict:string`, `strict:bool`
- `enum:FQCN`, `enum:FQCN::method`
- `class:FQCN`, `class:FQCN::method`

### Converter

`ResultMapHelper::convertValue(...)`:
- если у converter есть `from()` - вызывается `from()`;
- иначе, если есть `to()` - вызывается `to()`;
- иначе `RuntimeException`.

Экземпляры converter-классов кешируются в runtime.

### `secret="true"`

Если на поле указан `secret="true"`:
- при наличии field-level `converter` используется он;
- иначе используется mapper-level `secretConverter`;
- если `secretConverter` не задан - ошибка parser.

### Общие правила

- `cast` и `converter` взаимоисключающие.
- Для `resultMap` преобразование выполняется только когда значение колонки не `null`.
- Преобразование при записи в bind-параметры описывается через `propertyMap` (см. [Типы, касты и конвертеры](type-conversion.md)).

## Что валидируется в parser

Основные ошибки, которые ловятся на parse-этапе:
- дубли `property` или `column` в одном `resultMap`;
- некорректные идентификаторы/вложенные property path в field;
- конфликт `assign` и `writeAccess`;
- `getter` без `readAccess="getter"`;
- `setter` без `writeAccess="setter"`;
- unsupported значения `cast/access/constructor/idStrategy/persistMissingId`.

## См. также

- [XML-маппинг (основы)](xml-mapping.md)
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [Типы, касты и конвертеры](type-conversion.md)
- [Embeddables](embeddables.md)
- [Главная](../index.md)
