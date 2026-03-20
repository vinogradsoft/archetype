# 🔄 Кастомные конвертеры

Практические рецепты для `converter`/`cast`: UUID, DateTime, Money/Decimal, JSON и безопасная политика `secret`.

**Задача:** контролировать преобразование типов (row <-> объект) и валидировать значения на границе БД.

**Минимальный рецепт:** `cast` для простых случаев, `converter` для бизнес-логики/форматов, `secret="true"` для чувствительных полей.

**Границы:** `cast` и `converter` взаимоисключающие; ошибки strict-cast и converter попадают в исключения (не кладите туда чувствительные значения).

### Пример из жизни

Сценарий: в платёжном сервисе суммы хранятся в базе как `integer` (центы), а в PHP-коде используется value object `Money`.

- Без конвертера вы вручную делаете `new Money($row['amount'])` после каждого SELECT и `$money->toCents()` перед каждым INSERT/UPDATE. Это разбросано по десяткам мест, и однажды кто-то забывает конвертацию — в базу уезжают доллары вместо центов.
- С конвертером вы описываете преобразование один раз (`from()` / `to()`), а дальше маппер работает автоматически:

```xml
<result property="amount" column="amount" converter="App\Converter\CentsToMoneyConverter"/>
```

```php
$order = $repo->getOrder(42);
$order->amount; // Money(1500, 'USD') — уже объект, не int
```

Итого: граница «БД ↔ домен» описана в одном месте. Любой разработчик в команде получает корректный тип без ручной конвертации.

---

## 📋 Содержание

1. [Что выбрать: cast или converter](#-что-выбрать-cast-или-converter)
2. [Базовый шаблон конвертера](#-базовый-шаблон-конвертера)
3. [UUID: чтение и запись](#-uuid-чтение-и-запись)
4. [DateTimeImmutable: строка/Unix timestamp](#-datetimeimmutable-строкаunix-timestamp)
5. [Money / Decimal: одна колонка и embeddable](#-money--decimal-одна-колонка-и-embeddable)
6. [JSON: массив и value object](#-json-массив-и-value-object)
7. [Secret-поля через mapper policy](#-secret-поля-через-mapper-policy)
8. [Нюансы runtime](#-нюансы-runtime)

---

## 🎯 Что выбрать: cast или converter

Короткое правило:

- `cast` используйте, когда хватает стандартного преобразования (`int/float/string/bool`, `strict:*`, `enum:*`, `class:*`).
- `converter` используйте, когда нужна бизнес-логика (валидация, fallback, сериализация/десериализация, формат даты и т.д.).

`cast` и `converter` взаимоисключающие в одном field/property.

---

## 🧩 Базовый шаблон конвертера

```php
namespace App\Converter;

final class ValueConverter
{
    // Чтение из БД: row value -> значение в объекте
    public function from(mixed $value): mixed
    {
        return $value;
    }

    // Запись в БД: значение объекта -> bind value
    public function to(mixed $value): mixed
    {
        return $value;
    }
}
```

Как это вызывается:

- `resultMap`/`embeddableMap`: `ResultMapHelper` использует `from()`, если его нет, пытается `to()`.
- `propertyMap`: `PropertyAccessHelper` вызывает `to()`.

---

## 🔑 UUID: чтение и запись

### Конвертер

```php
namespace App\Converter;

final class UuidConverter
{
    public function from(mixed $value): \App\ValueObject\Uuid
    {
        return new \App\ValueObject\Uuid((string) $value);
    }

    public function to(mixed $value): mixed
    {
        return (string) $value;
    }
}
```

### XML

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id" cast="int"/>
  <result property="uuid" column="uuid" converter="App\Converter\UuidConverter"/>
</resultMap>

<propertyMap id="UserProps" type="App\User\User" access="reflection">
  <property name="uuid" converter="App\Converter\UuidConverter"/>
</propertyMap>

<writeMap id="UserWrite" type="App\User\User" propertyMap="UserProps">
  <field property="id" column="id" write="never"/>
  <field property="uuid" column="uuid" write="both"/>
</writeMap>

<update id="updateUserUuid" writeMap="UserWrite" writeParam="user">
  UPDATE users SET uuid = #{user.uuid} WHERE id = #{user.id}
</update>
```

### Когда хватит `cast`

Если нужен только read-path, можно обойтись `class:`:

```xml
<result property="uuid" column="uuid" cast="class:App\ValueObject\Uuid"/>
```

---

## 📅 DateTimeImmutable: строка/Unix timestamp

```php
namespace App\Converter;

final class DateTimeDbConverter
{
    public function from(mixed $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $value);
    }

    public function to(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        return $value;
    }
}
```

Unix timestamp вариант:

```php
final class DateTimeUnixConverter
{
    public function from(mixed $value): \DateTimeImmutable
    {
        return (new \DateTimeImmutable())->setTimestamp((int) $value);
    }

    public function to(mixed $value): mixed
    {
        return $value instanceof \DateTimeInterface ? $value->getTimestamp() : $value;
    }
}
```

```xml
<result property="createdAt" column="created_at"
        converter="App\Converter\DateTimeDbConverter"/>

<propertyMap id="UserProps" type="App\User\User">
  <property name="createdAt" converter="App\Converter\DateTimeDbConverter"/>
</propertyMap>
```

---

## 💰 Money / Decimal: одна колонка и embeddable

### Вариант A: одна колонка (конвертер)

```php
namespace App\Converter;

final class CentsConverter
{
    public function from(mixed $value): int
    {
        return (int) $value;
    }

    public function to(mixed $value): mixed
    {
        return (int) $value;
    }
}
```

```xml
<result property="priceCents" column="price_cents"
        converter="App\Converter\CentsConverter"/>
```

### Вариант B: `embeddableMap` для amount/currency (рекомендуется)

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

<resultMap id="ProductMap" type="App\Product\Product">
  <id property="id" column="id" cast="int"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>
```

---

## 📦 JSON: массив и value object

```php
namespace App\Converter;

final class JsonConverter
{
    public function from(mixed $value): array
    {
        return json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);
    }

    public function to(mixed $value): mixed
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
```

```xml
<result property="meta" column="meta_json" converter="App\Converter\JsonConverter"/>

<propertyMap id="UserProps" type="App\User\User">
  <property name="meta" converter="App\Converter\JsonConverter"/>
</propertyMap>
```

Если нужен enum fallback из БД, используйте `cast="enum:FQCN::method"`:

```xml
<result property="status" column="status" cast="enum:App\UserStatus::fromDb"/>
```

---

## 🔐 Secret-поля через mapper policy

`secret="true"` подставляет mapper-level `secretConverter`, если field/property-level `converter` не задан.

```xml
<mapper namespace="App\User"
        secretConverter="App\Security\SecretStringConverter">

  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="token" column="token" secret="true"/>
  </resultMap>

  <propertyMap id="UserProps" type="App\User\User" access="reflection">
    <property name="token" secret="true"/>
  </propertyMap>
</mapper>
```

Если `secret="true"` и `secretConverter` не задан, parser выбросит ошибку.

---

## ⚠️ Нюансы runtime

1. Для `resultMap`/`embeddableMap` преобразование (`converter`/`cast`) выполняется только когда значение колонки не `null`.
2. Для `propertyMap` преобразование вызывается всегда на прочитанном значении свойства, включая `null`.
3. Для `propertyMap` конвертер должен иметь рабочий `to()`; именно он вызывается при bind.
4. Для `resultMap` конвертер без `from()` допустим только если есть `to()` (fallback путь).
5. FQCN валидируется на этапе parser, но существование класса и методы окончательно проверяются в runtime.

---

## 🛡️ Заметки по безопасности

Конвертеры работают на границе «БД ↔ приложение» — это чувствительная зона.

**Почему это важно:**

- **Secret-поля.** `secret="true"` гарантирует, что значение пройдёт через `secretConverter` при чтении и записи. Без `secretConverter` parser не пропустит маппер — это fail-safe. Используйте это для токенов, API-ключей, персональных данных, которые должны храниться зашифрованными.
- **Утечка в исключениях.** Ошибки `strict:*` cast и converter попадают в исключения. Не кладите чувствительные значения (пароли, токены) в сообщения ошибок конвертера. Пишите `"Invalid value for field X"`, а не `"Cannot convert 'sk-live-abc123...'`.
- **Конвертер без валидации.** Если `from()` принимает произвольную строку и создаёт объект без проверки формата, это может привести к некорректному состоянию. Валидируйте входные данные в конвертере, особенно для UUID, email, денежных сумм.

**Safe defaults:**

- Для шифрования используйте `secretConverter` на уровне маппера, а не field-level конвертер в каждом поле.
- Для `JSON` конвертера всегда передавайте `JSON_THROW_ON_ERROR` — тихий `null` при невалидном JSON опаснее исключения.

---

## 🔗 См. также

- [Типы, касты и конвертеры](../reference/type-conversion.md)
- [Embeddables](../reference/embeddables.md)
- [XML-маппинг (полная спецификация)](../reference/xml-mapping-reference.md)
- [Главная](../index.md)
