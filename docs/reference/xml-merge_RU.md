# XML Merge / Override (модульный pipeline)

`xml:merge` нужен для проектов, где XML-мэппинги распределены по модулям, и более поздний модуль должен переопределять более ранний.

Команда делает **семантический merge**, а не text-concat:
- `mapper` по `namespace` (или `interface`, если `namespace` не задан);
- `statement` (`select/insert/update/delete`) по `id`;
- `resultMap` по `id`;
- `sql` fragment по `id`.

## Базовый запуск

```bash
php bin/archetype xml:merge --in path/to/xml
```

Запуск с артефактами:

```bash
php bin/archetype xml:merge \
  --in path/to/xml \
  --out var/merged-xml \
  --report-out var/merged-xml/report.json \
  --json --pretty
```

## Политика override

- одинаковый ключ + одинаковый тип: `last wins` (узел целиком заменяется);
- новый ключ: узел добавляется;
- одинаковый ключ + разный тип: конфликт (`type_mismatch`).

Пример конфликта:
- в одном модуле `select id="getUser"`;
- в другом модуле `update id="getUser"`.

В strict-режиме это ошибка:

```bash
php bin/archetype xml:merge --in path/to/xml --strict
```

## Порядок файлов (ключевой момент)

`xml:merge` использует порядок входных файлов как приоритет:
- файлы читаются в сортировке пути (лексикографически);
- «последний» файл в порядке побеждает при override.

Рекомендация:
- формируй входную директорию/список так, чтобы порядок отражал твою модель модулей (`vendor -> app -> local override`).

## Origin map и дебаг

В отчёте есть `origins`:
- `mapperKey` — какой mapper;
- `kind` — `mapper|statement|resultMap|sql`;
- `id` — ключ узла (если есть);
- `sourceFile` — финальный источник узла после merge.

Это удобно для расследования:
- почему сгенерировался именно такой SQL;
- из какого модуля пришёл конкретный `statement`/`resultMap`.

## Как это связано с `codegen` и `diagnostics`

`codegen` и `diagnostics` уже используют тот же merge-пайплайн внутри:
- сначала merge,
- потом parse/validate/generate.

То есть `xml:merge` — это в первую очередь debug/CI-инструмент:
- посмотреть merged результат явно,
- зафиксировать JSON-артефакт в CI,
- быстро найти конфликт по source files.

## Рекомендованный CI pipeline

Минимальный стабильный порядок:

1. `collect` — собрать XML из модулей в ожидаемом порядке приоритета.
2. `merge` — `php bin/archetype xml:merge --in ... --out ... --report-out ... --json`.
3. `diagnostics` — `php bin/archetype diagnostics --in ... --strict --json`.
4. `codegen` — `php bin/archetype codegen --in ... --out ...`.

Для CI полезно хранить артефакты:
- `xml-merge-report.json`;
- `diagnostics-report.json`.

## Готовый пример (monorepo / modules)

Есть готовый набор в:
- `docs/specs/xml-merge-monorepo/README.md`

Там два сценария:
- `ok` — обычный override (`vendor -> app`).
- `conflict` — преднамеренный type-conflict для проверки strict-политики.
