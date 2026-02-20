# 🏗️ Архитектура

Принципы проектирования, компоненты системы и жизненный цикл запроса в Archetype.

---

## 📋 Содержание

1. [Принципы проектирования](#-принципы-проектирования)
2. [Обзор компонентов](#-обзор-компонентов)
3. [Жизненный цикл запроса](#-жизненный-цикл-запроса)
4. [Сгенерированные классы](#-сгенерированные-классы)
5. [Data Mapper vs Active Record](#-data-mapper-vs-active-record)
6. [Диаграмма компонентов](#-диаграмма-компонентов)

---

## 🎯 Принципы проектирования

### Генерация вместо рефлексии

Archetype переносит максимум работы на этап сборки:

| Этап | Что происходит |
|------|----------------|
| **Сборка** (codegen) | Парсинг XML, валидация, генерация PHP-классов |
| **Рантайм** | Только вызов сгенерированного нативного PHP-кода |

Нет рефлексии, нет прокси-классов, нет метаданных в памяти. Сгенерированный код работает
с той же скоростью, что и написанный вручную.

### Декларативный SQL

Вы **полностью контролируете SQL**. Archetype не генерирует запросы за вас —
вы описываете их в XML, а генератор оборачивает их в типизированные PHP-методы.

### Чистые сущности

Доменные объекты не зависят от ORM:

```php
// Никаких аннотаций, атрибутов, базовых классов или интерфейсов
final class User
{
    public int $id;
    public string $email;
    public string $name;
}
```

### Явное управление

- **Явная регистрация изменений** — нет неявного change-tracking
- **Явные операции** — `add()`, `persist()`, `remove()`, `flush()`
- **Явная конфигурация** — XML-маппинг, а не магия конвенций

---

## 🧩 Обзор компонентов

```
┌─────────────────────────────────────────────────┐
│                 Ваше приложение                  │
├─────────────────────────────────────────────────┤
│                                                 │
│  ┌──────────┐   ┌──────────────┐   ┌─────────┐ │
│  │ Registry │──▶│    Mapper    │──▶│  Client  │ │
│  └──────────┘   └──────────────┘   └─────────┘ │
│                        │                  │     │
│                        ▼                  ▼     │
│                ┌──────────────┐    ┌──────────┐ │
│                │ ObjectConstr │    │   PDO    │ │
│                └──────────────┘    └──────────┘ │
│                                                 │
│  ┌──────────────────────────────────────────┐   │
│  │              Unit of Work                │   │
│  │  ┌────────────────┐  ┌───────────────┐   │   │
│  │  │ MapperRegistry │  │ TransactionEx │   │   │
│  │  └────────────────┘  └───────────────┘   │   │
│  └──────────────────────────────────────────┘   │
│                                                 │
│  ┌──────────────────────────────────────────┐   │
│  │           ClientRegistry                 │   │
│  │  ┌──────┐  ┌──────┐  ┌──────┐           │   │
│  │  │ PG   │  │ MySQL│  │ HTTP │           │   │
│  │  └──────┘  └──────┘  └──────┘           │   │
│  └──────────────────────────────────────────┘   │
└─────────────────────────────────────────────────┘
```

### ClientRegistry

Управление подключениями к базам данных и HTTP-сервисам.

```php
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [...]);  // PostgreSQL
$clients->registerPdoMy('analytics', [...]); // MySQL
$clients->registerHttp('api', [...]);        // HTTP
```

| Метод | Описание |
|-------|----------|
| `register(name, factory)` | Регистрация произвольного клиента |
| `registerPdoPg(name, params)` | PostgreSQL через PDO |
| `registerPdoMy(name, params)` | MySQL/MariaDB через PDO |
| `registerHttp(name, config)` | HTTP-клиент (REST API) |
| `get(name)` | Получение клиента по имени |
| `has(name)` | Проверка существования |

### Client

Интерфейс для выполнения запросов:

```php
interface Client
{
    public function select(string $query, ?array $bindValues = null): array;
    public function insert(string $query, ?array $bindValues = null): array;
    public function update(string $query, ?array $bindValues = null): array;
    public function delete(string $query, ?array $bindValues = null): array;
    public function getTransactionManager(): TransactionExecutor;
}
```

### Registry (сгенерированный)

Фабрика для создания маппера. Генерируется для каждого XML-маппера:

```php
// Сгенерированный класс
final class UserRegistry
{
    public static function create(ClientRegistry $clientRegistry): UserMapper
    {
        $dataAccess = new UserDataAccess($clientRegistry);
        $objectConstructor = new UserObjectConstructor();
        return new UserMapper($dataAccess, $objectConstructor);
    }
}
```

### Mapper (сгенерированный)

Основной класс маппинга. Содержит методы для всех операций, описанных в XML:

- Выполнение SQL-запросов
- Привязка параметров (bind)
- Гидрация результатов в сущности
- Каскадные операции для owned-связей

### MapperRegistry

Реестр всех мапперов для Unit of Work:

```php
$mapperRegistry = new MapperRegistry([
    User::class  => fn() => UserRegistry::create($clients),
    Order::class => fn() => OrderRegistry::create($clients),
]);
```

### Unit of Work

Отслеживает изменения сущностей и выполняет их в одной транзакции:

```php
$uow = new UnitOfWork($mapperRegistry, $tx);
$uow->add($newUser);
$uow->persist($existingUser);
$uow->remove($deletedUser);
$uow->flush(); // INSERT → UPDATE → orphanRemoval → DELETE
```

### TransactionExecutor

Управление транзакциями с поддержкой savepoints:

```php
$tx = $client->getTransactionManager();
$tx->beginTransaction();
// ...
$tx->commit();    // или $tx->rollBack();
```

---

## 🔄 Жизненный цикл запроса

### Чтение (SELECT)

```
Приложение                    Archetype
    │                             │
    │  $mapper->getUser(1)        │
    │────────────────────────────▶│
    │                             │
    │              ┌──────────────┤
    │              │ DataAccess:  │
    │              │ bind params  │
    │              │ execute SQL  │
    │              └──────────────┤
    │                             │
    │              ┌──────────────┤
    │              │ ObjectConstr:│
    │              │ create User  │
    │              │ set fields   │
    │              └──────────────┤
    │                             │
    │  User { id:1, ... }         │
    │◀────────────────────────────│
```

1. **Вызов метода** — `$mapper->getUser(1)`
2. **DataAccess** — подстановка параметров, выполнение SQL через Client
3. **ObjectConstructor** — создание объекта, установка значений полей (без рефлексии — через bound closures)
4. **Возврат** — типизированный объект сущности

### Запись через UoW (INSERT/UPDATE/DELETE)

```
Приложение                    UnitOfWork              Mapper
    │                             │                      │
    │  $uow->add($user)          │                      │
    │────────────────────────────▶│                      │
    │  $uow->persist($order)     │                      │
    │────────────────────────────▶│                      │
    │  $uow->flush()             │                      │
    │────────────────────────────▶│                      │
    │                             │  beginTransaction()  │
    │                             │─────────────────────▶│
    │                             │  insertGraph($user)  │
    │                             │─────────────────────▶│
    │                             │  updateGraph($order) │
    │                             │─────────────────────▶│
    │                             │  commit()            │
    │                             │─────────────────────▶│
    │  ✅ Done                    │                      │
    │◀────────────────────────────│                      │
```

1. **Регистрация** — `add()`, `persist()`, `remove()` регистрируют намерения
2. **flush()** — начинает транзакцию
3. **Сортировка** — объекты сортируются по межагрегатному порядку (сгенерирован на этапе codegen)
4. **Выполнение** — INSERT → UPDATE → orphanRemoval → DELETE
5. **Фиксация** — `commit()` при успехе, `rollback()` при ошибке

---

## 📦 Сгенерированные классы

Для каждого XML-маппера генерируются:

| Класс | Назначение |
|-------|------------|
| `{Name}Registry` | Фабрика: `::create($clientRegistry)` |
| `{Name}Mapper` | Логика маппинга, реализует `WriteGraphMapper` |
| `{Name}DataAccess` | Выполнение SQL, привязка параметров |
| `{Name}ObjectConstructor` | Создание и гидрация сущностей |
| `{Name}Repository` | Реализация пользовательского интерфейса (если указан `interface`) |

Дополнительно (если используются):

| Класс | Назначение |
|-------|------------|
| `{Name}Criteria` | Билдер критериев (при `<criteria>`) |
| `{Name}Projection` | Билдер проекций (при `<projection>`) |
| `{Name}Page` | Билдер пагинации (при `<pagination>`) |
| `{Prop}Lazy` | Lazy-обёртка (при `lazy="true"`) |
| `AggregateOrder` | Межагрегатный порядок вставки/удаления |

### Контракт WriteGraphMapper

Ключевой интерфейс, через который UoW работает с мапперами:

```php
interface WriteGraphMapper
{
    public function insertGraph(object $entity): void;
    public function updateGraph(object $entity, ?array $fields = null): void;
    public function deleteGraph(object $entity): void;
    public function removeOrphans(string $relation, iterable $items): void;
    public function extractId(object $entity): mixed;
    public function snapshotEntity(object $entity): array;
    public function supportsFieldUpdate(object $entity): bool;
}
```

> 💡 **Ключевой принцип:** UoW не использует `method_exists`, naming-convention или
> `instanceof`-каскады. Всё проходит через контракт `WriteGraphMapper`, а dispatch
> внутри маппера полностью сгенерирован на этапе codegen.

---

## ⚖️ Data Mapper vs Active Record

| Аспект | Data Mapper (Archetype) | Active Record |
|--------|------------------------|---------------|
| Сущности | Чистые PHP-классы | Наследуют от базового класса ORM |
| SQL | Явный, декларативный | Генерируется автоматически |
| Тестирование | Сущности тестируются без БД | Нужна БД или моки ORM |
| Контроль | Полный контроль над SQL | ORM решает, какой SQL выполнять |
| Сложные запросы | Естественно | Часто требуют обходных путей |
| Кривая обучения | Нужно знать SQL | Быстрый старт без SQL |

---

## 🗺️ Диаграмма компонентов

```
                    ┌─────────────────┐
                    │   XML Mappers   │
                    │  (описание SQL  │
                    │   и маппинга)   │
                    └────────┬────────┘
                             │
                     codegen │ (этап сборки)
                             ▼
          ┌──────────────────────────────────┐
          │      Сгенерированные классы      │
          │                                  │
          │  Registry → Mapper → DataAccess  │
          │              ↓                   │
          │       ObjectConstructor          │
          └──────────────────────────────────┘
                             │
                    рантайм  │
                             ▼
┌──────────────────────────────────────────────┐
│              Runtime-компоненты              │
│                                              │
│  ClientRegistry ─── Client (PDO/HTTP)        │
│       │                                      │
│  MapperRegistry ─── Mapper (сгенерирован)    │
│       │                                      │
│  UnitOfWork ──── TransactionExecutor         │
│       │                                      │
│  SharedIdentityMap / SharedSnapshotMap        │
└──────────────────────────────────────────────┘
```

---

## 🔗 См. также

- [Установка](installation.md) — подробная настройка подключений
- [XML-маппинг](xml-mapping.md) — формат XML-мапперов
- [Unit of Work](unit-of-work.md) — управление персистентностью
- [Главная](../index.md) — навигация по документации
