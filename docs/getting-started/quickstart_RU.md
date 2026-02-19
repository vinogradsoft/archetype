# Quickstart (RU)

Минимальный путь «поднять маппер и сделать select».

## 1) XML
Стартовый шаблон можно взять из `resources/templates/xml`.
Например: `resources/templates/xml/boilerplate-assigned.xml`.
Шаблоны уже содержат `xsi:noNamespaceSchemaLocation` для IDE autocomplete.

Если нужен минимальный каркас проекта целиком, используйте
`resources/templates/starter/`.

## 2) Генерация
```
php bin/archetype codegen --in <path/to/mapper.xml> --out var/generated
```

## 3) Использование
Подключите сгенерированные классы и используйте маппер/репозиторий напрямую или через UoW.

## 4) Дальше
- Спека XML: `docs/reference/xml-spec-v1.md`
- UoW: `docs/design/uow-design_RU.md`
- E2E и окружение: `docs/guide/e2e-db-tests_RU.md`
