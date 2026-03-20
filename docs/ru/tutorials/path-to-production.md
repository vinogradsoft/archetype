# ✅ Путь в прод (checklist)

Короткий чеклист, чтобы довести Archetype-интеграцию до production-ready состояния: валидация мапперов, транзакции, логирование, schema-tools и границы поведения.

---

## 📋 Содержание

1. [Базовый baseline](#-базовый-baseline)
2. [Валидация перед деплоем](#-валидация-перед-деплоем)
3. [Транзакции и flush](#-транзакции-и-flush)
4. [Observability](#-observability)
5. [Безопасность](#-безопасность)
6. [Schema-tools](#-schema-tools)
7. [Проверка ограничений](#-проверка-ограничений)

---

## 🧱 Базовый baseline

- Мапперы лежат в одном месте (например `mappers/`).
- Codegen генерирует код в одну директорию (например `var/generated/`).
- В проекте есть единый `ClientRegistry`, `MapperRegistry`, `UnitOfWork`, `EntityManager`.

См. также:
- [CLI-команды](../reference/cli-reference.md)
- [Установка и первый запуск](../reference/installation.md)

---

## 🩺 Валидация перед деплоем

1. Запускайте `diagnostics` на CI:

```bash
php bin/archetype diagnostics --in mappers/ --strict
```

2. Если в CI нет БД, минимум делайте parse-only:

```bash
php bin/archetype diagnostics --in mappers/ --no-sql --strict
```

3. Для детального отчёта используйте JSON:

```bash
php bin/archetype diagnostics --in mappers/ --strict --json > diagnostics.json
```

См. также:
- [Диагностика и валидация](../reference/diagnostics.md)

---

## 🔒 Транзакции и flush

- Если вы полагаетесь на атомарность бизнес-операции, используйте транзакционный путь: `UnitOfWork->transactional(...)` или `flush()` с транзакцией (по умолчанию).
- Если подключён нетранзакционный client (например HTTP), транзакционные сценарии будут падать: это нужно поймать ещё на этапе архитектуры и тестов.

См. также:
- [Unit of Work](../reference/unit-of-work.md)
- [Транзакции](../reference/transactions.md)

---

## 📊 Observability

- В dev можно логировать bind целиком (так проще дебажить SQL).
- В prod используйте безопасный режим с bind redaction + policy-check.
- Добавьте алерты/дашборды на slow queries и N+1 (если используете детекторы).

См. также:
- [SQL-логирование и метрики](../reference/logging.md)
- [Batch-select и N+1](../reference/batch-select.md)

---

## 🛡️ Безопасность

- Все данные пользователя передавайте через `#{...}`.
- `${...}` используйте только для SQL-структуры и только в режиме `identifier` (или через allowlist-хелперы).
- Для production-логов включайте bind redaction.

См. также:
- [Безопасность](../reference/security.md)

---

## 🗄️ Schema-tools

- Если вы используете schema-tools, закрепите процесс экспорта baseline схемы.
- Для изменений используйте `diff/plan`.
- Выполняйте `apply` в контролируемом окружении.

См. также:
- [Инструменты работы со схемой](../reference/schema-tools.md)

---

## 📌 Проверка ограничений

Перед релизом важно честно свериться с границами текущей версии:
- `cacheTtl` не работает со `stream` и с `lock`,
- `stream/readOnly/noIdentity` не поддерживают relations в `resultMap`,
- bulk/upsert/returning зависят от capability конкретного клиента/БД,
- `withTransaction` на нескольких клиентах не является 2PC (возможен partial commit).

См. также:
- [Ограничения](../reference/limitations.md)
- [FAQ](../reference/faq.md)

---

## 🔗 Что дальше

- Вернитесь в [Tutorials](README.md) и пройдите “минимальный путь”.
- Для реальных сценариев (soft delete, multi-tenancy, partial updates) откройте [Cookbook](../cookbook/README.md).
