# 🔄 Типы, касты и конвертеры

Приведение типов при чтении и записи: простые касты, строгие касты, enum, class, кастомные конвертеры, propertyMap.

---

## 📋 Содержание

1. [Обзор](#-обзор)
2. [Простые касты](#-простые-касты)
3. [Строгие касты (strict)](#-строгие-касты-strict)
4. [Enum касты](#-enum-касты)
5. [Class касты](#-class-касты)
6. [Кастомные конвертеры](#-кастомные-конвертеры)
7. [propertyMap (запись)](#-propertymap-запись)
8. [Сводная таблица](#-сводная-таблица)

---

## 🎯 Обзор

Archetype обрабатывает типы на двух этапах:

| Этап | Механизм | Где описывается |
|------|----------|----------------|
| **Чтение** (SELECT) | `cast` или `converter` в `<result>` / `<id>` | `<resultMap>` или `<embeddableMap>` |
| **Запись** (INSERT/UPDATE) | `converter` или `cast` в `<property>` | `<propertyMap>` |

Правило: `cast` и `converter` **взаимоисключающие** — нельзя указать оба.

---

## 📐 Простые касты

Стандартное приведение PHP через `(type)`:

```xml
<result property="id" column="id" cast="int"/>
<result property="price" column="price" cast="float"/>
<result property="name" column="name" cast="string"/>
<result property="active" column="active" cast="bool"/>
```

| cast | PHP-аналог | Пример |
|------|-----------|--------|
| `int` | `(int)` | `"42"` → `42` |
| `float` | `(float)` | `"3.14"` → `3.14` |
| `string` | `(string)` | `42` → `"42"` |
| `bool` | `(bool)` | `1` → `true`, `0` → `false` |

> 💡 Без `cast` значение из PDO приходит как `string` (для большинства драйверов).

---

## 🔒 Строгие касты (strict)

Строгое приведение с проверкой типа. Бросает исключение если значение не соответствует ожиданиям:

```xml
<result property="id" column="id" cast="strict:int"/>
<result property="score" column="score" cast="strict:float"/>
<result property="active" column="active" cast="strict:bool"/>
<result property="code" column="code" cast="strict:string"/>
```

| cast | Допустимые входные типы |
|------|------------------------|
| `strict:int` | `int`, числовая строка |
| `strict:float` | `int`, `float`, числовая строка |
| `strict:string` | `string` |
| `strict:bool` | `bool`, `0`, `1`, `"0"`, `"1"` |

### Когда использовать strict

- Когда `NULL` или нечисловые значения должны приводить к ошибке
- В strict-mode разработке для раннего обнаружения проблем с данными
- Когда неявное приведение `(int)"abc"` → `0` нежелательно

---

## 🏷️ Enum касты

### Стандартный (через Backed Enum)

```xml
<result property="status" column="status" cast="enum:App\UserStatus"/>
```

Вызывает `App\UserStatus::from($value)`. Бросает `ValueError` при неизвестном значении.

### С кастомным методом

```xml
<result property="status" column="status" cast="enum:App\UserStatus::fromDb"/>
```

Вызывает `App\UserStatus::fromDb($value)` — можно реализовать fallback:

```php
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

### Формат

```
enum:<FQCN>
enum:<FQCN>::<staticMethod>
```

---

## 🏗️ Class касты

Создание объекта через конструктор или статический метод:

### Через конструктор

```xml
<result property="uuid" column="uuid" cast="class:App\ValueObject\Uuid"/>
```

Вызывает `new App\ValueObject\Uuid($value)`.

### Через статический метод

```xml
<result property="period" column="period" cast="class:App\Period::fromString"/>
```

Вызывает `App\Period::fromString($value)`.

### Формат

```
class:<FQCN>
class:<FQCN>::<staticMethod>
```

### Пример: UUID

```php
final class Uuid
{
    public function __construct(
        public readonly string $value
    ) {}

    public function __toString(): string
    {
        return $this->value;
    }
}
```

```xml
<result property="uuid" column="uuid" cast="class:App\ValueObject\Uuid"/>
```

---

## 🔧 Кастомные конвертеры

Для сложной логики преобразования — полноценный класс с методами `from()` и/или `to()`:

### Конвертер для чтения (resultMap)

```php
final class JsonToArray
{
    public function from(mixed $value): array
    {
        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }
}
```

```xml
<result property="metadata" column="metadata_json"
        converter="App\Converter\JsonToArray"/>
```

### Конвертер для записи (propertyMap)

```php
final class ArrayToJson
{
    public function to(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
```

```xml
<propertyMap id="UserProps" type="App\User">
  <property name="metadata" converter="App\Converter\ArrayToJson"/>
</propertyMap>
```

### Двунаправленный конвертер

Можно объединить `from()` и `to()` в одном классе:

```php
final class JsonConverter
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

> ⚠️ Конвертеры **не вызываются** для `NULL` значений.

---

## ✏️ propertyMap (запись)

`<propertyMap>` определяет как свойства сущности преобразуются **перед записью** в БД (INSERT/UPDATE):

```xml
<propertyMap id="UserProps" type="App\User" access="auto">
  <property name="uuid" converter="App\Converter\UuidToString"/>
  <property name="settings" converter="App\Converter\SettingsToJson"/>
  <property name="status" cast="string"/>
</propertyMap>
```

### Атрибуты `<propertyMap>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `id` | ✅ | Уникальное имя |
| `type` | ✅ | FQCN класса сущности |
| `access` | | Стратегия доступа по умолчанию |

### Атрибуты `<property>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `name` | ✅ | Имя свойства сущности |
| `access` | | Стратегия доступа для этого свойства |
| `method` | | Имя метода (при `access="method"`) |
| `converter` | | FQCN конвертера (метод `to()`) |
| `cast` | | Приведение типа |

### Стратегии доступа (access)

| Значение | Описание |
|----------|----------|
| `auto` | Автоматический выбор (по умолчанию) |
| `property` | Прямой доступ к public-свойству |
| `getter` | Через getter: `getName()` |
| `method` | Через указанный метод |
| `reflection` | Через Reflection (для private-свойств) |

### Связь с insert/update

propertyMap указывается в statement через атрибут:

```xml
<insert id="insertUser" propertyMap="UserProps">
  INSERT INTO users (uuid, email, settings, status)
  VALUES (#{uuid}, #{email}, #{settings}, #{status})
</insert>
```

Перед подстановкой в `#{...}` значения свойств проходят через конвертеры/касты из propertyMap.

---

## 📊 Сводная таблица

| Механизм | Формат | Применяется к | Пример |
|----------|--------|--------------|--------|
| `int` | Простой каст | Чтение | `cast="int"` |
| `float` | Простой каст | Чтение | `cast="float"` |
| `string` | Простой каст | Чтение/Запись | `cast="string"` |
| `bool` | Простой каст | Чтение | `cast="bool"` |
| `strict:int` | Строгий каст | Чтение | `cast="strict:int"` |
| `strict:float` | Строгий каст | Чтение | `cast="strict:float"` |
| `strict:string` | Строгий каст | Чтение | `cast="strict:string"` |
| `strict:bool` | Строгий каст | Чтение | `cast="strict:bool"` |
| `enum:FQCN` | Enum | Чтение | `cast="enum:App\Status"` |
| `enum:FQCN::method` | Enum с методом | Чтение | `cast="enum:App\Status::fromDb"` |
| `class:FQCN` | Конструктор | Чтение | `cast="class:App\Uuid"` |
| `class:FQCN::method` | Статический метод | Чтение | `cast="class:App\Period::parse"` |
| `converter="FQCN"` | Конвертер from() | Чтение | `converter="App\Conv\X"` |
| `converter="FQCN"` | Конвертер to() | Запись | В propertyMap |

---

## 🔗 См. также

- [XML-маппинг (основы)](xml-mapping.md) — cast и converter в resultMap
- [Кастомные конвертеры](../cookbook/custom-converters.md) — рецепты конвертеров
- [Embeddables](embeddables.md) — cast в embeddableMap
- [Главная](../index.md) — навигация
