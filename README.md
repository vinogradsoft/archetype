# Archetype 🇷🇺
[![CI](https://github.com/vinogradsoft/archetype/actions/workflows/ci.yml/badge.svg)](https://github.com/vinogradsoft/archetype/actions/workflows/ci.yml)
### ORM (DataMapper)
Установка
---------

Предпочтительный способ установки - через [composer](http://getcomposer.org/download/).

Запустите команду

```
composer require vinogradsoft/archetype
```

Интеграционные примеры/Smoke
----------------------------
Smoke-сценарии и runnable-примеры вынесены в отдельный репозиторий `archetype-examples`.
Там же находятся инструкции по генерации, schema/seed и запуску.

E2E DB tests
------------
Real database integration tests live in `tests/E2E/DbE2eCrudTest.php`.
See `docs/guide/e2e-db-tests.md` and `.env.example` for required environment variables.
RU: `docs/guide/e2e-db-tests_RU.md`.
Run them explicitly via `composer tests-e2e`.

SQL logging
-----------
PDO logging hook signature and example: `docs/reference/sql-logging.md`.
RU: `docs/reference/sql-logging_RU.md`.

Benchmarks
----------
General comparative benchmarks still live in the separate `archetype-examples` repo.
This repo also contains local L2 hardening benchmarks in `benchmarks/bench-l2.php`
plus a small regression gate in `benchmarks/perf-l2-guard.php`.

Examples
--------
Runnable examples are maintained in a separate repo. Locally, you can keep them under `__dev/examples` (gitignored).

CLI
---
Unified CLI entrypoint: `php bin/archetype <command>`.
Composer exposes it as `vendor/bin/archetype`.

The same entrypoints are available as service classes:
`Archetype\Tool\CodegenTool`, `Archetype\Tool\DiagnosticsTool`,
`Archetype\Tool\SchemaTool`, `Archetype\Tool\SeedTool`, `Archetype\Tool\CiE2eTool`.

Example (programmatic call):

```php
<?php
require 'vendor/autoload.php';

use Archetype\Tool\CodegenTool;
use Archetype\Tool\CodegenOptions;

$result = (new CodegenTool())->execute(new CodegenOptions(
    inPath: 'tests/fixtures/xml/codegen/codegen-user-resultmap.xml',
    outDir: 'var/generated',
));
```

Templates
---------
Minimal XML boilerplates live in `resources/templates/xml`.
Starter project skeleton lives in `resources/templates/starter`.

Release / versioning
--------------------
Versioning follows SemVer. Changelog is maintained in `CHANGELOG.md`.
Detailed release notes: `docs/reference/release-dx_RU.md`.

CI
--
CI workflow is defined in `.github/workflows/ci.yml` and runs quality checks plus E2E matrix (`pg`/`mysql`).

Project structure
-----------------
See `docs/reference/project-structure_RU.md`.

Roadmap
-------
RU roadmap: `docs/roadmap_RU.md`.
