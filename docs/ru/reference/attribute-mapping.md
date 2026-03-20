# 🏷️ PHP-атрибуты — маппинг без XML

Альтернативный способ объявления SQL-запросов прямо на интерфейсе через PHP 8.1+ атрибуты.

**Задача:** описать SQL-запросы прямо в PHP-коде, без отдельных XML-файлов.

**Минимальный рецепт:** интерфейс с `#[Mapper]` + атрибуты `#[Select]`/`#[Insert]`/`#[Update]`/`#[Delete]` → `codegen` → вызов метода.

**Границы:** атрибуты покрывают 80% сценариев. Для `resultMap`, relations, policies, `<include>` — используйте XML или [гибридный режим](#-xml--атрибуты-гибридный-режим).

---

## 📋 Содержание

1. [Когда использовать атрибуты](#-когда-использовать-атрибуты)
2. [Быстрый старт](#-быстрый-старт)
3. [Справочник атрибутов](#-справочник-атрибутов)
4. [Параметры и плейсхолдеры](#-параметры-и-плейсхолдеры)
5. [Динамический SQL](#-динамический-sql)
6. [Return types](#-return-types)
7. [Codegen и CLI](#-codegen-и-cli)
8. [XML + атрибуты: гибридный режим](#-xml--атрибуты-гибридный-режим)
9. [Ограничения и валидация](#-ограничения-и-валидация)
10. [Миграция с XML](#-миграция-с-xml)

---

## 🎯 Когда использовать атрибуты

### Как это работает

Атрибуты — альтернативный **фронтенд** для того же codegen. Парсер `AttributeParser` читает PHP-интерфейс с атрибутами и создаёт точно такое же внутреннее представление, как `MapperXmlParser` создаёт из XML. Дальше codegen генерирует идентичный код: `DataAccess`, `Mapper`, `Registry`, `ObjectConstructor`.

```
PHP-интерфейс с #[Mapper]  ──► AttributeParser ──┐
                                                  ├──► Codegen ──► Generated classes
XML-файл с <mapper>        ──► MapperXmlParser ──┘
```

Результат одинаковый — отличается только способ описания.

### Сравнение XML и атрибутов

| Возможность | XML | Атрибуты |
|---|---|---|
| Простые CRUD | Работает, но verbose | Идеально |
| ResultMap + relations | Полная поддержка | Только ссылка на `resultMap` из XML |
| Dynamic SQL | Полная поддержка | Полная (все теги: `if`, `choose`, `where`, `set`, `trim`, `foreach`, `bind`) |
| SQL-фрагменты (`<include>`) | Полная поддержка | Не поддержано |
| Policies (tenant, soft-delete) | Полная поддержка | Через XML |

### Когда что выбрать

- **Атрибуты** — запрос помещается в одну строку или heredoc, не нужны `resultMap` / relations / policies
- **XML** — нужны `resultMap`, relations, policies, наследование, `<include>` фрагменты
- **Гибрид** — сложные вещи в XML (resultMap, policies), простые CRUD — через атрибуты на том же интерфейсе

> 💡 **Правило большого пальца:** если запрос помещается в одну строку или heredoc без `resultMap` — используйте атрибуты. Всё остальное — XML или гибрид.

---

## ⚡ Быстрый старт

Полный цикл: таблица → интерфейс → codegen → вызов метода.

### 1. Таблица в базе данных

```sql
CREATE TABLE users (
    id SERIAL PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL
);
```

### 2. Сущность

```php
// src/User/User.php
namespace App\User;

final class User
{
    public int $id;
    public string $name;
    public string $email;
}
```

### 3. Интерфейс с атрибутами

```php
<?php
declare(strict_types=1);

// src/User/UserRepository.php
namespace App\User;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Update;
use Archetype\Mapping\Delete;

#[Mapper(namespace: 'App\User')]
interface UserRepository
{
    #[Select(sql: 'SELECT * FROM users WHERE id = #{id}', resultType: 'App\User\User')]
    public function getById(int $id): ?User;

    #[Select(sql: 'SELECT * FROM users ORDER BY id', resultType: 'App\User\User')]
    public function getAll(): array;

    #[Insert(sql: 'INSERT INTO users (name, email) VALUES (#{name}, #{email})')]
    public function create(string $name, string $email): void;

    #[Update(sql: 'UPDATE users SET name = #{name} WHERE id = #{id}')]
    public function updateName(int $id, string $name): void;

    #[Delete(sql: 'DELETE FROM users WHERE id = #{id}')]
    public function delete(int $id): void;
}
```

### 4. Codegen

```bash
php bin/archetype codegen --in=src/User/
```

Codegen автоматически обнаружит интерфейс с `#[Mapper]` и сгенерирует те же классы, что и для XML: `UserMapper`, `UserDataAccess`, `UserRegistry`, `UserObjectConstructor`.

### 5. Использование

```php
use Archetype\Database\ClientRegistry;
use App\User\UserRegistry;

// Подключение к БД
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

// Создаём mapper и вызываем методы
$userMapper = UserRegistry::create($clients);

$user = $userMapper->getById(1);    // ?User — объект или null
$all  = $userMapper->getAll();      // User[] — массив объектов

$userMapper->create('Alice', 'alice@example.com');
$userMapper->updateName(1, 'Bob');
$userMapper->delete(1);
```

Результат **идентичен** XML-based codegen. Если вы уже работали с XML-маппером — всё то же самое, только источник описания другой.

---

## 📖 Справочник атрибутов

### `#[Mapper]` — класс-уровень

Обязательный атрибут на интерфейсе. Определяет namespace для codegen.

```php
#[Mapper(namespace: 'App\User', client: 'primary')]
interface UserRepository { ... }
```

| Параметр | Обязательный | По умолчанию | Описание |
|----------|:---:|---|----------|
| `namespace` | ✅ | — | PHP namespace для сгенерированных классов |
| `client` | | `'default'` | Имя клиента из `ClientRegistry` |
| `xml` | | `null` | Путь к XML для гибридного режима (относительно `--in`) |

### `#[Select]` — метод-уровень

Объявляет SELECT-запрос.

```php
#[Select(sql: 'SELECT * FROM users WHERE id = #{id}', resultType: 'App\User\User')]
public function getById(int $id): ?User;
```

| Параметр | Обязательный | По умолчанию | Описание |
|----------|:---:|---|----------|
| `sql` | ✅ | — | SQL-запрос с `#{...}` плейсхолдерами |
| `resultType` | | `null` | FQCN класса результата или скалярный тип (`int`, `string`, `bool`, `array`) |
| `client` | | `null` | Переопределение клиента для этого запроса |

### `#[Insert]` — метод-уровень

```php
#[Insert(sql: 'INSERT INTO users (name, email) VALUES (#{name}, #{email})')]
public function create(string $name, string $email): void;
```

| Параметр | Обязательный | По умолчанию | Описание |
|----------|:---:|---|----------|
| `sql` | ✅ | — | SQL-запрос |
| `client` | | `null` | Переопределение клиента |

### `#[Update]` — метод-уровень

```php
#[Update(sql: 'UPDATE users SET name = #{name} WHERE id = #{id}')]
public function updateName(int $id, string $name): void;
```

| Параметр | Обязательный | По умолчанию | Описание |
|----------|:---:|---|----------|
| `sql` | ✅ | — | SQL-запрос |
| `client` | | `null` | Переопределение клиента |

### `#[Delete]` — метод-уровень

```php
#[Delete(sql: 'DELETE FROM users WHERE id = #{id}')]
public function delete(int $id): void;
```

| Параметр | Обязательный | По умолчанию | Описание |
|----------|:---:|---|----------|
| `sql` | ✅ | — | SQL-запрос |
| `client` | | `null` | Переопределение клиента |

### `#[ResultMap]` — метод-уровень

Ссылка на `resultMap`, объявленный в XML. Используется только вместе с `#[Select]`.

```php
#[Select(sql: 'SELECT * FROM users WHERE id = #{id}')]
#[ResultMap(id: 'UserMap')]
public function getById(int $id): User;
```

| Параметр | Обязательный | По умолчанию | Описание |
|----------|:---:|---|----------|
| `id` | ✅ | — | ID resultMap из XML |

> ⚠️ **Важно:** `#[ResultMap]` допустим только на методах с `#[Select]`. На `#[Insert]`/`#[Update]`/`#[Delete]` — ошибка codegen.

---

## 🔗 Параметры и плейсхолдеры

### Bind-параметры `#{...}`

Работают идентично XML: значение подставляется как prepared statement параметр.

```php
#[Select(sql: 'SELECT * FROM users WHERE name = #{name} AND status = #{status}')]
public function findByNameAndStatus(string $name, string $status): array;
```

Параметры извлекаются из SQL и валидируются на соответствие сигнатуре метода.

### Text-параметры `${...}`

Текстовая подстановка (осторожно — потенциальная SQL-injection):

```php
#[Select(sql: 'SELECT * FROM ${tableName} WHERE id = #{id}')]
public function getById(string $tableName, int $id): object;
```

> ⚠️ **Безопасность:** `${...}` подставляется «как есть». Используйте только для доверенных значений (имена таблиц, колонок). Подробнее: [Безопасность](security.md).

### Вложенные свойства

Поддерживается глубина 1 (аналогично XML):

```php
#[Insert(sql: 'INSERT INTO users (name, email) VALUES (#{user.name}, #{user.email})')]
public function create(object $user): void;
```

---

## ⚡ Динамический SQL

Атрибуты поддерживают **все** динамические XML-теги. Синтаксис тот же, что в XML — теги пишутся прямо в строке SQL. Для многострочного SQL удобно использовать heredoc.

> 💡 **Ключевой момент:** нет «урезанной» версии dynamic SQL для атрибутов. Всё, что работает в XML (`<if>`, `<choose>`, `<where>`, `<set>`, `<trim>`, `<foreach>`, `<bind>`), работает и в heredoc-строке атрибута.

### `<if>` + `<where>` — условный поиск

```php
#[Select(sql: <<<'SQL'
    SELECT * FROM users
    <where>
        <if test="name != null">
            AND name = #{name}
        </if>
        <if test="email != null">
            AND email = #{email}
        </if>
    </where>
    SQL,
    resultType: 'App\User\User'
)]
public function search(?string $name, ?string $email): array;
```

Если оба параметра `null` — `WHERE` не добавляется. Ведущий `AND` убирается автоматически.

### `<choose>` / `<when>` / `<otherwise>` — поиск по разным полям

```php
#[Select(sql: <<<'SQL'
    SELECT * FROM users
    <where>
        <choose>
            <when test="id != null">
                AND id = #{id}
            </when>
            <when test="email != null">
                AND email = #{email}
            </when>
            <otherwise>
                AND active = true
            </otherwise>
        </choose>
    </where>
    SQL,
    resultType: 'App\User\User'
)]
public function findUser(?int $id, ?string $email): array;
```

Выбирается первый `<when>` с `test` = `true`. Если ни один не подошёл — используется `<otherwise>`.

### `<set>` — partial update

```php
#[Update(sql: <<<'SQL'
    UPDATE users
    <set>
        <if test="name != null">
            name = #{name},
        </if>
        <if test="email != null">
            email = #{email},
        </if>
    </set>
    WHERE id = #{id}
    SQL
)]
public function updatePartial(int $id, ?string $name, ?string $email): void;
```

`<set>` добавляет `SET` и убирает хвостовую запятую автоматически.

### `<trim>` — кастомный prefix/suffix

```php
#[Select(sql: <<<'SQL'
    SELECT * FROM users
    <trim prefix="WHERE (" suffix=")" prefixOverrides="AND|OR">
        <if test="name != null">
            AND name = #{name}
        </if>
        <if test="email != null">
            AND email = #{email}
        </if>
    </trim>
    SQL,
    resultType: 'App\User\User'
)]
public function searchWrapped(?string $name, ?string $email): array;
```

`<trim>` — универсальная обёртка. `<where>` эквивалентен `<trim prefix="WHERE" prefixOverrides="AND|OR">`, `<set>` — `<trim prefix="SET" suffixOverrides=",">`.

### `<foreach>` — IN-list

```php
#[Select(sql: <<<'SQL'
    SELECT * FROM users
    WHERE id IN
    <foreach collection="ids" item="id" open="(" close=")" separator=",">
        #{id}
    </foreach>
    SQL,
    resultType: 'App\User\User'
)]
public function getByIds(array $ids): array;
```

### `<bind>` — вычисляемый паттерн (LIKE)

```php
#[Select(sql: <<<'SQL'
    <bind name="pattern" value="'%' + name + '%'"/>
    SELECT * FROM users
    WHERE name LIKE #{pattern}
    SQL,
    resultType: 'App\User\User'
)]
public function searchByName(string $name): array;
```

`<bind>` создаёт локальную переменную, которую можно использовать через `#{...}`.

### Что **не** поддерживается в атрибутах

- `<include>` / `<sql>` — переиспользование SQL-фрагментов. Используйте XML.

Подробный синтаксис всех тегов и выражений `test`: [Динамический SQL — полный справочник](dynamic-sql-reference.md).

---

## 📊 Return types

Return type метода определяет, как обрабатывается результат запроса. Это работает одинаково для атрибутов и XML.

| Return type | Поведение | Пример |
|-------------|-----------|--------|
| `User` | Один объект. Если не найден — `RuntimeException` | `public function getById(int $id): User` |
| `?User` | Один объект или `null` | `public function findById(int $id): ?User` |
| `array` | Список объектов (пустой массив если ничего не найдено) | `public function getAll(): array` |
| `int` | Скалярное значение — число | `public function count(): int` |
| `bool` | Скалярное значение — логический | `public function exists(int $id): bool` |
| `string` | Скалярное значение — строка | `public function getName(int $id): string` |
| `void` | Результат не возвращается (для INSERT/UPDATE/DELETE) | `public function delete(int $id): void` |

### Примеры

```php
// Один объект или null — для поиска по ключу
#[Select(sql: 'SELECT * FROM users WHERE id = #{id}', resultType: 'App\User\User')]
public function findById(int $id): ?User;

// Список — для выборок
#[Select(sql: 'SELECT * FROM users WHERE status = #{status}', resultType: 'App\User\User')]
public function findByStatus(string $status): array;

// Скаляр — для агрегатов
#[Select(sql: 'SELECT COUNT(*) FROM users')]
public function countAll(): int;

// Bool — для проверок существования
#[Select(sql: 'SELECT EXISTS(SELECT 1 FROM users WHERE email = #{email})')]
public function emailExists(string $email): bool;

// Void — для мутаций
#[Delete(sql: 'DELETE FROM users WHERE id = #{id}')]
public function delete(int $id): void;
```

> ⚠️ **Важно:** return type `User` (без `?`) бросит `RuntimeException`, если запрос вернул 0 строк. Используйте `?User`, если отсутствие результата — допустимый сценарий.

---

## 🖥️ Codegen и CLI

### Автообнаружение

`codegen --in=<dir>` автоматически сканирует директорию и находит:
- XML-файлы (`.xml`) — обрабатываются через `MapperXmlParser`
- PHP-интерфейсы с `#[Mapper]` — обрабатываются через `AttributeParser`

```bash
# Обработает и XML, и PHP-интерфейсы из src/
php bin/archetype codegen --in=src/

# Только конкретная директория
php bin/archetype codegen --in=src/User/
```

### Конфликт namespaces

Если XML и PHP-интерфейс объявляют один и тот же `namespace` — codegen завершится ошибкой:

```
Namespace 'App\User' already processed from user-mapper.xml,
conflict with attribute interface App\User\UserRepository
```

> ⚠️ Один namespace = один источник (XML или атрибуты). Исключение — [гибридный режим](#-xml--атрибуты-гибридный-режим), где XML подключается явно через параметр `xml:`.

---

## 🔀 XML + атрибуты: гибридный режим

### Раздельный режим (разные namespaces)

Атрибуты и XML могут сосуществовать в одном проекте, если у них **разные namespaces**:

```
src/
├── User/
│   └── UserRepository.php          ← #[Mapper(namespace: 'App\User')]
├── Order/
│   └── order-mapper.xml            ← <mapper namespace="App\Order">
└── Product/
    └── product-mapper.xml          ← <mapper namespace="App\Product">
```

```bash
php bin/archetype codegen --in=src/
# Обработает все три mapper-а
```

### Гибридный режим (XML + атрибуты на одном интерфейсе)

Один интерфейс может использовать **оба** источника: сложные методы (resultMap, relations, policies) описываются в XML, простые CRUD — через атрибуты.

Для этого укажите путь к XML-файлу в атрибуте `#[Mapper]` через параметр `xml`:

```php
<?php
declare(strict_types=1);

namespace App\Order;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Mapping\Insert;

#[Mapper(namespace: 'App\Order', xml: 'Order/order-mapper.xml')]
interface OrderRepository
{
    // Этот метод определён в XML (с resultMap и сложной логикой)
    public function search(string $status): array;

    // Эти методы определены через атрибуты
    #[Select(sql: 'SELECT COUNT(*) FROM orders')]
    public function countAll(): int;

    #[Insert(sql: 'INSERT INTO orders (user_id) VALUES (#{userId})')]
    public function create(int $userId): void;
}
```

XML-файл (`Order/order-mapper.xml`):
```xml
<mapper namespace="App\Order">
  <resultMap id="OrderMap" type="App\Order\Order">
    <id property="id" column="id"/>
    <result property="status" column="status"/>
  </resultMap>

  <select id="search" resultMap="OrderMap">
    SELECT * FROM orders WHERE status = #{status}
  </select>
</mapper>
```

#### Стратегия слияния

- **XML first:** сначала парсится XML (resultMap, policies, сложные statements)
- **Атрибуты overlay:** затем поверх добавляются атрибут-statements
- **Дубликат statement id → ошибка:** если метод определён и в XML, и через атрибут — codegen выбросит RuntimeException
- Методы без statement-атрибута пропускаются (не дублируют XML)

#### Путь к XML

Путь `xml:` резолвится **относительно `--in` директории** codegen:

```bash
php bin/archetype codegen --in=src/
# xml: 'Order/order-mapper.xml' → src/Order/order-mapper.xml
```

#### Когда использовать гибридный режим

| Сценарий | Рекомендация |
|----------|-------------|
| Сложный resultMap + простые CRUD | Гибрид: resultMap в XML, CRUD через атрибуты |
| Policies (tenant, soft-delete) + запросы | Гибрид: policies в XML, запросы через атрибуты |
| Только простые CRUD | Чистые атрибуты |
| Всё сложное (relations, inheritance) | Чистый XML |

### Ссылка на XML resultMap

Если нужен `resultMap` из XML (например, для сложной гидрации), используйте `#[ResultMap]`:

```php
// resultMap "UserMap" определён в user-resultmaps.xml
#[Select(sql: 'SELECT * FROM users WHERE id = #{id}')]
#[ResultMap(id: 'UserMap')]
public function getById(int $id): User;
```

> 💡 **Совет:** Держите `resultMap` и `writeMap` в XML, а простые statements — в атрибутах.

---

## 📌 Ограничения и валидация

### Динамический SQL

Атрибуты поддерживают **все** динамические теги: `<if>`, `<choose>`/`<when>`/`<otherwise>`, `<where>`, `<set>`, `<trim>`, `<foreach>`, `<bind>`.

Единственное исключение — `<include>` / `<sql>` (переиспользование фрагментов). Для этого используйте XML.

### Не поддерживается в атрибутах (используйте XML)

- `resultMap` / `writeMap` / `embeddableMap` / `propertyMap` — определение маппинга полей
- `<sql>` / `<include>` — SQL-фрагменты и переиспользование
- `criteria` / `projection` / `pagination` — query builder API
- Policy-конфигурация: `softDeleteColumn`, `tenantColumn`, `globalFilter`, `auditColumns`
- `selectKey` / `keyProperty` / `returning` — генерация ID
- `writeMap` / `writeParam` / `assignToParam` — параметры записи через map
- `bulkParam` / `upsert` — bulk и upsert операции
- `optimisticLock` / `lock` — блокировки
- `stream` / `readOnly` / `noIdentity` — режимы выборки
- `cacheTtl` — result cache
- `profile` — SQL-профили
- Association mapping (relations)
- Inheritance mapping

### Правила валидации

- `#[Mapper]` обязателен на интерфейсе — без него парсер выбросит исключение
- `#[ResultMap]` допустим только вместе с `#[Select]`
- Один метод = один statement-атрибут (`#[Select]` / `#[Insert]` / `#[Update]` / `#[Delete]`)
- Методы без statement-атрибутов пропускаются (останутся абстрактными в сгенерированном коде)
- Дублирование statement id (имени метода) в пределах одного интерфейса запрещено

---

## 🔄 Миграция с XML

### Пример 1: статический CRUD

**XML:**
```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\User" interface="App\User\UserRepository">

  <select id="getById" resultType="App\User\User">
    SELECT * FROM users WHERE id = #{id}
  </select>

  <insert id="create">
    INSERT INTO users (name, email) VALUES (#{name}, #{email})
  </insert>

  <update id="updateName">
    UPDATE users SET name = #{name} WHERE id = #{id}
  </update>

  <delete id="delete">
    DELETE FROM users WHERE id = #{id}
  </delete>

</mapper>
```

**Атрибуты:**
```php
#[Mapper(namespace: 'App\User')]
interface UserRepository
{
    #[Select(sql: 'SELECT * FROM users WHERE id = #{id}', resultType: 'App\User\User')]
    public function getById(int $id): ?User;

    #[Insert(sql: 'INSERT INTO users (name, email) VALUES (#{name}, #{email})')]
    public function create(string $name, string $email): void;

    #[Update(sql: 'UPDATE users SET name = #{name} WHERE id = #{id}')]
    public function updateName(int $id, string $name): void;

    #[Delete(sql: 'DELETE FROM users WHERE id = #{id}')]
    public function delete(int $id): void;
}
```

### Пример 2: клиент-override

**XML:**
```xml
<mapper namespace="App\User" client="primary">
  <select id="getById" resultType="..." client="replica">
    ...
  </select>
</mapper>
```

**Атрибуты:**
```php
#[Mapper(namespace: 'App\User', client: 'primary')]
interface UserRepository
{
    #[Select(sql: '...', client: 'replica')]
    public function getById(int $id): ?User;
}
```

### Пример 3: динамический SQL

**XML:**
```xml
<select id="search" resultType="App\User\User">
  SELECT * FROM users
  <where>
    <if test="name != null">
      AND name = #{name}
    </if>
    <if test="email != null">
      AND email = #{email}
    </if>
  </where>
  ORDER BY id
</select>
```

**Атрибуты:**
```php
#[Select(sql: <<<'SQL'
    SELECT * FROM users
    <where>
        <if test="name != null">
            AND name = #{name}
        </if>
        <if test="email != null">
            AND email = #{email}
        </if>
    </where>
    ORDER BY id
    SQL,
    resultType: 'App\User\User'
)]
public function search(?string $name, ?string $email): array;
```

Heredoc `<<<'SQL' ... SQL` позволяет писать многострочный SQL с XML-тегами без экранирования.

---

## 🔗 См. также

- [📝 XML-маппинг (основы)](xml-mapping.md)
- [⚡ Динамический SQL — полный справочник](dynamic-sql-reference.md)
- [🛡️ Безопасность](security.md)
- [🖥️ CLI-команды](cli-reference.md)
- [📌 Ограничения](limitations.md)
