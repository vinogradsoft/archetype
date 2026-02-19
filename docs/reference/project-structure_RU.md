# Стандартная структура проекта

Ниже — ориентир, как организован репозиторий, и где искать ключевые вещи.

## Директории
- `bin/` — единая CLI‑точка входа `bin/archetype` (команды: `codegen`, `diagnostics`, `xml:merge`, `schema`, `seed`, `ci-e2e`).
- `src/` — код библиотечных компонентов (Codegen, Mapper, Database, Runtime, Tool).
- `resources/templates/` — минимальные XML‑шаблоны для старта.
- `resources/xsd/` — XSD для IDE autocomplete (не runtime-валидация).
- `resources/templates/starter/` — минимальный каркас проекта (composer + entity + repository + mapper XML).
- `docs/` — спецификации и дизайн‑доки.
- `tests/` — unit/integration/E2E + fixtures.
- `var/` — сгенерированный код/кеш (gitignored).
- `__dev/` — локальные примеры/бенчи (gitignored, ведутся в отдельном репо).

## Примечания
- XML‑примеры для документации синхронизируются с `tests/fixtures/xml/examples`.
- E2E‑тесты живут в `tests/E2E` и запускаются отдельной CLI-командой.
- Примеры и бенчмарки в основной репозиторий не входят.
