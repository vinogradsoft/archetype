# Release / DX

Краткая фиксация release-практики и developer experience.

## 1) Единая CLI-точка
- Используется один вход: `php bin/archetype`.
- Стабильные команды:
  - `codegen`
  - `diagnostics`
  - `schema`
  - `seed`
  - `ci-e2e`
- Проверка версии:
```
php bin/archetype --version
```

## 2) SemVer
- Версия пакета задается в `composer.json` (`version`).
- Правило:
  - `MAJOR`: несовместимые изменения XML/API/CLI контрактов.
  - `MINOR`: обратимо-совместимые фичи.
  - `PATCH`: bugfix без изменения публичного контракта.
- До `1.0.0` любые потенциально ломающие изменения фиксируются явно в changelog и roadmap.

## 3) Changelog
- Используется `CHANGELOG.md` в корне.
- Формат:
  - секция `Unreleased`;
  - далее версии в формате `## [x.y.z] - YYYY-MM-DD`.
- Перед релизом все изменения из `Unreleased` переносятся в новую версию.

## 4) Starter template
- Минимальный стартовый шаблон проекта: `resources/templates/starter/`.
- В шаблоне:
  - `composer.json` (минимальные зависимости + autoload),
  - минимальная доменная модель и repository interface,
  - пример mapper XML.

Быстрый старт на основе шаблона:
```
cp -R resources/templates/starter /path/to/my-app
cd /path/to/my-app
composer install
```
