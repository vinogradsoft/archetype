# 🗂️ Структура проекта

Практический ориентир, как организовать проект с Archetype: где хранить mapper XML, generated-код, тесты и CI-конфигурацию.

---

## 📋 Содержание

1. [Базовая структура](#-базовая-структура)
2. [Где хранить XML-мапперы](#-где-хранить-xml-мапперы)
3. [Где хранить generated-код](#-где-хранить-generated-код)
4. [Тесты и окружение](#-тесты-и-окружение)
5. [CI-пайплайн (quality + e2e)](#-ci-пайплайн-quality--e2e)
6. [Частые ошибки структуры](#-частые-ошибки-структуры)

---

## 📁 Базовая структура

Минимальный рабочий каркас:

```text
project/
├── bin/
│   └── archetype
├── mappers/
│   ├── base/
│   └── overrides/
├── src/
├── tests/
│   ├── Unit/
│   ├── Integration/
│   └── E2E/
├── var/
│   ├── generated/
│   ├── merged-xml/
│   └── cache/
├── composer.json
└── .env.example
```

Что важно:

- `bin/archetype` — единая CLI-точка входа (`codegen`, `diagnostics`, `xml:merge`, `schema`, `seed`, `ci-e2e`).
- `mappers/` — XML source-of-truth для codegen.
- `var/generated/` — сгенерированные классы (обычно вне git).
- `tests/E2E` — E2E-набор для `ci-e2e`.

---

## 🧩 Где хранить XML-мапперы

Рекомендуется держать mapper XML в отдельной директории (`mappers/`), а не в корне проекта.

Причина: `--in <dir>` в tool-командах рекурсивно собирает **все** `*.xml` внутри директории.

Практика:

- `mappers/base` — базовые mapper-файлы;
- `mappers/overrides` — override-слой;
- для merge-артефакта можно использовать `var/merged-xml`.

Примеры:

```bash
php bin/archetype diagnostics --in mappers --strict --json
php bin/archetype xml:merge --in mappers --out var/merged-xml --report-out var/merge-report.json
```

---

## ⚙️ Где хранить generated-код

Технически `codegen` может писать в любую директорию.

Нюанс по коду:

- если не передать `--out`, `CodegenTool` использует `src/` как default output.

Чтобы не смешивать ручной и generated-код, обычно используют явный `--out var/generated`:

```bash
php bin/archetype codegen --in mappers --out var/generated
```

Для автозагрузки generated-классов добавьте mapping в `composer.json` (вариант из текущего репозитория):

```json
{
  "autoload-dev": {
    "psr-0": {
      "": "var/generated/"
    }
  }
}
```

---

## 🧪 Тесты и окружение

Стандартные зоны тестов:

- `tests/Unit` — изолированные проверки;
- `tests/Integration` — codegen/parser/runtime интеграции;
- `tests/E2E` — сценарии с реальными БД.

Скрипты из `composer.json`:

- `composer tests`
- `composer tests-e2e`
- `composer tests-e2e-ci`

`ci-e2e` использует env для БД (`ARCHETYPE_TEST_PG_*`, `ARCHETYPE_TEST_MYSQL_*`) и по умолчанию работает в matrix-режиме PG+MySQL.

---

## 🔁 CI-пайплайн (quality + e2e)

Рабочий минимум для CI:

1. `composer install --no-interaction --prefer-dist`
2. `php bin/archetype diagnostics --in mappers --strict --json`
3. `php ./vendor/bin/phpunit --colors=always tests/Unit`
4. `php ./vendor/bin/phpunit --colors=always tests/Integration`
5. `php bin/archetype ci-e2e --allow-single-db --tests-path tests/E2E`
6. `composer analyse --no-interaction`

В самом репозитории Archetype это реализовано в `.github/workflows/ci.yml` (отдельные `quality` и `e2e` jobs).

---

## ⚠️ Частые ошибки структуры

- Сканировать `--in .` или слишком широкую директорию: в merge/diagnostics попадут лишние XML.
- Не указывать `--out` у `codegen`: generated-файлы поедут в `src/`.
- Держать generated-файлы в git без необходимости: обычно лучше хранить в `var/generated` и исключить из VCS.
- Смешивать базовые мапперы и override без явного порядка файлов: сложнее отлаживать merge-конфликты.

---

## 🔗 См. также

- [Установка](installation.md)
- [CLI Reference](cli-reference.md)
- [XML merge/override](xml-merge.md)
- [E2E DB tests](../tutorials/e2e-db-tests.md)
