# 🗺️ ResultMap и гидрация

ResultMap — центральный элемент маппинга в Archetype. Он описывает, как строки SQL-результата
превращаются в PHP-объекты: какие колонки соответствуют каким свойствам, как создаётся объект,
как преобразуются типы и как осуществляется доступ к полям сущности.

---

## 📋 Содержание

1. [Элементы id и result](#-элементы-id-и-result)
2. [Атрибуты id/result](#-атрибуты-idresult)
3. [idStrategy — стратегия первичного ключа](#-idstrategy--стратегия-первичного-ключа)
4. [constructor — стратегия создания объекта](#-constructor--стратегия-создания-объекта)
5. [readAccess — чтение свойств сущности](#-readaccess--чтение-свойств-сущности)
6. [writeAccess — запись свойств сущности](#-writeaccess--запись-свойств-сущности)
7. [cast — приведение типов](#-cast--приведение-типов)
8. [converter — пользовательские конвертеры](#-converter--пользовательские-конвертеры)
9. [Полный пример](#-полный-пример)

---

## 🧩 Элементы id и result

`<resultMap>` содержит дочерние элементы двух видов:

- **`<id>`** — описывает первичный ключ сущности. Используется для Identity Map, снимков (snapshot)
  и операций UoW. В resultMap должен быть хотя бы один `<id>`.
- **`<result>`** — описывает обычное (не ключевое) поле сущности.

```xml
<resultMap id="UserMap" type="App\User\User" idStrategy="generated"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="name" column="name"/>
  <result property="status" column="status" cast="enum:App\User\UserStatus"/>
  <result property="createdAt" column="created_at" converter="App\Converter\DateTimeFromString"/>
</resultMap>
```

Оба элемента (`<id>` и `<result>`) принимают одинаковый набор атрибутов.

---

## 📐 Атрибуты id/result

Полная таблица атрибутов для `<id>` и `<result>`:

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `property` | ✅ | Имя свойства в PHP-классе сущности |
| `column` | ✅ | Имя колонки в результате SQL-запроса |
| `cast` | | Встроенное приведение типа (см. раздел «cast») |
| `converter` | | FQCN класса-конвертера (см. раздел «converter») |
| `readAccess` | | Стратегия чтения этого поля: `getter`, `reflection`, `mixed` |
| `writeAccess` | | Стратегия записи этого поля: `setter`, `reflection`, `mixed` |
| `getter` | | Имя метода-геттера (при `readAccess="getter"` или `readAccess="mixed"`) |
| `setter` | | Имя метода-сеттера (при `writeAccess="setter"` или `writeAccess="mixed"`) |

> ⚠️ **Важно:** `cast` и `converter` взаимоисключающие — нельзя указать оба одновременно на одном поле.

> 💡 **Совет:** Если `getter` не указан, Archetype по умолчанию ищет `get{Property}()` или `is{Property}()`.
> Если `setter` не указан — ищет `set{Property}()`.

### Пример с полным набором атрибутов

```xml
<resultMap id="ProductMap" type="App\Product\Product">
  <id property="id" column="id" readAccess="reflection" writeAccess="reflection"/>
  <result property="title" column="title"
          readAccess="getter" writeAccess="setter"
          getter="getTitle" setter="setTitle"/>
  <result property="price" column="price" cast="strict:float"
          readAccess="reflection" writeAccess="reflection"/>
  <result property="status" column="status" cast="enum:App\Product\ProductStatus"/>
  <result property="metadata" column="metadata"
          converter="App\Converter\JsonToArray"
          readAccess="getter" getter="getMetadata"
          writeAccess="setter" setter="setMetadata"/>
</resultMap>
```

---

## 🔑 idStrategy — стратегия первичного ключа

Атрибут `idStrategy` элемента `<resultMap>` определяет, кто отвечает за генерацию
первичного ключа — приложение или база данных.

| Значение | Описание |
|----------|----------|
| `assigned` | ID задаётся приложением **до** вставки (UUID, slug, внешний идентификатор) |
| `generated` | ID генерируется базой данных (SERIAL, AUTO_INCREMENT, IDENTITY) |

По умолчанию: `assigned`.

### assigned — приложение задаёт ID

При `idStrategy="assigned"` сущность **обязана** иметь заполненный ID до вызова `add()`
в Unit of Work. Если ID пуст — будет ошибка.

```php
final class Article
{
    public function __construct(
        public readonly string $slug,
        public string $title,
        public string $body,
    ) {}
}
```

```xml
<resultMap id="ArticleMap" type="App\Article\Article" idStrategy="assigned"
           insert="insertArticle" update="updateArticle" delete="deleteArticle">
  <id property="slug" column="slug"/>
  <result property="title" column="title"/>
  <result property="body" column="body"/>
</resultMap>

<insert id="insertArticle">
  INSERT INTO articles (slug, title, body)
  VALUES (#{slug}, #{title}, #{body})
</insert>
```

```php
$article = new Article(slug: 'hello-world', title: 'Привет', body: '...');
$uow->add($article);  // OK — slug уже заполнен
$uow->flush();
```

### generated — БД генерирует ID

При `idStrategy="generated"` ID может быть `null` до вставки. После `flush()` маппер
записывает сгенерированное значение в свойство сущности.

```php
final class User
{
    public ?int $id = null;
    public string $email;
    public string $name;
}
```

```xml
<resultMap id="UserMap" type="App\User\User" idStrategy="generated"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="name" column="name"/>
</resultMap>

<!-- MySQL / SQLite — lastInsertId -->
<insert id="insertUser" keyProperty="id">
  INSERT INTO users (email, name) VALUES (#{email}, #{name})
</insert>

<!-- PostgreSQL — RETURNING -->
<insert id="insertUser" keyProperty="id" returning="id">
  INSERT INTO users (email, name) VALUES (#{email}, #{name})
</insert>
```

```php
$user = new User();
$user->email = 'alice@example.com';
$user->name = 'Alice';

$uow->add($user);
$uow->flush();

echo $user->id; // 42 — установлен маппером после INSERT
```

---

## 🏗️ constructor — стратегия создания объекта

Атрибут `constructor` элемента `<resultMap>` определяет, как Archetype создаёт экземпляр
сущности при гидрации (SELECT).

| Стратегия | Описание |
|-----------|----------|
| `auto` | Конструктор вызывается; аргументы матчатся по именам свойств из resultMap |
| `explicit` | Аргументы конструктора задаются явно через `<constructor><arg/>` |
| `none` | Объект создаётся **без вызова конструктора** |

По умолчанию: `auto`.

### auto — автоматическое сопоставление

Archetype анализирует параметры конструктора и подбирает значения из resultMap
по совпадению имён.

```php
final class User
{
    public function __construct(
        public readonly int $id,
        public readonly string $email,
        public string $name,
    ) {}
}
```

```xml
<resultMap id="UserMap" type="App\User\User" constructor="auto">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="name" column="name"/>
</resultMap>
```

При гидрации Archetype вызовет `new User(id: $row['id'], email: $row['email'], name: $row['name'])`.
Остальные поля (не в конструкторе) будут установлены через writeAccess-стратегию.

### explicit — явное указание аргументов

Когда имена параметров конструктора не совпадают со свойствами, или нужен конкретный порядок —
используйте `<constructor>` с вложенными `<arg>`:

```php
final class Money
{
    public function __construct(
        private readonly int $amount,
        private readonly string $currency,
    ) {}
}
```

```xml
<resultMap id="MoneyMap" type="App\Money\Money" constructor="explicit">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <id property="amount" column="amount"/>
  <result property="currency" column="currency"/>
</resultMap>
```

Элемент `<arg>` указывает на `property` из resultMap, значение которого передаётся
в конструктор в указанном порядке.

### none — без вызова конструктора

Объект создаётся в обход конструктора (аналогично `ReflectionClass::newInstanceWithoutConstructor()`).
Все поля устанавливаются через writeAccess-стратегию.

```php
final class LegacyEntity
{
    public int $id;
    public string $data;

    public function __construct(string $requiredArg)
    {
        // Этот конструктор НЕ будет вызван при гидрации
        $this->data = strtoupper($requiredArg);
    }
}
```

```xml
<resultMap id="LegacyMap" type="App\Legacy\LegacyEntity" constructor="none">
  <id property="id" column="id"/>
  <result property="data" column="data"/>
</resultMap>
```

> 💡 **Когда использовать `none`:** если конструктор содержит бизнес-логику, валидацию
> или побочные эффекты, которые не должны срабатывать при загрузке из БД.

---

## 📖 readAccess — чтение свойств сущности

Стратегия `readAccess` определяет, как Archetype **читает** значения свойств сущности
при формировании bind-параметров для INSERT/UPDATE.

| Стратегия | Описание |
|-----------|----------|
| `reflection` | Через bound closure — прямой доступ к private/protected свойствам |
| `getter` | Через метод `get{Property}()` или `is{Property}()` |
| `mixed` | Getter, если метод существует; иначе reflection |

По умолчанию: `reflection`.

Стратегия может быть задана на трёх уровнях (по приоритету):
1. Атрибут `readAccess` на конкретном `<id>`/`<result>` — наивысший приоритет
2. Атрибут `readAccess` на `<resultMap>`
3. Атрибут `readAccess` на `<mapper>` — наименьший приоритет

### reflection — доступ через bound closure

Archetype генерирует код с привязанными замыканиями (bound closures), которые обращаются
к свойствам объекта напрямую, **без использования Reflection API в рантайме**.

```php
final class User
{
    private int $id;
    private string $email;

    // Геттеры не нужны для Archetype
}
```

```xml
<resultMap id="UserMap" type="App\User\User" readAccess="reflection">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
</resultMap>
```

Сгенерированный код будет выглядеть примерно так:

```php
// Сгенерировано Archetype — bound closure для чтения private-свойств
$readId = Closure::bind(fn(User $e) => $e->id, null, User::class);
$readEmail = Closure::bind(fn(User $e) => $e->email, null, User::class);

// При INSERT/UPDATE:
$bindValues = [
    ':id'    => $readId($user),
    ':email' => $readEmail($user),
];
```

> 💡 **Совет:** Bound closure — это нативный механизм PHP. Он работает так же быстро,
> как прямой доступ к свойству, и не требует ext-reflection в рантайме.

### getter — доступ через метод

Archetype вызывает публичный метод для чтения каждого свойства:

```php
final class User
{
    private int $id;
    private string $email;

    public function getId(): int { return $this->id; }
    public function getEmail(): string { return $this->email; }
}
```

```xml
<resultMap id="UserMap" type="App\User\User" readAccess="getter">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
</resultMap>
```

По умолчанию Archetype ищет метод `get{Property}()`, а для bool-свойств — также `is{Property}()`.
Если метод называется нестандартно, укажите его явно через атрибут `getter`:

```xml
<result property="email" column="email" readAccess="getter" getter="emailAddress"/>
```

### mixed — getter с fallback на reflection

Для каждого свойства Archetype проверяет: если getter-метод существует — использует его,
иначе — bound closure:

```php
final class User
{
    private int $id;
    private string $email;
    private string $internalCode; // Нет геттера

    public function getId(): int { return $this->id; }
    public function getEmail(): string { return $this->email; }
}
```

```xml
<resultMap id="UserMap" type="App\User\User" readAccess="mixed">
  <id property="id" column="id"/>              <!-- getId() -->
  <result property="email" column="email"/>     <!-- getEmail() -->
  <result property="internalCode" column="code"/> <!-- bound closure -->
</resultMap>
```

### Переопределение на уровне поля

Можно задать стратегию чтения на уровне всего resultMap, а для отдельных полей переопределить:

```xml
<resultMap id="UserMap" type="App\User\User" readAccess="reflection">
  <id property="id" column="id"/>
  <result property="email" column="email" readAccess="getter"/>
  <result property="name" column="name"/>
</resultMap>
```

Здесь `id` и `name` читаются через bound closure, а `email` — через `getEmail()`.

---

## ✏️ writeAccess — запись свойств сущности

Стратегия `writeAccess` определяет, как Archetype **устанавливает** значения свойств
в сущность при гидрации (SELECT).

| Стратегия | Описание |
|-----------|----------|
| `reflection` | Через bound closure — прямая запись в private/protected свойства |
| `setter` | Через метод `set{Property}()` |
| `mixed` | Setter, если метод существует; иначе reflection |

По умолчанию: `reflection`.

Приоритет тот же, что и для readAccess: поле > resultMap > mapper.

### reflection — запись через bound closure

```php
final class User
{
    private int $id;
    private string $email;

    // Сеттеры не нужны
}
```

```xml
<resultMap id="UserMap" type="App\User\User" writeAccess="reflection">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
</resultMap>
```

Сгенерированный код:

```php
// Сгенерировано Archetype — bound closure для записи private-свойств
$writeId = Closure::bind(function(User $e, mixed $v) { $e->id = $v; }, null, User::class);
$writeEmail = Closure::bind(function(User $e, mixed $v) { $e->email = $v; }, null, User::class);

// При гидрации:
$writeId($user, $row['id']);
$writeEmail($user, $row['email']);
```

### setter — запись через метод

```php
final class User
{
    private int $id;
    private string $email;

    public function setId(int $id): void { $this->id = $id; }
    public function setEmail(string $email): void { $this->email = $email; }
}
```

```xml
<resultMap id="UserMap" type="App\User\User" writeAccess="setter">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
</resultMap>
```

Нестандартное имя сеттера:

```xml
<result property="email" column="email" writeAccess="setter" setter="assignEmail"/>
```

### mixed — setter с fallback на reflection

```php
final class User
{
    private int $id;
    private string $email;
    private string $hash; // Нет сеттера

    public function setId(int $id): void { $this->id = $id; }
    public function setEmail(string $email): void { $this->email = $email; }
}
```

```xml
<resultMap id="UserMap" type="App\User\User" writeAccess="mixed">
  <id property="id" column="id"/>           <!-- setId() -->
  <result property="email" column="email"/> <!-- setEmail() -->
  <result property="hash" column="hash"/>   <!-- bound closure -->
</resultMap>
```

---

## 🔄 cast — приведение типов

Атрибут `cast` задаёт встроенное преобразование значения из БД при гидрации
и из сущности при формировании bind-параметров.

### Поддерживаемые значения cast

| Cast | Описание | Пример |
|------|----------|--------|
| `int` | Приведение к `int` | `(int) $value` |
| `float` | Приведение к `float` | `(float) $value` |
| `string` | Приведение к `string` | `(string) $value` |
| `bool` | Приведение к `bool` | `(bool) $value` |
| `strict:int` | Строгое приведение к `int` (ошибка при потере данных) | |
| `strict:float` | Строгое приведение к `float` | |
| `strict:string` | Строгое приведение к `string` | |
| `strict:bool` | Строгое приведение к `bool` | |
| `enum:FQCN` | Создание enum из значения | `UserStatus::from($value)` |
| `enum:FQCN::method` | Enum через статический метод | `UserStatus::method($value)` |
| `class:FQCN` | Создание объекта через конструктор | `new Money($value)` |
| `class:FQCN::method` | Вызов статического фабричного метода | `Money::fromDb($value)` |

> ⚠️ **Важно:** Преобразования **не применяются** к `NULL`-значениям. Если колонка содержит `NULL`,
> свойство получит `null` без каких-либо преобразований.

### Примеры cast

```xml
<resultMap id="OrderMap" type="App\Order\Order">
  <id property="id" column="id"/>
  <result property="amount" column="amount" cast="int"/>
  <result property="tax" column="tax" cast="strict:float"/>
  <result property="status" column="status" cast="enum:App\Order\OrderStatus"/>
  <result property="money" column="total" cast="class:App\Money"/>
  <result property="priority" column="priority" cast="class:App\Priority::fromDb"/>
</resultMap>
```

Для `strict:*` кастов — если значение не может быть приведено без потери данных
(например, строка `"abc"` к `strict:int`), будет выброшено исключение.

### enum cast

Для PHP 8.1+ enum:

```php
enum OrderStatus: string
{
    case New = 'new';
    case Paid = 'paid';
    case Shipped = 'shipped';
}
```

```xml
<result property="status" column="status" cast="enum:App\Order\OrderStatus"/>
```

Archetype вызовет `OrderStatus::from($value)`. Если нужен кастомный метод:

```xml
<result property="status" column="status" cast="enum:App\Order\OrderStatus::tryFromDb"/>
```

### class cast

Для value objects:

```php
final readonly class Money
{
    public function __construct(public int $cents) {}

    public static function fromDb(mixed $value): self
    {
        return new self((int) $value);
    }
}
```

```xml
<!-- Через конструктор: new Money($value) -->
<result property="price" column="price" cast="class:App\Money"/>

<!-- Через статический метод: Money::fromDb($value) -->
<result property="price" column="price" cast="class:App\Money::fromDb"/>
```

---

## 🔧 converter — пользовательские конвертеры

Когда встроенных кастов недостаточно, используйте конвертер — класс с методом `from()`:

```php
class DateTimeFromString
{
    public function from(mixed $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value);
    }
}
```

```xml
<result property="createdAt" column="created_at"
        converter="App\Converter\DateTimeFromString"/>
```

### Требования к конвертеру

- Класс должен иметь метод `public function from(mixed $value): mixed`
- Если метод `from()` отсутствует, Archetype ищет метод `to()`
- Конвертер инстанцируется один раз на этапе codegen (создаётся в сгенерированном коде)

### converter и cast взаимоисключающие

Нельзя указать оба атрибута на одном поле:

```xml
<!-- ОШИБКА — нельзя одновременно -->
<result property="price" column="price" cast="int" converter="App\Converter\MoneyConverter"/>

<!-- Правильно — только один из двух -->
<result property="price" column="price" converter="App\Converter\MoneyConverter"/>
```

### NULL-значения

Конвертер **не вызывается** для `NULL`. Если колонка содержит `NULL`, свойство получит `null`
без вызова `from()`:

```php
class JsonConverter
{
    public function from(mixed $value): array
    {
        // Этот метод НЕ будет вызван, если $value === null
        return json_decode($value, true);
    }
}
```

### Примеры конвертеров

**JSON в массив:**

```php
class JsonToArray
{
    public function from(mixed $value): array
    {
        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }
}
```

**UUID из строки:**

```php
class UuidFromString
{
    public function from(mixed $value): Uuid
    {
        return Uuid::fromString($value);
    }
}
```

**DateTimeImmutable с таймзоной:**

```php
class DateTimeUtc
{
    public function from(mixed $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }
}
```

```xml
<resultMap id="EventMap" type="App\Event\Event">
  <id property="id" column="id"/>
  <result property="payload" column="payload" converter="App\Converter\JsonToArray"/>
  <result property="uuid" column="uuid" converter="App\Converter\UuidFromString"/>
  <result property="occurredAt" column="occurred_at" converter="App\Converter\DateTimeUtc"/>
</resultMap>
```

---

## 🎯 Полный пример

Рассмотрим полный пример с различными стратегиями и преобразованиями типов:

### Сущность

```php
final class Order
{
    private ?int $id = null;
    private string $customerEmail;
    private OrderStatus $status;
    private Money $total;
    private array $metadata;
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $customerEmail,
        OrderStatus $status,
    ) {
        $this->customerEmail = $customerEmail;
        $this->status = $status;
    }

    public function getId(): ?int { return $this->id; }
    public function getCustomerEmail(): string { return $this->customerEmail; }
    public function setCustomerEmail(string $email): void { $this->customerEmail = $email; }
    public function getStatus(): OrderStatus { return $this->status; }
    // total, metadata, createdAt — без геттеров/сеттеров
}
```

### XML-маппинг

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Order" interface="App\Order\OrderRepository" name="Order"
        readAccess="mixed" writeAccess="mixed" constructor="auto">

  <resultMap id="OrderMap" type="App\Order\Order"
             idStrategy="generated"
             insert="insertOrder" update="updateOrder" delete="deleteOrder">
    <id property="id" column="id" readAccess="getter"/>
    <result property="customerEmail" column="customer_email"
            readAccess="getter" writeAccess="setter"/>
    <result property="status" column="status" cast="enum:App\Order\OrderStatus"
            readAccess="getter"/>
    <result property="total" column="total" cast="class:App\Money"/>
    <result property="metadata" column="metadata"
            converter="App\Converter\JsonToArray"/>
    <result property="createdAt" column="created_at"
            converter="App\Converter\DateTimeFromString"/>
  </resultMap>

  <select id="getOrder" resultMap="OrderMap">
    SELECT id, customer_email, status, total, metadata, created_at
    FROM orders WHERE id = #{id}
  </select>

  <insert id="insertOrder" keyProperty="id" returning="id">
    INSERT INTO orders (customer_email, status, total, metadata, created_at)
    VALUES (#{customerEmail}, #{status}, #{total}, #{metadata}, #{createdAt})
  </insert>

  <update id="updateOrder">
    UPDATE orders
    SET customer_email = #{customerEmail},
        status = #{status},
        total = #{total},
        metadata = #{metadata}
    WHERE id = #{id}
  </update>

  <delete id="deleteOrder">
    DELETE FROM orders WHERE id = #{id}
  </delete>

</mapper>
```

### Что происходит при SELECT

1. SQL выполняется, возвращается строка
2. Archetype создаёт объект `Order` через конструктор (`auto`): передаёт `customerEmail` и `status`
3. `status` проходит через каст `enum:App\Order\OrderStatus` (вызов `OrderStatus::from(...)`)
4. `total` проходит через каст `class:App\Money` (вызов `new Money(...)`)
5. `metadata` проходит через конвертер `JsonToArray` (вызов `from(...)`)
6. `createdAt` проходит через конвертер `DateTimeFromString` (вызов `from(...)`)
7. Остальные поля, не входящие в конструктор (`id`, `total`, `metadata`, `createdAt`),
   устанавливаются через writeAccess-стратегию (bound closure, т.к. сеттеров нет)
8. Если значение колонки — `NULL`, каст/конвертер **не вызывается**, свойство получает `null`

### Что происходит при INSERT/UPDATE

1. Archetype читает свойства сущности через readAccess-стратегию
2. `id` — через `getId()` (задан `readAccess="getter"`)
3. `customerEmail` — через `getCustomerEmail()` (задан `readAccess="getter"`)
4. `status` — через `getStatus()` (задан `readAccess="getter"`)
5. `total`, `metadata`, `createdAt` — через bound closure (стратегия `mixed`, геттеров нет)
6. Значения подставляются в prepared statement как bind-параметры

---

## 🔗 См. также

- [Первое CRUD-приложение](../tutorials/first-crud.md) — полный пример от начала до конца
- [XML-маппинг (основы)](xml-mapping.md) — select, insert, update, delete, плейсхолдеры
- [Маппинг отношений](association-mapping.md) — association, collection, ownership
- [Embeddables](embeddables.md) — встроенные Value Objects
- [Главная](../index.md) — навигация по документации
