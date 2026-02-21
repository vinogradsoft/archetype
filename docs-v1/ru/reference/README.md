# 📖 Reference

Технический справочник по устройству Archetype, XML-спецификации, runtime API и CLI-инструментам.

---

## 📋 Содержание

1. [Как читать раздел](#-как-читать-раздел)
2. [Карта Reference](#-карта-reference)
3. [Быстрые ссылки](#-быстрые-ссылки)
4. [Соглашения](#-соглашения)

---

## 🧭 Как читать раздел

Рекомендуемый порядок:

1. [architecture.md](architecture.md)
2. [installation.md](installation.md)
3. [xml-mapping.md](xml-mapping.md)
4. [xml-mapping-reference.md](xml-mapping-reference.md)
5. [configuration.md](configuration.md)
6. [unit-of-work.md](unit-of-work.md)
7. [transactions.md](transactions.md)

После этого переходите к профильным страницам: relations, inheritance, caching, logging, security, schema tools.

---

## 🗺️ Карта Reference

### Архитектура и запуск
- [architecture.md](architecture.md)
- [installation.md](installation.md)
- [configuration.md](configuration.md)

### XML и маппинг
- [xml-mapping.md](xml-mapping.md)
- [xml-mapping-reference.md](xml-mapping-reference.md)
- [result-mapping.md](result-mapping.md)
- [association-mapping.md](association-mapping.md)
- [inheritance-mapping.md](inheritance-mapping.md)
- [embeddables.md](embeddables.md)
- [type-conversion.md](type-conversion.md)

### Персистентность и транзакции
- [unit-of-work.md](unit-of-work.md)
- [identity-map.md](identity-map.md)
- [transactions.md](transactions.md)
- [optimistic-locking.md](optimistic-locking.md)
- [pessimistic-locking.md](pessimistic-locking.md)

### Query API и загрузка
- [query-api.md](query-api.md)
- [dynamic-sql-reference.md](dynamic-sql-reference.md)
- [lazy-loading.md](lazy-loading.md)
- [batch-select.md](batch-select.md)

### Производительность и observability
- [caching.md](caching.md)
- [performance.md](performance.md)
- [logging.md](logging.md)
- [diagnostics.md](diagnostics.md)

### Инструменты и ограничения
- [schema-tools.md](schema-tools.md)
- [cli-reference.md](cli-reference.md)
- [xml-merge.md](xml-merge.md)
- [project-structure.md](project-structure.md)
- [release-dx.md](release-dx.md)
- [faq.md](faq.md)
- [events-dispatcher.md](events-dispatcher.md)
- [security.md](security.md)
- [limitations.md](limitations.md)

---

## ⚡ Быстрые ссылки

- [Конфигурация ClientRegistry](configuration.md)
- [XML-атрибуты select/bulk/upsert/policies](xml-mapping-reference.md)
- [UnitOfWork + FlushOptions](unit-of-work.md)
- [Result cache `cacheTtl`](caching.md)
- [Trace/slow hooks и bind redaction](logging.md)
- [Lifecycle events и PSR bridge](events-dispatcher.md)
- [FAQ: типовые ошибки и конфликты](faq.md)
- [SQL safety, `${...}` и secret fields](security.md)

---

## 📐 Соглашения

- `mapper` - XML-файл с описанием namespace/resultMap/statements.
- `statement` - один `select/insert/update/delete` в mapper.
- `client` - подключение из `ClientRegistry`.
- `bind` - значения параметров для `#{...}`.
- Примеры CLI используют `php bin/archetype ...`.
- Если поведение в примере и в коде расходится, источником истины считается `src/*`.
