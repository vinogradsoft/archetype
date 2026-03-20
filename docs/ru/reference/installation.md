# 📦 Установка и первый запуск

Минимальная установка Archetype и базовый bootstrap проекта.

---

## 📋 Содержание

1. [Требования](#-требования)
2. [Установка через Composer](#-установка-через-composer)
3. [Минимальный bootstrap ClientRegistry](#-минимальный-bootstrap-clientregistry)
4. [Генерация кода](#-генерация-кода)
5. [Автозагрузка сгенерированных классов](#-автозагрузка-сгенерированных-классов)
6. [Рекомендуемая структура проекта](#-рекомендуемая-структура-проекта)
7. [Что дальше](#-что-дальше)

---

## 📋 Требования

| Компонент | Статус |
|----------|--------|
| PHP `>= 8.4` | обязательно |
| `ext-curl` | обязательно |
| `ext-pdo` | обязательно |
| `ext-zend-opcache` | обязательно |
| `ext-pdo_pgsql` | если используете PostgreSQL |
| `ext-pdo_mysql` | если используете MySQL/MariaDB |
| Composer `>= 2` | обязательно |

---

## 📥 Установка через Composer

```bash
composer require vinogradsoft/archetype
```

Проверка CLI:

```bash
php bin/archetype --help
```

---

## 🔌 Минимальный bootstrap ClientRegistry

### PostgreSQL

```php
use Archetype\Database\ClientRegistry;

$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'postgres',
    'password' => 'secret',
]);

$client = $clients->get('default');
```

### MySQL/MariaDB

```php
$clients->registerPdoMy('default', [
    'host' => '127.0.0.1',
    'dbname' => 'myapp',
    'username' => 'root',
    'password' => 'secret',
]);
```

### HTTP-клиент

```php
$clients->registerHttp('api', [
    'base_uri' => 'https://api.example.com',
    'headers' => ['Accept' => 'application/json'],
]);
```

Детальная конфигурация параметров (`statement_cache_size`, `returning_mode`, OAuth, read/write split и т.д.) вынесена в [⚙️ Расширенная конфигурация](configuration.md).

---

## ⚙️ Генерация кода

Базовый запуск codegen:

```bash
php bin/archetype codegen --in mappers/ --out var/generated
```

Обычно это выполняют в CI/CD после обновления XML-мапперов.

---

## 🧩 Автозагрузка сгенерированных классов

Простой рабочий вариант (как в этом репозитории) - добавить `PSR-0`-autoload для `var/generated`:

```json
{
  "autoload-dev": {
    "psr-0": {
      "": "var/generated/"
    }
  }
}
```

Затем обновить autoload:

```bash
composer dump-autoload
```

---

## 📁 Рекомендуемая структура проекта

```text
project/
├── mappers/                # XML mapper-файлы
├── src/                    # доменная модель и приложение
├── var/generated/          # сгенерированные классы
├── tests/
├── composer.json
└── .gitignore
```

`var/generated/` обычно добавляют в `.gitignore`.

---

## ➡️ Что дальше

1. Настройте XML-маппер: [📝 XML-маппинг (основы)](xml-mapping.md).
2. Посмотрите полную спецификацию атрибутов: [📖 XML-маппинг — полная спецификация](xml-mapping-reference.md).
3. Для runtime-параметров и подключений: [⚙️ Расширенная конфигурация](configuration.md).

---

## 🔗 См. также

- [Архитектура](architecture.md)
- [CLI Reference](cli-reference.md)
- [Быстрый старт (tutorial)](../tutorials/getting-started.md)
- [Главная](../index.md)
