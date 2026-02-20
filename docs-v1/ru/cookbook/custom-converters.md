# 🔄 Кастомные конвертеры

Рецепты конвертеров для UUID, Money, DateTime, JSON и других типов.

---

## 📋 Содержание

1. [Как работают конвертеры](#-как-работают-конвертеры)
2. [UUID](#-uuid)
3. [DateTime](#-datetime)
4. [Money / Decimal](#-money--decimal)
5. [JSON](#-json)
6. [Enum с fallback](#-enum-с-fallback)

---

## 🎯 Как работают конвертеры

Конвертер — это класс с методом `from()` (чтение из БД) и/или `to()` (запись в БД):

```php
class MyConverter
{
    // Чтение: значение из БД → значение для сущности
    public function from(mixed $value): mixed
    {
        return transform($value);
    }

    // Запись: значение сущности → значение для БД (в propertyMap)
    public function to(mixed $value): mixed
    {
        return reverseTransform($value);
    }
}
```

### В resultMap (чтение)

```xml
<result property="uuid" column="uuid" converter="App\Converter\UuidFromString"/>
```

Вызывается `from()` при SELECT. Если `from()` отсутствует, используется `to()`.

### В propertyMap (запись)

```xml
<propertyMap id="UserProps" type="App\User\User">
  <property name="uuid" converter="App\Converter\UuidToString"/>
</propertyMap>
```

Вызывается `to()` при INSERT/UPDATE.

> ⚠️ Конвертеры не вызываются для `NULL` значений.

---

## 🔑 UUID

### Конвертер: строка → объект UUID

```php
namespace App\Converter;

final class UuidFromString
{
    public function from(mixed $value): \App\ValueObject\Uuid
    {
        return new \App\ValueObject\Uuid((string) $value);
    }
}
```

### Конвертер: объект UUID → строка

```php
namespace App\Converter;

final class UuidToString
{
    public function to(mixed $value): string
    {
        return (string) $value;
    }
}
```

### XML

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="uuid" column="uuid" converter="App\Converter\UuidFromString"/>
</resultMap>

<propertyMap id="UserProps" type="App\User\User">
  <property name="uuid" converter="App\Converter\UuidToString"/>
</propertyMap>
```

### Альтернатива: cast

Если UUID-класс принимает строку в конструкторе, можно обойтись без конвертера:

```xml
<result property="uuid" column="uuid" cast="class:App\ValueObject\Uuid"/>
```

---

## 📅 DateTime

### DateTimeImmutable из строки

```php
namespace App\Converter;

final class DateTimeFromString
{
    public function from(mixed $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value);
    }
}
```

### DateTimeImmutable → строка для БД

```php
namespace App\Converter;

final class DateTimeToString
{
    public function to(mixed $value): string
    {
        return $value->format('Y-m-d H:i:s');
    }
}
```

### Unix timestamp

```php
namespace App\Converter;

final class DateTimeFromUnix
{
    public function from(mixed $value): \DateTimeImmutable
    {
        return (new \DateTimeImmutable())->setTimestamp((int) $value);
    }
}

final class DateTimeToUnix
{
    public function to(mixed $value): int
    {
        return $value->getTimestamp();
    }
}
```

### XML

```xml
<result property="createdAt" column="created_at"
        converter="App\Converter\DateTimeFromString"/>
<result property="updatedAt" column="updated_at"
        converter="App\Converter\DateTimeFromUnix"/>
```

---

## 💰 Money / Decimal

### Через embeddableMap (рекомендуется)

```php
namespace App\ValueObject;

final class Money
{
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {}
}
```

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

<resultMap id="ProductMap" type="App\Product">
  <id property="id" column="id"/>
  <result property="title" column="title"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>
```

SQL: `price_amount`, `price_currency`.

### Через конвертер (одна колонка)

```php
namespace App\Converter;

final class CentsToDecimal
{
    public function from(mixed $value): float
    {
        return (int) $value / 100.0;
    }

    public function to(mixed $value): int
    {
        return (int) round($value * 100);
    }
}
```

```xml
<result property="price" column="price_cents"
        converter="App\Converter\CentsToDecimal"/>
```

---

## 📦 JSON

### JSON-строка → массив

```php
namespace App\Converter;

final class JsonToArray
{
    public function from(mixed $value): array
    {
        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    public function to(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
```

### JSON → объект

```php
namespace App\Converter;

final class JsonToSettings
{
    public function from(mixed $value): \App\Settings
    {
        $data = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        return new \App\Settings(
            theme: $data['theme'] ?? 'light',
            locale: $data['locale'] ?? 'en',
        );
    }

    public function to(mixed $value): string
    {
        return json_encode([
            'theme' => $value->theme,
            'locale' => $value->locale,
        ], JSON_THROW_ON_ERROR);
    }
}
```

### XML

```xml
<result property="metadata" column="metadata_json"
        converter="App\Converter\JsonToArray"/>
<result property="settings" column="settings_json"
        converter="App\Converter\JsonToSettings"/>
```

---

## 🏷️ Enum с fallback

### Стандартный cast

```xml
<result property="status" column="status" cast="enum:App\UserStatus"/>
```

Вызывает `App\UserStatus::from($value)` — бросает исключение при неизвестном значении.

### Через статический метод (с fallback)

```php
namespace App;

enum UserStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Unknown = 'unknown';

    public static function fromDb(string $value): self
    {
        return self::tryFrom($value) ?? self::Unknown;
    }
}
```

```xml
<result property="status" column="status" cast="enum:App\UserStatus::fromDb"/>
```

---

## 🔗 См. также

- [XML-маппинг (основы)](../reference/xml-mapping.md) — cast и converter
- [Embeddables](../reference/embeddables.md) — value objects
- [XML-маппинг (полная спецификация)](../reference/xml-mapping-reference.md) — propertyMap
- [Главная](../index.md) — навигация
