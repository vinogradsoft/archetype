# 🏗️ Архитектура

Как устроен Archetype: codegen-этап, runtime-компоненты и поток выполнения запросов.

---

## 📋 Содержание

1. [Ключевая идея](#-ключевая-идея)
2. [Слои системы](#-слои-системы)
3. [Runtime-компоненты](#-runtime-компоненты)
4. [Жизненный цикл SELECT](#-жизненный-цикл-select)
5. [Жизненный цикл записи через UoW](#-жизненный-цикл-записи-через-uow)
6. [Data Mapper vs Active Record](#-data-mapper-vs-active-record)

---

## 🎯 Ключевая идея

Archetype разделяет работу на два этапа:

| Этап | Что происходит |
|------|----------------|
| Codegen | Парсинг XML, валидация, генерация PHP-классов |
| Runtime | Вызов сгенерированных классов + минимальные helper-утилиты |

В рантайме нет повторного парсинга XML. SQL задаётся явно в mapper-файлах.

---

## 🧱 Слои системы

```text
XML mapper -> Parser/IR -> Codegen -> Generated PHP classes -> Runtime
```

### Build-time (codegen)
- `MapperXmlParser` валидирует XML и собирает IR.
- Генераторы создают `*Registry`, `*Mapper`, `*DataAccess`, `*ObjectConstructor` и вспомогательные классы.

### Runtime
- Приложение работает с уже сгенерированными классами.
- Доступ к БД/HTTP идёт через `ClientRegistry` и `Client`.
- Транзакции управляются через `TransactionExecutor`.

---

## 🧩 Runtime-компоненты

### ClientRegistry

Регистрирует и лениво создаёт клиентов:
- PDO (`registerPdoPg`, `registerPdoMy`)
- HTTP (`registerHttp`)
- read/write split (`registerReadWrite`)
- multi-client транзакции (`withTransaction`)

### Сгенерированные классы mapper-а

Для каждого mapper обычно генерируются:
- `{Name}Registry` - фабрика mapper-а,
- `{Name}Mapper` - публичные методы операций,
- `{Name}DataAccess` - SQL/bind и вызовы client-а,
- `{Name}ObjectConstructor` - гидрация row -> object.

### MapperRegistry и UnitOfWork

- `MapperRegistry` связывает тип сущности с write-graph mapper-ом.
- `UnitOfWork` управляет очередью изменений (`add/persist/remove`) и flush-пайплайном.
- Порядок `flushOperations`: `INSERT -> UPDATE -> orphanRemoval -> DELETE`.

### Identity/Snapshot

- `SharedIdentityMap` - повторное использование уже загруженных сущностей.
- `SharedSnapshotMap` - снимки для diff/markDirty и частичных update.

---

## 🔍 Жизненный цикл SELECT

1. Приложение вызывает метод сгенерированного mapper-а.
2. `DataAccess` подготавливает SQL и bind-параметры.
3. `Client` выполняет запрос.
4. `ObjectConstructor` строит сущность по `resultMap`.
5. Возвращается типизированный результат (объект/список/stream - по настройке statement).

---

## ✍️ Жизненный цикл записи через UoW

1. Вы регистрируете намерения (`add`, `persist`, `remove`).
2. `flush()` собирает операции и (по `FlushOptions`) решает границы транзакции.
3. `UnitOfWork` вызывает write-методы сгенерированных mapper-ов.
4. При успехе фиксируются snapshots/identity, очередь очищается.
5. При ошибке - rollback и (при настроенном `RetryPolicy`) повтор.

---

## ⚖️ Data Mapper vs Active Record

| Аспект | Archetype (Data Mapper) | Active Record |
|--------|-------------------------|---------------|
| Сущности | Чистые PHP-классы | Модель связана с ORM-базовым классом |
| SQL | Явно в XML | Часто строится ORM-движком |
| Граница слоёв | Домен и доступ к данным разделены | Часто смешаны |
| Производительность | Сгенерированный код, без runtime XML-парсинга | Зависит от ORM-метаданных и стратегии |

---

## 🔗 См. также

- [Установка](installation.md)
- [XML-маппинг](xml-mapping.md)
- [Unit of Work](unit-of-work.md)
- [Транзакции](transactions.md)
- [Главная](../index.md)
