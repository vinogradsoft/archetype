# 🚀 Archetype — Data Mapper для PHP 8.4+

**Archetype** — это высокопроизводительный Data Mapper с декларативным XML-маппингом и генерацией кода.
Вы описываете SQL и маппинг в XML, а Archetype генерирует оптимизированные PHP-классы без рефлексии в рантайме.

---

## 📋 Содержание

1. [Почему Archetype?](#-почему-archetype)
2. [Быстрый старт](#-быстрый-старт)
3. [Разделы документации](#-разделы-документации)
4. [Быстрые ссылки](#-быстрые-ссылки)

---

## 🎯 Почему Archetype?

| Свойство | Описание |
|----------|----------|
| **Декларативный SQL** | Вы пишете SQL руками — полный контроль над запросами |
| **Генерация кода** | XML компилируется в PHP-классы на этапе сборки, не в рантайме |
| **Чистые сущности** | Никаких аннотаций, атрибутов или базовых классов в ваших доменных объектах |
| **Высокая производительность** | Нет рефлексии в рантайме, нет прокси — только нативный PHP-код |
| **Unit of Work** | Явное управление изменениями с транзакциями и retry-политикой |
| **PHP 8.4+** | Использует все возможности современного PHP |

---

## ⚡ Быстрый старт

```bash
# 1. Установка
composer require vinogradsoft/archetype

# 2. Генерация классов из XML-маппера
php bin/archetype codegen --in path/to/mapper.xml --out var/generated

# 3. Использование
```

```php
use Archetype\Database\ClientRegistry;

// Подключение к БД
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host'     => '127.0.0.1',
    'dbname'   => 'myapp',
    'username' => 'app',
    'password' => 'secret',
]);

// Маппер готов к работе
$userMapper = UserRegistry::create($clients);
$user = $userMapper->getUser(1);
```

> 📖 Полное руководство: [Быстрый старт](tutorials/getting-started.md)

---

## 📚 Разделы документации

### 🎓 [Tutorials — Обучение](tutorials/README.md)

Пошаговые руководства от установки до первого рабочего приложения.

| Руководство | Описание |
|-------------|----------|
| [Быстрый старт](tutorials/getting-started.md) | Установка и первый маппер за 5 минут |
| [Первое CRUD-приложение](tutorials/first-crud.md) | Полный цикл: создание, чтение, обновление, удаление |
| [Работа с отношениями](tutorials/working-with-relations.md) | One-to-One, One-to-Many, Many-to-Many |
| [Unit of Work](tutorials/using-unit-of-work.md) | Управление изменениями и транзакции |

### 📖 [Reference — Справочник](reference/README.md)

Полная техническая документация по всем компонентам.

| Раздел | Описание |
|--------|----------|
| [Архитектура](reference/architecture.md) | Принципы проектирования и компоненты |
| [Установка](reference/installation.md) | Требования, настройка подключений |
| [XML-маппинг](reference/xml-mapping.md) | Основы декларативного маппинга |
| [Unit of Work](reference/unit-of-work.md) | API персистентности |
| [Транзакции](reference/transactions.md) | TransactionExecutor, retry, savepoints |
| [CLI-команды](reference/cli-reference.md) | codegen, diagnostics, schema, seed, ci-e2e |

### 🍳 [Cookbook — Рецепты](cookbook/README.md)

Практические решения типовых задач.

| Рецепт | Описание |
|--------|----------|
| [Кастомные конвертеры](cookbook/custom-converters.md) | UUID, Money, DateTime, JSON |
| [Частичные обновления](cookbook/partial-updates.md) | Обновление отдельных полей |
| [Тестирование](cookbook/testing.md) | Unit-тесты и интеграционные тесты |
| [Миграция с Doctrine](cookbook/migration-from-doctrine.md) | Пошаговый переход |

---

## 🔗 Быстрые ссылки

- 📖 [Быстрый старт](tutorials/getting-started.md) — начните здесь
- 🏗️ [Архитектура](reference/architecture.md) — как устроен Archetype
- 📝 [XML-маппинг](reference/xml-mapping.md) — основы маппинга
- 💾 [Unit of Work](reference/unit-of-work.md) — персистентность
- 📋 [Roadmap документации](ROADMAP.md) — план развития

---

## 📦 Требования

- **PHP** >= 8.4
- **ext-pdo** (PostgreSQL или MySQL)
- **Composer** для установки

---

## 📄 Лицензия

MIT License. Подробнее в файле `LICENSE`.
