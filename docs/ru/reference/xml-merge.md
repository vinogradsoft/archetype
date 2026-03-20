# 🔀 XML merge/override

`xml:merge` объединяет несколько mapper XML в итоговый набор с override-семантикой: для одинаковых сущностей действует правило "последний wins", для несовместимых типов фиксируется конфликт.

---

## 📋 Содержание

1. [Когда использовать](#-когда-использовать)
2. [CLI: xml:merge](#-cli-xmlmerge)
3. [Алгоритм merge](#-алгоритм-merge)
4. [Конфликты и strict-режим](#-конфликты-и-strict-режим)
5. [JSON-отчёт и origins](#-json-отчёт-и-origins)
6. [Безопасность и ограничения](#-безопасность-и-ограничения)
7. [Как это связано с codegen/diagnostics](#-как-это-связано-с-codegendiagnostics)

---

## 🎯 Когда использовать

Типовые сценарии:

- базовые мапперы из пакета + локальные override в приложении;
- monorepo с несколькими источниками mapper XML;
- сборка merge-артефакта для CI/аудита перед генерацией.

---

## 🖥️ CLI: xml:merge

```bash
php bin/archetype xml:merge --in mappers/ --out var/merged-xml
```

### Готовый пример (fixtures)

В репозитории есть воспроизводимый пример override-конфигурации и конфликтов:

- OK: `docs-v1/specs/xml-merge-monorepo/ok`
- Conflict: `docs-v1/specs/xml-merge-monorepo/conflict`

OK case:

```bash
php bin/archetype xml:merge \
  --in docs-v1/specs/xml-merge-monorepo/ok \
  --out var/merged-xml/ok \
  --report-out var/merged-xml/ok/report.json \
  --json --pretty
```

Затем можно валидировать/генерировать уже merged XML:

```bash
php bin/archetype diagnostics --in var/merged-xml/ok --strict --json --pretty
php bin/archetype codegen --in var/merged-xml/ok --out var/generated/xml-merge-ok
```

Conflict case:

```bash
php bin/archetype xml:merge --in docs-v1/specs/xml-merge-monorepo/conflict --strict
```

### Опции

| Опция | Описание |
|------|----------|
| `--in <path>` | XML-файл или директория (обязательно) |
| `--out <dir>` | Куда писать merged XML |
| `--report-out <file>` | Куда писать JSON-отчёт |
| `--list` | Печатать пути записанных merged-файлов |
| `--strict` | Возвращать ошибку при конфликтах merge |
| `--json` | Печатать JSON-результат в stdout |
| `--pretty` | Pretty-print JSON |

### Примеры

```bash
php bin/archetype xml:merge --in mappers --json --pretty
php bin/archetype xml:merge --in mappers --out var/merged --report-out var/merge-report.json --strict
```

---

## ⚙️ Алгоритм merge

### 1. Сбор входных файлов

- Если `--in` указывает на файл: берётся один XML.
- Если `--in` указывает на директорию: рекурсивно собираются `*.xml`, путь нормализуется через `realpath`, список сортируется.

### 2. Группировка по mapper key

`mapperKey` выбирается в порядке:

1. `mapper@namespace` (если не пустой)
2. `mapper@interface` (если namespace пустой)
3. путь файла

Все файлы с одинаковым `mapperKey` сливаются в один итоговый mapper.

### 3. Root-атрибуты

Атрибуты `<mapper ...>` копируются по правилу last wins (последний файл переписывает предыдущие значения).

### 4. Merge дочерних узлов

Сервис индексирует только узлы с `id` следующих типов:

- statements: `<select|insert|update|delete id="...">` (kind: `statement`, type: тег statement)
- `<resultMap id="...">` (kind: `resultMap`)
- `<sql id="...">` (kind: `sql`)

Правила:

- новый `kind+id` -> узел добавляется;
- тот же `kind+id` и тот же `type` -> узел заменяется (last wins);
- тот же `kind+id`, но другой `type` -> фиксируется конфликт, текущий узел остаётся без замены.

Узлы вне этого набора (или без `id`) добавляются как есть, без дедупликации.

---

## ⚠️ Конфликты и strict-режим

Тип конфликта:

- `type_mismatch` (например, сначала `select id="syncRow"`, потом `update id="syncRow"` в том же mapper key).

По умолчанию `xml:merge` не падает от конфликтов: возвращает результат со статусом `conflict`.

`--strict`:

- после merge, если есть конфликты, команда завершается ошибкой (exit code `2`);
- при этом артефакты `--out`/`--report-out` уже могут быть записаны.

---

## 📦 JSON-отчёт и origins

`--json` (stdout) и `--report-out` (файл) используют `XmlMergeResult::toReportArray()`.

Основные поля:

- `input.path/files/count`
- `merged.mappers/count/writtenFiles/outDir`
- `conflicts[]` (включая `mergeKey`, `currentFile`, `incomingFile`, `message`)
- `origins[]` (`mapperKey`, `kind`, `id`, `sourceFile`)
- `status` = `ok|conflict`

`origins` показывают источник последней версии сущности (`mapper`, `statement`, `resultMap`, `sql`).

---

## 🛡️ Безопасность и ограничения

- Запрещён `DOCTYPE` в mapper XML.
- Используется парсинг с `LIBXML_NONET` (без сетевых загрузок).
- Есть revalidation файла перед загрузкой (проверка `dev+ino+sha256`) против TOCTOU-подмен.
- Размер XML ограничен (`ARCHETYPE_MAPPER_MAX_XML_BYTES`, по умолчанию `10 MiB`).
- Для директории входа запрещён выход за root через symlink (`XML file escapes input root via symlink`).

---

## 🔧 Как это связано с codegen/diagnostics

`codegen` и `diagnostics` при работе с `--in <dir>` используют merge internally перед парсингом mapper:

- конфликт типов в merge прерывает команду;
- override с тем же `kind+id+type` корректно заменяет базовый узел.

То есть `xml:merge` можно использовать как отдельный инструмент, но та же merge-модель уже встроена в pipeline `codegen/diagnostics`.

---

## 🔗 См. также

- [CLI reference](cli-reference.md)
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md)
- [Диагностика](diagnostics.md)
