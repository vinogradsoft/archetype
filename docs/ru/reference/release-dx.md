# 🚀 Release / DX

Практика релизов и developer workflow для текущей ветки Archetype.

---

## 📋 Содержание

1. [Версия и SemVer](#-версия-и-semver)
2. [Changelog-процесс](#-changelog-процесс)
3. [Что проверять перед релизом](#-что-проверять-перед-релизом)
4. [Обновление в consumer-проекте](#-обновление-в-consumer-проекте)
5. [Политика совместимости](#-политика-совместимости)

---

## 🔢 Версия и SemVer

Источник версии пакета:

- `composer.json` -> поле `version`.

CLI-версия (`php bin/archetype --version`) берётся из этого же поля.

Текущая базовая версия в репозитории: `0.0.1`.

Правило версионирования:

- `MAJOR` — несовместимые изменения публичных контрактов;
- `MINOR` — новые возможности без поломки контракта;
- `PATCH` — фиксы без изменения контракта.

---

## 📝 Changelog-процесс

В проекте используется `CHANGELOG.md` (Keep a Changelog + SemVer).

Базовый цикл:

1. Все новые изменения сначала идут в `## [Unreleased]`.
2. Перед релизом изменения из `Unreleased` переносятся в новую секцию `## [x.y.z] - YYYY-MM-DD`.
3. После релиза `Unreleased` остаётся пустой/под новую итерацию.

---

## ✅ Что проверять перед релизом

Минимальный gate соответствует текущему CI (`.github/workflows/ci.yml`):

1. `composer validate --strict --no-check-lock`
2. `composer install --no-interaction --prefer-dist --no-progress`
3. `composer tests-security-hook-contract --no-interaction`
4. `composer tests-security-contract --no-interaction`
5. `php ./vendor/bin/phpunit --colors=always tests/Unit`
6. `php ./vendor/bin/phpunit --colors=always tests/Integration`
7. `php bin/archetype diagnostics --in tests/fixtures/xml/e2e --strict --json`
8. `composer analyse --no-interaction`
9. `composer audit --no-interaction --format=plain`
10. E2E-этап: `php bin/archetype ci-e2e --allow-single-db --tests-path tests/E2E`

Для локального полного прогона можно использовать и `composer tests`.

---

## 🔄 Обновление в consumer-проекте

Рекомендуемый порядок после обновления версии Archetype:

1. Обновить зависимости (`composer update` / целевой пакет).
2. Проверить мапперы:

```bash
php bin/archetype diagnostics --in mappers --strict --json
```

3. Перегенерировать код:

```bash
php bin/archetype codegen --in mappers --out var/generated
```

4. Прогнать тесты проекта (минимум unit/integration + e2e, если используются).
5. При multi-source XML сначала сделать merge:

```bash
php bin/archetype xml:merge --in mappers --out var/merged-xml --report-out var/merge-report.json --strict
```

---

## 🧭 Политика совместимости

- Документация `docs-v1` описывает только текущие рабочие контракты версии.
- Для `@internal` компонентов в коде явно указано: BC-гарантии до `v2` не даются.
- Для внешнего пользовательского API ориентир — SemVer + `CHANGELOG.md`.

---

## 🔗 См. также

- [CLI Reference](cli-reference.md)
- [Структура проекта](project-structure.md)
- [XML merge/override](xml-merge.md)
- [Установка](installation.md)
