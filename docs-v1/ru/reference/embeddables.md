# 🧩 Embeddables и Value Objects

Маппинг Value Objects (Money, Address и т.п.) через `<embeddableMap>`: несколько колонок → один объект.

---

## 📋 Содержание

1. [Зачем нужны Embeddables](#-зачем-нужны-embeddables)
2. [embeddableMap](#-embeddablemap)
3. [Использование в resultMap](#-использование-в-resultmap)
4. [columnPrefix](#-columnprefix)
5. [NULL-обработка](#-null-обработка)
6. [Constructor](#-constructor)
7. [Embeddable в writeMap](#-embeddable-в-writemap)
8. [Вложенные Embeddables](#-вложенные-embeddables)
9. [Полный пример](#-полный-пример)

---

## 🎯 Зачем нужны Embeddables

Value Object — объект без собственной идентичности, определяемый своими полями (Money, Address, Coordinates). В БД такой объект хранится как **несколько колонок** в таблице сущности.

Без Embeddable:
```php
class Product
{
    public int $id;
    public string $name;
    public int $priceAmount;      // Разрозненные поля
    public string $priceCurrency;  // вместо объекта
}
```

С Embeddable:
```php
class Product
{
    public int $id;
    public string $name;
    public Money $price;  // Value Object
}
```

---

## 📐 embeddableMap

Описывает маппинг Value Object:

```xml
<embeddableMap id="MoneyMap" type="App\ValueObject\Money">
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

### Атрибуты

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `id` | ✅ | Уникальное имя (ссылка из resultMap) |
| `type` | ✅ | FQCN класса Value Object |
| `constructor` | | Режим создания: `auto` (по умолчанию) или `explicit` |
| `nullIfAll` | | `true` → вернуть `null` если **все** колонки `NULL` |
| `nullIfAny` | | `true` → вернуть `null` если **хотя бы одна** колонка `NULL` |
| `readAccess` | | Стратегия чтения свойств (`property`, `getter`, `reflection`) |
| `writeAccess` | | Стратегия записи свойств (`property`, `setter`, `reflection`) |

### Дочерние элементы

Такие же как в `<resultMap>`:

| Элемент | Описание |
|---------|----------|
| `<result>` | Маппинг свойства на колонку |
| `<constructor>` | Аргументы конструктора (при `constructor="explicit"`) |

### result в embeddableMap

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `property` | ✅ | Свойство Value Object |
| `column` | ✅ | Имя колонки (без prefix) |
| `cast` | | Приведение типа (`int`, `float`, `bool`, `string`, `enum:...`) |
| `converter` | | FQCN конвертера |
| `required` | | `true` → обязательное поле |

> ⚠️ Нельзя указать `converter` и `cast` одновременно.

---

## 📎 Использование в resultMap

Ссылка на embeddableMap через элемент `<embeddable>`:

```xml
<resultMap id="ProductMap" type="App\Product">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>
```

### Атрибуты `<embeddable>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `property` | ✅ | Свойство сущности |
| `map` | ✅ | ID `<embeddableMap>` |
| `columnPrefix` | | Префикс для колонок (например `price_`) |

При `columnPrefix="price_"` и колонке `amount` в embeddableMap → итоговое имя колонки: `price_amount`.

---

## 🏷️ columnPrefix

Позволяет использовать один embeddableMap для нескольких свойств:

```xml
<embeddableMap id="MoneyMap" type="App\ValueObject\Money">
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>

<resultMap id="OrderMap" type="App\Order">
  <id property="id" column="id"/>
  <embeddable property="subtotal" map="MoneyMap" columnPrefix="subtotal_"/>
  <embeddable property="tax" map="MoneyMap" columnPrefix="tax_"/>
  <embeddable property="total" map="MoneyMap" columnPrefix="total_"/>
</resultMap>
```

SQL:
```sql
SELECT id,
       subtotal_amount, subtotal_currency,
       tax_amount, tax_currency,
       total_amount, total_currency
FROM orders
WHERE id = #{id}
```

---

## 🔄 NULL-обработка

### nullIfAll (рекомендуется)

Если **все** колонки embeddable равны `NULL`, свойство получает `null` вместо объекта:

```xml
<embeddableMap id="MoneyMap" type="App\ValueObject\Money"
               nullIfAll="true">
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

```php
// Если price_amount = NULL И price_currency = NULL
$product->price; // null

// Если price_amount = 100, price_currency = NULL
$product->price; // Money(amount: 100, currency: null)
```

### nullIfAny

Если **хотя бы одна** колонка равна `NULL`:

```xml
<embeddableMap id="AddressMap" type="App\ValueObject\Address"
               nullIfAny="true">
  <result property="city" column="city"/>
  <result property="street" column="street"/>
  <result property="zip" column="zip"/>
</embeddableMap>
```

```php
// Если city = 'Moscow', street = NULL, zip = '101000'
$user->address; // null (одна колонка NULL)
```

### Ограничение

Нельзя указать `nullIfAll` и `nullIfAny` одновременно — это ошибка парсера.

---

## 🏗️ Constructor

### auto (по умолчанию)

Объект создаётся без конструктора, свойства заполняются напрямую:

```xml
<embeddableMap id="MoneyMap" type="App\ValueObject\Money">
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

### explicit

Объект создаётся через конструктор. Порядок аргументов определяется элементом `<constructor>`:

```xml
<embeddableMap id="MoneyMap" type="App\ValueObject\Money"
               constructor="explicit" nullIfAll="true">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

Для readonly-объектов `constructor="explicit"` обязателен:

```php
final class Money
{
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {}
}
```

### Правила

- `constructor="explicit"` требует элемент `<constructor>`
- Каждый `<arg property="...">` должен соответствовать полю в `<result>`
- Без `constructor="explicit"` элемент `<constructor>` запрещён

---

## ✏️ Embeddable в writeMap

Для записи embeddable в `<writeMap>`:

```xml
<writeMap id="ProductWrite" type="App\Product">
  <field property="id" column="id" write="insert"/>
  <field property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</writeMap>
```

При partial-update поля embeddable раскрываются с учётом columnPrefix:

```xml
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

> 💡 В `fields.*` и `#{...}` используется итоговое имя: `columnPrefix` + `column`.

---

## 🪆 Вложенные Embeddables

Embeddable может содержать другой embeddable через `columnPrefix`:

```xml
<embeddableMap id="CoordinatesMap" type="App\ValueObject\Coordinates">
  <result property="lat" column="lat" cast="float"/>
  <result property="lng" column="lng" cast="float"/>
</embeddableMap>

<embeddableMap id="AddressMap" type="App\ValueObject\Address">
  <result property="city" column="city"/>
  <result property="street" column="street"/>
  <embeddable property="coords" map="CoordinatesMap" columnPrefix="coords_"/>
</embeddableMap>

<resultMap id="OfficeMap" type="App\Office">
  <id property="id" column="id"/>
  <embeddable property="address" map="AddressMap" columnPrefix="addr_"/>
</resultMap>
```

Итоговые колонки: `addr_city`, `addr_street`, `addr_coords_lat`, `addr_coords_lng`.

---

## 🎯 Полный пример

### Сущность и Value Object

```php
final class Money
{
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {}
}

class Product
{
    public int $id;
    public string $name;
    public ?Money $price = null;
}
```

### Таблица

```sql
CREATE TABLE products (
    id             SERIAL PRIMARY KEY,
    name           VARCHAR(100) NOT NULL,
    price_amount   INT,
    price_currency VARCHAR(3)
);
```

### XML

```xml
<embeddableMap id="MoneyMap" type="App\ValueObject\Money"
               constructor="explicit" nullIfAll="true">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>

<resultMap id="ProductMap" type="App\Product" update="updateProduct">
  <id property="id" column="id"/>
  <result property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>

<writeMap id="ProductWrite" type="App\Product">
  <field property="id" column="id" write="insert"/>
  <field property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</writeMap>

<select id="getProduct" resultMap="ProductMap">
  SELECT id, name, price_amount, price_currency
  FROM products
  WHERE id = #{id}
</select>

<insert id="insertProduct">
  INSERT INTO products (name, price_amount, price_currency)
  VALUES (#{name}, #{price_amount}, #{price_currency})
</insert>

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

### Использование

```php
$product = $mapper->getProduct(1);
echo $product->price->amount;   // 1500
echo $product->price->currency; // USD

// Если price_amount и price_currency оба NULL:
echo $product->price; // null (благодаря nullIfAll)
```

---

## 🔗 См. также

- [XML-маппинг (основы)](xml-mapping.md) — resultMap, cast, converter
- [Частичные обновления](../cookbook/partial-updates.md) — writeMap и partial-update
- [Кастомные конвертеры](../cookbook/custom-converters.md) — конвертеры для value objects
- [Главная](../index.md) — навигация
