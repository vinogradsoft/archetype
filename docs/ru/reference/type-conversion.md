# Типы, касты и конвертеры

Преобразование значений при чтении (`resultMap/embeddableMap`) и записи (`propertyMap`).

## Где применяется преобразование

| Контекст | Атрибуты | Назначение |
|----------|----------|------------|
| `resultMap` / `embeddableMap` field | `cast` или `converter` | Чтение из row в объект |
| `propertyMap` property | `cast` или `converter` | Подготовка значения к bind перед записью |

Правило во всех контекстах: `cast` и `converter` взаимоисключающие.

## Простые cast-ы

```xml
<result property="id" column="id" cast="int"/>
<result property="price" column="price" cast="float"/>
<result property="name" column="name" cast="string"/>
<result property="active" column="active" cast="bool"/>
```

Поддерживаемые базовые типы:
- `int`
- `float`
- `string`
- `bool`

Это обычное PHP-приведение.

## Строгие cast-ы (`strict:*`)

```xml
<result property="id" column="id" cast="strict:int"/>
<result property="score" column="score" cast="strict:float"/>
<result property="active" column="active" cast="strict:bool"/>
<result property="code" column="code" cast="strict:string"/>
```

Поддерживаются:
- `strict:int`
- `strict:float`
- `strict:string`
- `strict:bool`

При неподходящем значении ORM выбрасывает `RuntimeException`. Одни и те же правила действуют при чтении через `resultMap` и при привязке параметров через `propertyMap`.

- `strict:int` принимает целое число, десятичную строку с необязательным минусом или целый `float` в пределах `PHP_INT_MIN…PHP_INT_MAX`. Начальные нули разрешены. Выход за границу диапазона вызывает ошибку.
- `strict:float` отклоняет `NaN`, бесконечность, переполнение и округление ненулевого значения до нуля. Целое число или строка из цифр с необязательным знаком должны точно представляться в `float`. Например, `"9007199254740993"` потеряло бы единицу. Для дробной и экспоненциальной записи действует обычная точность `float`. Если важна точность десятичного значения, используйте строку или конвертер.
- `strict:bool` принимает `bool`, `0/1`, строки `"0"/"1"`, а также `"true"/"false"`.

### Когда применять strict cast

- Хотите “валиться рано”, если данные неожиданного типа пришли из БД (или из свойства при записи).
- Не хотите неявных преобразований PHP, которые могут скрыть проблему (например, `(int)'abc' === 0`).

Важно:

- В `resultMap/embeddableMap` cast/converter вызывается только если колонка не `null`.
- В `propertyMap` cast/converter применяется и к `null` (если свойство вернуло `null`). Если для вас `null` допустим, не используйте strict cast для такого поля или нормализуйте значение до записи.

## Enum cast

```xml
<result property="status" column="status" cast="enum:App\UserStatus"/>
<result property="status" column="status" cast="enum:App\UserStatus::fromDb"/>
```

Форматы:
- `enum:<FQCN>` — для backed enum используется `::from(...)`;
- `enum:<FQCN>::<method>` — кастомный static method.

Если enum не backed и метод не указан, будет runtime error.

## Class cast

```xml
<result property="uuid" column="uuid" cast="class:App\Value\Uuid"/>
<result property="period" column="period" cast="class:App\Period::fromString"/>
```

Форматы:
- `class:<FQCN>` — `new Class($value)`;
- `class:<FQCN>::<method>` — вызов static method.

## Converter-классы

### Для чтения (`resultMap` / `embeddableMap`)

```xml
<result property="metadata" column="metadata_json" converter="App\Converter\JsonConverter"/>
```

Runtime-логика чтения:
- если у converter есть `from()`, используется он;
- иначе, если есть `to()`, используется `to()`;
- иначе исключение.

### Для записи (`propertyMap`)

```xml
<propertyMap id="UserProps" type="App\User">
  <property name="metadata" converter="App\Converter\JsonConverter"/>
</propertyMap>
```

Runtime-логика записи:
- для `propertyMap` вызывается `converter->to($value)`.

## Заметки по безопасности

- Converter это “код на границе данных”. Если в проекте есть чувствительные поля (токены, ключи, PII), лучше централизовать их обработку через `secretConverter` и value objects, чтобы случайно не разнести “сырой секрет” по логам/исключениям.
- Не используйте `textSubstitution` как замену converter: `${...}` вставляет текст в SQL, а converter работает через bind-параметры.
- Следите за double-conversion при апдейтах: `propertyMap` всегда читает значение свойства и прогоняет через `to()`. Если в объекте хранится уже “готовое к БД” значение, converter должен быть идемпотентным или вы должны хранить в объекте доменное представление (а в БД — другое).

## `propertyMap` для записи

`propertyMap` задаёт, как читать значение свойства и как преобразовать его перед bind.

```xml
<propertyMap id="UserProps" type="App\User" access="auto">
  <property name="uuid" converter="App\Converter\UuidToString"/>
  <property name="status" cast="string"/>
</propertyMap>
```

Стратегии доступа свойства:
- `auto`
- `property`
- `getter`
- `method` (требует `method="..."`)
- `reflection`

## Secret-поля (`secret="true"`)

`secret="true"` позволяет централизованно применять converter к чувствительным полям.

```xml
<mapper namespace="App\User" secretConverter="App\Security\SecretStringConverter">
  <resultMap id="UserMap" type="App\User\User">
    <result property="email" column="email" secret="true"/>
  </resultMap>

  <propertyMap id="UserProps" type="App\User\User">
    <property name="email" secret="true"/>
  </propertyMap>
</mapper>
```

Правило:
- если `secret="true"` и field/property-level `converter` не задан,
  используется mapper-level `secretConverter`.
- `secret="true"` требует `secretConverter` на уровне `<mapper>` (иначе parser выбросит ошибку).

## Ограничения и нюансы

1. `cast` и `converter` нельзя указывать вместе.
2. Для `resultMap/embeddableMap` преобразование (`cast/converter`) выполняется только когда значение колонки не `null`.
3. Для `propertyMap` преобразование применяется к прочитанному значению свойства (включая `null`, если так возвращает доступ к свойству).
4. `converter` в parser проверяется на корректность FQCN синтаксиса; наличие класса/методов окончательно проверяется в runtime.

## См. также

- [XML-маппинг (основы)](xml-mapping.md)
- [XML-маппинг (справочник)](xml-mapping-reference.md)
- [Безопасность](security.md)
- [Embeddables](embeddables.md)
- [Главная](../index.md)
