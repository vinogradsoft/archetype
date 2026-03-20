# 🏗️ Архитектура

Как устроен Archetype: codegen-этап, runtime-компоненты и поток выполнения запросов.

---

## 📋 Содержание

1. [Ключевая идея](#-ключевая-идея)
2. [Когда это важно](#-когда-это-важно)
3. [Слои системы](#-слои-системы)
4. [Runtime-компоненты](#-runtime-компоненты)
5. [Жизненный цикл SELECT](#-жизненный-цикл-select)
6. [Жизненный цикл записи через UoW](#-жизненный-цикл-записи-через-uow)
7. [Заметки по безопасности](#-заметки-по-безопасности)
8. [Data Mapper vs Active Record](#-data-mapper-vs-active-record)

---

## 🎯 Ключевая идея

Archetype разделяет работу на два этапа:

| Этап | Что происходит |
|------|----------------|
| Codegen | Парсинг XML, валидация, генерация PHP-классов |
| Runtime | Вызов сгенерированных классов + минимальные helper-утилиты |

В рантайме нет повторного парсинга XML. SQL задаётся явно в mapper-файлах.

---

## 🧭 Когда это важно

Эта страница нужна, когда вы пытаетесь ответить на вопросы уровня “как оно работает”:

- Где заканчивается codegen и начинается runtime.
- Что именно является “источником правды”: XML, сгенерированный код, настройки `ClientRegistry`.
- Почему какие-то ошибки возникают на этапе `diagnostics/codegen`, а какие-то только в runtime.
- Почему некоторые фичи (batch/lazy/owned/orphanRemoval) имеют строгие ограничения.

Если вам нужно просто “как написать маппинг” или “какую опцию включить”, обычно достаточно соответствующих страниц reference/tutorial/cookbook.

---

## 🧱 Слои системы

```text
XML mapper -> Parser/IR -> Codegen -> Generated PHP classes -> Runtime
```

### Что откуда берётся

```text
Вы создаёте:                  Archetype генерирует:            Вы используете в коде:
──────────────────────        ─────────────────────────        ──────────────────────────
User.php         (сущность)   UserDataAccess.php               $mapper->getUser(42)
UserRepository.php (интерф.)  UserMapper.php                   $mapper->getAllUsers()
user.xml         (маппер)     UserObjectConstructor.php         $uow->add($user)
                              UserRegistry.php                  $uow->flush()
```

Правило: **поменяли XML → перезапустите `codegen`**. Без этого сгенерированный код не обновится.

Ошибки делятся на два класса:
- **Build-time** (при `codegen`/`diagnostics`): ошибки маппинга, несовместимые опции, невалидный SQL.
- **Runtime**: ошибки соединения, capability-guard, deadlock, optimistic lock conflict.

### Build-time (codegen)
- `MapperXmlParser` валидирует XML и собирает IR.
- Генераторы создают `*Registry`, `*Mapper`, `*DataAccess`, `*ObjectConstructor` и вспомогательные классы.
 - `xml:merge` (опционально) позволяет собрать несколько XML в один с override-семантикой перед codegen/diagnostics.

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
5. При ошибке - rollback.
6. Retry (если включен `RetryPolicy`) применяется только когда UoW сам управляет транзакцией (`FlushOptions::perFlush()`).

---

## 🔒 Заметки по безопасности

### Безопасность на уровне фич, а не “после”

Archetype пытается превращать рискованные места в:
- явные опции (`--hook-policy`, `--manual-strict`, `--idempotent-strict`, `QueryLoggerPolicy`, `host_allowlist`, `strict_dns_resolution`),
- или в ограничения парсера/генератора (нельзя сочетать несовместимые режимы, нельзя “скрыть” опасную комбинацию).

Практика: для production/CI включайте строгие политики там, где это уместно (schema apply, хуки, логирование bind-значений, HTTP endpoint validation, мульти-тенантность).

### Text substitution и SQL

SQL в Archetype задается явно, но существуют механизмы, которые влияют на текст SQL.
Если вы используете text substitution, относитесь к нему как к потенциально опасному месту: оно может превратить “безопасный” маппинг в SQL-инъекцию при неправильной эксплуатации.

### Производительность как фактор безопасности

Неконтролируемые `lazy` и N+1 могут стать DoS по нагрузке даже при корректном SQL.
Для списков используйте `batch="true"` или JOIN, и всегда измеряйте.

См. также:
- [Безопасность](security.md)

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
