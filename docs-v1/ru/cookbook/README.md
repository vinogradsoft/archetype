# 🍳 Cookbook

Прикладные рецепты для типовых задач в реальном проекте.

---

## 📋 Содержание

1. [Как пользоваться cookbook](#-как-пользоваться-cookbook)
2. [Карта рецептов](#-карта-рецептов)
3. [Быстрые входы](#-быстрые-входы)

---

## 🧭 Как пользоваться cookbook

- Ищите задачу по симптомам (например, "нужен read-after-write", "нужен partial update").
- Берите минимальный пример и адаптируйте под свой mapper/client.
- После внедрения сверяйтесь с Reference для ограничений и edge cases.

---

## 🗺️ Карта рецептов

### Маппинг и преобразования
- [custom-converters.md](custom-converters.md)
- [custom-collections.md](custom-collections.md)
- [partial-updates.md](partial-updates.md)

### Политики доступа к данным
- [soft-deletes.md](soft-deletes.md)
- [multi-tenancy.md](multi-tenancy.md)
- [audit-logging.md](audit-logging.md)

### Инфраструктура и интеграции
- [read-replicas.md](read-replicas.md)
- [http-transport.md](http-transport.md)
- [integration-laravel.md](integration-laravel.md)
- [integration-symfony.md](integration-symfony.md)

### Качество и миграция
- [testing.md](testing.md)
- [migration-from-doctrine.md](migration-from-doctrine.md)

---

## ⚡ Быстрые входы

- Нужен soft-delete policy: [soft-deletes.md](soft-deletes.md)
- Нужен routing primary/replica: [read-replicas.md](read-replicas.md)
- Нужны update только по изменённым полям: [partial-updates.md](partial-updates.md)
- Нужны кастомные value objects: [custom-converters.md](custom-converters.md)

---

## 🔗 См. также

- [Reference](../reference/README.md)
- [Tutorials](../tutorials/README.md)
- [Главная](../index.md)
