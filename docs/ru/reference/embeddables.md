# Embeddables и Value Objects

`<embeddableMap>` маппит набор колонок в один value object (например `Money`, `Address`).
Используется в `resultMap` и `writeMap`.

## Что такое embeddableMap

`embeddableMap` описывает value object без собственной идентичности.
В БД это несколько колонок, в PHP — одно свойство-объект.

```xml
<embeddableMap id="MoneyMap" type="App\Value\Money">
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

## Контракт embeddableMap

```xml
<embeddableMap id="MoneyMap"
               type="App\Value\Money"
               constructor="explicit"
               nullIfAll="true"
               readAccess="mixed"
               writeAccess="mixed">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" required="true"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

### Атрибуты `embeddableMap`

| Атрибут | Значение |
|---------|----------|
| `id` | обязательный ID map |
| `type` | FQCN value object |
| `constructor` | `auto \| explicit \| none` |
| `nullIfAll` | вернуть `null`, если все поля `NULL` |
| `nullIfAny` | вернуть `null`, если хотя бы одно поле `NULL` |
| `readAccess` | `reflection \| getter \| mixed` |
| `writeAccess` | `reflection \| setter \| mixed` |

### Внутри `embeddableMap`

Поддерживаются только:
- `<constructor>` (опционально);
- `<result .../>` (один или больше).

`<id>`, `<association>`, `<collection>`, `<embeddable>` внутри `embeddableMap` не поддерживаются.

### Поле `<result>` в embeddableMap

| Атрибут | Значение |
|---------|----------|
| `property`, `column` | обязательные |
| `converter` / `cast` | взаимоисключающие |
| `required` | `true` -> ошибка, если после гидрации значение `null` |
| `secret` | `true` требует `mapper secretConverter` |
| `readAccess`, `writeAccess` | field-level override |
| `assign` | alias для `writeAccess` |
| `getter`, `setter` | допустимы только с `readAccess="getter"` / `writeAccess="setter"` |

## Constructor-режимы

`constructor` берётся из `embeddableMap`, а если не задан — наследуется от `mapper`.
Если не задан ни там, ни там, фактически используется режим без вызова конструктора (`none`).

### `none`

- объект создаётся через reflection `newInstanceWithoutConstructor()`;
- поля заполняются через `writeAccess`.

### `auto`

- генератор читает реальный `__construct` класса;
- параметры конструктора должны совпадать по именам с `property` полей embeddable.

### `explicit`

- порядок аргументов задаётся в `<constructor><arg property="..."/></constructor>`;
- parser требует наличие `<constructor>`;
- каждое `arg property` должно ссылаться на существующее поле.

## NULL-политики: nullIfAll/nullIfAny

```xml
<embeddableMap id="MoneyMap" type="App\Value\Money" nullIfAll="true">
  <result property="amount" column="amount"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

- `nullIfAll="true"`: вернёт `null`, если все колонки embeddable равны `NULL`.
- `nullIfAny="true"`: вернёт `null`, если хотя бы одна колонка `NULL`.
- вместе использовать нельзя (`MapperParseException`).

Сначала маппер проверяет наличие всех колонок с учётом префикса. Затем он применяет правило `NULL` к исходным значениям строки. Если правило вернуло `null`, маппер пропускает приведения типов, конвертеры, проверку `required` и создание объекта. Пропущенная в SQL колонка всегда вызывает ошибку.

## Использование в resultMap

```xml
<resultMap id="ProductMap" type="App\Product">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>
```

`columnPrefix` добавляется к колонкам embeddable:
- `amount` -> `price_amount`
- `currency` -> `price_currency`

## Использование в writeMap

Embeddable можно включать в `writeMap`:

```xml
<writeMap id="ProductWrite" type="App\Product">
  <field property="name" column="name" write="both"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_" write="both"/>
</writeMap>
```

Для embeddable в `writeMap` поддерживается `write="insert|update|both|never"`.

При частичном обновлении укажите имена колонок с префиксом.
- `fields.price_amount`
- `fields.price_currency`

Для параметра метода, связанного с `ProductWrite`, генератор читает значение
`#{price_amount}` из `price.amount`, а `#{price_currency}` из `price.currency`.
В сущности достаточно одного свойства `price` типа `?Money`. Если оно равно
`null`, параметры выбранных колонок получают SQL `NULL`. Чтобы очистить цену
целиком, включите в обновление обе колонки.

## Ограничения и подводные камни

- `embeddableMap` не поддерживает вложенные embeddable-карты.
- `constructor="explicit"` без `<constructor>` — ошибка parser.
- `<constructor>` без `constructor="explicit"` — ошибка parser.
- Нельзя смешивать `converter` и `cast` в одном поле.
- Для `auto/explicit` генератор использует reflection класса `type`; невалидный/несовместимый конструктор даст ошибку генерации.

## Рабочий пример

```xml
<embeddableMap id="MoneyMap" type="App\Value\Money"
               constructor="explicit" nullIfAll="true">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" required="true"/>
  <result property="currency" column="currency"/>
</embeddableMap>

<resultMap id="ProductMap" type="App\Product" update="updateProduct">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>

<writeMap id="ProductWrite" type="App\Product">
  <field property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</writeMap>

<update id="updateProduct" writeMap="ProductWrite">
  UPDATE products
  <set>
    <if test="fields.name">name = #{name},</if>
    <if test="fields.price_amount">price_amount = #{price_amount},</if>
    <if test="fields.price_currency">price_currency = #{price_currency},</if>
  </set>
  WHERE id = #{id}
</update>
```

## См. также

- [XML mapping reference](xml-mapping-reference.md#embeddablemap)
- [ResultMap и гидрация](result-mapping.md)
- [Type conversion](type-conversion.md)
- [Частичные обновления](../cookbook/partial-updates.md)
- [Главная](../index.md)
