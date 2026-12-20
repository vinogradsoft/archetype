# Команды Archetype

Запускайте команды из корня приложения. Если вы впервые изменили маппинг, проверьте его, затем посмотрите, какие файлы собирается создать генератор.

```bash
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated --dry-run --list
```

В клоне самой библиотеки замените `php vendor/bin/archetype` на `php bin/archetype`. Список команд доступен через `list`, справка по конкретной команде — через `help`, например `php vendor/bin/archetype help codegen`.

| Что вы хотите сделать | Команда |
| --- | --- |
| Получить PHP-классы по XML и атрибутам | `codegen` |
| Узнать, какой SQL и способ загрузки выбрал компилятор | [`explain`](#explain) |
| [Проверить маппинг, SQL и схему](diagnostics.md) | `diagnostics` |
| [Посмотреть и очистить регионы кэша](l2-cache-ops.md) | `l2-cache` |
| [Объединить несколько XML-файлов](xml-merge.md) | `xml:merge` |
| [Сравнить схемы или подготовить миграцию](schema-tools.md) | `schema` |
| Загрузить тестовые данные из SQL-файлов | `seed` |

## codegen — генерация кода

```bash
php vendor/bin/archetype codegen --in mappers/ --out var/generated
```

Команда `vendor/bin/archetype` загружает классы приложения через Composer. При `--autoload-policy repo` CLI использует корень этого приложения для проверки путей.
Без `--out` генератор пишет в `src/` корневого проекта. Для отдельного каталога
сгенерированных файлов укажите `--out var/generated` и настройте [автозагрузку](installation.md).

Запустите `codegen --in mappers/ --out var/generated --dry-run --list`, чтобы проверить весь набор входных файлов.
CLI сводит XML, атрибуты и гибридные маппинги в общий список выходных путей. Если два класса претендуют
на один путь или сгенерированный класс совпадает с типом из маппинга, команда завершится с ошибкой
до записи первого файла. Регистр букв и повторяющиеся разделители пути не различаются.
По умолчанию команда заменяет файлы по рассчитанным путям и сохраняет остальные. Так можно собирать модули по очереди. Ручная правка по целевому пути будет потеряна. Оба режима проверяют пути до записи, пропускают неизменившиеся файлы и восстанавливают прежние при ошибке замены.

### Повторная сборка с удалением устаревших классов

Если модуль отключили или изменили `classPrefix`, старые классы останутся в обычном каталоге. Для автоматического удаления выделите новый пустой каталог вне всех входов. При каждой сборке передавайте **полный набор** входов в одном вызове.

Если во входном каталоге есть PHP, убедитесь, что файлы синтаксически корректны и Composer может загрузить каждый интерфейс с атрибутами. Иначе `--managed` остановится до записи, чтобы ошибка автозагрузки не привела к удалению классов. Это проверяется и при `--dry-run`.

```bash
php vendor/bin/archetype codegen --in mappers --in modules/alerts --managed --out var/compiled
php vendor/bin/archetype codegen --in mappers --managed --out var/compiled --dry-run --list
php vendor/bin/archetype codegen --in mappers --managed --out var/compiled
```

Второй вызов покажет действия `create`, `update`, `keep` и `remove` без записи. В третьем вызове файлы отключённого модуля из списка `remove` будут удалены. Направьте автозагрузку Composer на выбранный каталог.

Если приложение вызывает `AggregateOrder::apply()`, при изменении состава сборки проверьте имя этого класса через `--dry-run --list`. Генератор вычисляет общий префикс пространств имён за один вызов. Например, вместе `App\Weather` и `App\User` дают `App\Generated\AggregateOrder`. Если оставить только `App\Weather`, получится `App\Weather\Generated\AggregateOrder`. Это правило действует в обоих режимах.

Храните `.archetype-codegen.json` вместе с PHP. Команда сверяет его с путями и SHA-256 файлов на диске. При ручных правках, пропаже класса, постороннем файле или ссылке разберите расхождение или выполните чистую сборку в новом каталоге. Обычная генерация в управляемый каталог запрещена.

Замена всего набора занимает несколько операций. Для обслуживания параллельных запросов собирайте новую версию отдельно и переключайте приложение после успеха. Если после прерывания остался `.archetype-codegen.tmp`, убедитесь, что другой процесс завершился. В `old/` находятся резервные копии с исходными путями. Сохраните каталог для разбора и соберите полный набор в новом месте.

### Выбор СУБД при сборке

Если все запросы сборки выполняются на одной СУБД, передайте одинаковые `--dialect` и `--profile` в диагностику и генератор. Профиль нужен только при наличии соответствующего варианта в маппинге.

```bash
php vendor/bin/archetype diagnostics --in mappers --dialect pg --no-sql --strict
php vendor/bin/archetype codegen --in mappers --dialect pg --out var/generated
```

`--profile` выбирает определение запроса. `--dialect` задаёт правила кавычек и комментариев, синтаксис блокировки и проверку совместимости выбранных директив. При `--dialect pg` у `SELECT 5 --2 + #{p}` остаётся `SELECT 5`. При `--dialect mysql` останется `SELECT 5 --2 + :p`. Сигнатура метода сохраняется в обеих сборках. При смене СУБД пересоберите классы.

Если `auto` сообщает о вложенном блочном комментарии, уберите внутренние разделители или задайте `--dialect pg` для `diagnostics`, `explain` и `codegen`. Перегенерируйте весь комплект классов. Для `SELECT 5 /* a /* b */ #{ghost} */ + #{n}` команда `explain` покажет только привязку `:n`. При подготовке запроса `PdoClient` заменяет внутренние разделители пробелами, чтобы PDO пропустил комментарий целиком. В маппере и ключе кэша подготовленных запросов остаётся исходный SQL.

| Диалект | Директива UPSERT | `lock="share"` |
|---|---|---|
| `pg` | `upsert="pg"` | `FOR SHARE` |
| `mysql` | `upsert="mysql"` | `FOR SHARE` |
| `mariadb` | `upsert="mysql"` | `LOCK IN SHARE MODE` |
| `sqlite` | `upsert="pg"` для совместимого `ON CONFLICT` | Ошибка компиляции |

В SQLite и обычной строке PostgreSQL обратная косая черта перед завершающей кавычкой остаётся частью значения. Поэтому в `SELECT 'C:\', #{id}` виден аргумент `id`. Для PostgreSQL строки `E'…'` имеют отдельные правила. Для MySQL и MariaDB предполагается обычный режим экранирования обратной косой чертой. В режиме `NO_BACKSLASH_ESCAPES` передавайте такие значения параметрами.

Если `auto` получает незакрытую строку при одном из способов экранирования, компиляция останавливается. Укажите целевую СУБД во всех трёх командах или вынесите значение в `#{path}`. Для PostgreSQL компилятор может вывести литерал с долларовым ограничителем как эквивалентный `E'…'`, чтобы PDO корректно увидел следующий параметр.

В SQLite `[limit]` и `[#{id}]` могут быть именами колонок. В PostgreSQL `[#{id}]` может означать индекс массива. В режиме `auto` сигнатура учитывает аргументы разных вариантов, а клиент получает привязки только выбранного SQL. Если используется только SQLite, `--dialect sqlite` исключит из сигнатуры параметры, встречающиеся лишь внутри таких имён. При `textSubstitution="raw"` правила разбора действуют и на вложенный запрос, переданный при вызове.

По умолчанию действует `auto`. Оставьте его, если у методов разные подключения. Генератор сохранит различающиеся варианты SQL и выберет нужный по возможностям клиента при вызове. Директива `upsert` всегда задаётся в самом запросе. Произвольный SQL генератор между диалектами не переводит.

### Опции

| Опция | Обязательная | Описание |
|-------|:---:|----------|
| `--in <path>` | Да | XML-файл или каталог с XML и PHP-интерфейсами. Повторяйте в [порядке слияния](xml-merge.md#как-определяется-порядок) |
| `--out <dir>` | | Директория вывода (рекомендуется указывать явно) |
| `--managed` | | Синхронизировать выделенный каталог с полным набором входов. Требует явный `--out` |
| `--autoload <path>` | | Путь к `vendor/autoload.php` |
| `--autoload-policy <policy>` | | Выберите `repo` (по умолчанию) или `any` |
| `--interface <fqcn>` | | Полное имя интерфейса вместо указанного в XML |
| `--profile <name>` | | Профиль SQL для генерации |
| `--dialect <name>` | | Целевая СУБД всей сборки. По умолчанию `auto`, также доступны `pg`, `mysql`, `mariadb` и `sqlite` |
| `--fetch-profile <name>` | | Профиль загрузки связей для генерации |
| `--list` | | Печатать пути файлов |
| `--dry-run` | | Не записывать файлы |

## explain

Чтобы увидеть план одного метода до записи PHP, передайте `--statement` с его ID. В примере из [первого урока](../tutorials/getting-started.md) запрос `readStation` связывает аргумент `code` с `:code` и создаёт объект `Station` по карте `StationMap`.

```bash
php vendor/bin/archetype explain --in mappers --statement readStation
php vendor/bin/archetype explain --in mappers --statement readStation --dialect sqlite --json
```

Укажите те же `--in` в том же порядке, что у `codegen`. Доступны также `--profile`, `--fetch-profile`, `--dialect`, `--interface`, `--autoload` и `--autoload-policy`. Команда компилирует весь набор, учитывая XML, атрибуты и их сочетание. Если ID встречается несколько раз, добавьте `--namespace 'App\Weather'`. Неизвестный или неоднозначный ID даёт код выхода `2`.

| Поле JSON | Что проверить |
|---|---|
| `source`, `requestedProfile`, `profile` | Откуда взят запрос, какой SQL-профиль запросили и какой выбран. `profile: null` означает определение по умолчанию |
| `client`, `dialect`, `parameters` | Подключение, целевая СУБД и порядок аргументов метода |
| `result`, `returnType`, `allowsNull` | Способ обработки результата, тип возврата и допустимость `null`. Например, `rows` означает список строк, а `returningKey` — ключ из первой колонки возвращённой строки |
| `inputs` | Путь к значению, источник, корень, известный тип и способ чтения. Например, для `user.id` проверьте `access` и `method`. У локального имени цикла есть `scope` |
| `variants` | Готовый `sql` и привязки `key` → `source`. В `auto` общий вариант называется `default`. При различиях появляются `standard`, `mysql`, `sqlite` или отдельная блокировка `mariadb` |
| `runtime` внутри варианта | Почему `sql` равен `null`. Изучите `template` либо дерево `nodes` с условиями, `bind`, ветвями и циклами. `inputs` хранит исходные пути. Имена для элементов `foreach` появятся во время вызова |
| `deferred` внутри варианта | Операции после сборки SQL. Например, `returning` задаёт колонку или `*` для вставки с динамической ветвью или текстовой подстановкой |
| `policies`, `read` | Фильтры, карта результата, Identity Map, аргументы пагинации, стратегия загрузки связей и кэш. Для ленивой связи смотрите `proxy`, `loader` и `reload` |
| `write`, `selectKey` | Получение ключа, оптимистическая блокировка, порядок операций в графе и сброс кэша. Для отдельного запроса ключа будут свои варианты SQL |

`explain` работает без подключения к СУБД и без записи классов. Он показывает решения компилятора Archetype. План выполнения СУБД, стоимость запроса и фактические значения аргументов ему неизвестны. Для проверки статического SQL у драйвера используйте [`diagnostics`](diagnostics.md).

## diagnostics — проверка мапперов

Команда разбирает XML и при наличии подключения проверяет статические запросы. Сначала определите, нужен ли вам доступ к базе на этом шаге. При запуске в CI проверяйте [содержимое отчёта](diagnostics.md), включая пропущенные этапы.

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | Хотя бы один XML-файл или каталог. Повторяйте в порядке слияния |
| `--autoload <path>` | Путь к `vendor/autoload.php` |
| `--autoload-policy <policy>` | `repo` (по умолчанию) или `any` |
| `--interface <fqcn>` | Полное имя интерфейса вместо указанного в XML |
| `--profile <name>` | SQL-профиль |
| `--dialect <name>` | [Целевая СУБД](#выбор-субд-при-сборке) для проверки SQL |
| `--fetch-profile <name>` | Профиль загрузки связей |
| `--no-sql` | Пропустить SQL-проверку |
| `--schema` | Сопоставить доступные метаданные таблиц и маппинг |
| `--strict` | Остановиться на первой ошибке |
| `--list` | Вывести список XML-файлов |
| `--json` | Вывести отчёт в JSON |

### Примеры

```bash
php vendor/bin/archetype diagnostics --in mappers/
php vendor/bin/archetype diagnostics --in mappers/ --no-sql
php vendor/bin/archetype diagnostics --in mappers/ --schema --strict
php vendor/bin/archetype diagnostics --in mappers/ --json
```

В текстовом режиме раздел `Runtime` показывает статистику кэша выражений, поддержку `RETURNING`, возможности драйвера и состояние транзакции.

### Как найти повторное объявление поля

В [примере из двух файлов](../../../tests/fixtures/xml/merge/duplicate-column) запрос в `01.xml` выбирает `1 AS id, 2 AS t`. В `02.xml` и идентификатор, и температура читаются из колонки `id`. Команда `diagnostics --strict --no-sql --json` укажет в `parse.errors` на второе объявление.

```text
[parse] /app/mappers/02.xml:4: Duplicate resultMap column: id (Station.temperature)
```

Откройте строку 4 исходного `02.xml`. В карте `Station` исправьте поле на `<result property="temperature" column="t"/>`. Если добавить строки в `01.xml`, номер строки ошибки в `02.xml` останется прежним. При такой ошибке `diagnostics` завершается с кодом 2. Команды `codegen --dry-run` и `explain --statement read` возвращают код 1 и показывают то же место и причину без префикса `[parse]`.

При слиянии можно переопределить `resultMap`, фрагмент `sql` или запрос с тем же видом операции и профилем. Для `criteria` повтор одного `id` приводит к ошибке уже на втором объявлении, даже если есть третье. При конфликте PHP-атрибута с запросом из XML в сообщении указаны интерфейс и метод.

## l2-cache — управление кэшем второго уровня

Для работы с кэшем команде нужен PHP-файл приложения. При загрузке он должен вернуть `\Archetype\Cache\L2CacheRuntime` или один объект `\Archetype\Cache\L2CacheApi`. Сначала выполните команду с `--list` и проверьте имена. Пример настройки приведён в [руководстве по управлению регионами](l2-cache-ops.md).

### Опции

| Опция | Описание |
|-------|----------|
| `--bootstrap <file>` | Путь к обязательному PHP-файлу настройки |
| `--bootstrap-policy <policy>` | `repo` (по умолчанию) или `any` |
| `--mapper <name>` | Выбрать маппер по имени (повторяемая опция) |
| `--list` | Показать выбранные мапперы перед сводкой |
| `--evict-all` | Очистить все объявленные регионы выбранных мапперов |
| `--evict-entity-region <type>` | Очистить регион сущности по полному имени класса (повторяемая опция) |
| `--evict-collection-region <relationId>` | Очистить регион коллекции по `OwnerType::property` (повторяемая опция) |
| `--evict-query-region <region>` | Очистить регион запросов по имени (повторяемая опция) |
| `--json` | Вывести отчёт в JSON |

### Примеры

```bash
php vendor/bin/archetype l2-cache --bootstrap var/l2-cache.php --list
php vendor/bin/archetype l2-cache --bootstrap var/l2-cache.php --mapper users --evict-query-region users.count
```

В [примере настройки](l2-cache-ops.md) маппер `users` объявляет регион запроса `users.count`. Вторая команда очищает только его. Для очистки региона сущности укажите класс, для коллекции — класс владельца и имя свойства. Например, если приложение хранит в кэше пользователей и комментарии к записям, команда может выглядеть так.

```bash
php vendor/bin/archetype l2-cache --bootstrap var/l2-cache.php \
    --evict-entity-region 'App\Entity\User' \
    --evict-collection-region 'App\Entity\Post::comments'
```

## xml:merge — объединение мапперов

`codegen`, `diagnostics`, `schema diff` и `schema plan` сами объединяют XML в порядке переданных путей. Через `xml:merge` можно [увидеть итоговый SQL и источники запросов](xml-merge.md), проверить конфликты или сохранить XML в отдельный каталог. В отчёте именованные варианты запроса различаются по полю `profile`.

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | Хотя бы один XML-файл или каталог. Повторяйте в порядке слияния |
| `--out <dir>` | Обновить [отдельный каталог экспорта](xml-merge.md#повторный-экспорт) вне дерева исходных XML |
| `--report-out <file>` | Записать JSON-отчёт, в том числе при конфликте с `--strict` |
| `--list` | Показать пути всех XML текущего экспорта, включая неизменившиеся |
| `--strict` | При конфликте вернуть код `2` и сохранить предыдущую версию XML |
| `--json` | Вывести отчёт в JSON |
| `--pretty` | Добавить отступы в JSON |

### Примеры

```bash
php vendor/bin/archetype xml:merge --in mappers/ --json --pretty
php vendor/bin/archetype xml:merge --in mappers/ --out var/merged --report-out var/merge-report.json --strict
```

## schema — инструменты схемы

Начните со снимка и сравнения схем. Прежде чем применять изменения, просмотрите SQL, ручные шаги и возможность отката. Подготовка базы, форматы файлов и ограничения описаны в [руководстве по схемам](schema-tools.md).

### Основные действия

| Действие | Назначение |
|----------|------------|
| `schema export` | Сохранить снимок схемы в JSON |
| `schema diff` | Сравнить два снимка или снимок с базой |
| `schema plan` | Подготовить план миграции в JSON |
| `schema apply` | Применить изменения к базе |
| `schema status` | Состояние `schema_migrations` |

### Ключевые опции schema

| Опция | Где используется | Описание |
|-------|-------------------|----------|
| `--db <pg\|mysql>` | подключение к базе, `diff --sql`, `plan`, `apply` | Выбрать драйвер для подключения или генерации SQL по файлам |
| `--schema <name>` | `export/diff/plan/apply/status` | Имя схемы/БД |
| `--out <file>` | `export/plan` | Путь для снимка или плана |
| `--from <db\|file>` | `diff/plan/apply` | Источник |
| `--to <db\|file>` | `diff/plan/apply` | Цель |
| `--from-mapping <path>` | `diff/plan` | Исходная схема из XML-файла или каталога. Повторяйте в порядке слияния |
| `--to-mapping <path>` | `diff/plan` | Целевая схема из XML-файла или каталога. Повторяйте в порядке слияния |
| `--json` | `diff/plan/apply/status` | Вывести результат в JSON |
| `--pretty` | `diff/plan/apply/status/export` | Добавить отступы в JSON |
| `--sql` | `diff` | Показать SQL, который изменит схему |
| `--compat-strict` | `diff/apply` | Остановиться при нарушении совместимости |
| `--manual-strict` | `diff/plan/apply` | Остановиться, если требуются ручные шаги |
| `--idempotent-strict` | `diff/plan/apply` | Отклонить SQL, повтор которого меняет результат |
| `--show-rollback` | `diff/apply` при SQL-выводе | Показать также SQL для отката |
| `--prev <migrationId>` | `plan` | Идентификатор предыдущей миграции |
| `--verify` | `plan` | Проверить существующий файл плана |
| `--verify-chain <dir\|file\|glob>` | `plan` | Проверить непрерывность цепочки планов |
| `--dry-run` | `apply` | Не выполнять SQL |
| `--preflight-only` | `apply` | Показать решение предварительной проверки без выполнения SQL |
| `--rollback` | `apply` | Выполнить обратные изменения (`down`) |
| `--allow-manual` | `apply` | Разрешить применение при наличии ручных шагов |
| `--fail-on-unapproved-manual` | `apply` | Требовать согласования ручных шагов |
| `--manual-approval-plan <file>` | `apply` | План с подтверждёнными `manualSteps` |
| `--force` | `apply` | Игнорировать «уже применено» в истории |
| `--lock-timeout <sec>` | `apply` | Предел ожидания блокировки в PostgreSQL |
| `--tx-scope <auto\|all\|none>` | `apply` | Политика транзакции |
| `--continue-on-error` | `apply` | Продолжать после ошибок (только `--tx-scope=none`) |
| `--retry <n>` | `apply` | Число повторов при временных ошибках базы |
| `--retry-base-ms <ms>` | `apply` | Начальная задержка между попытками |
| `--retry-max-ms <ms>` | `apply` | Предельная задержка между попытками |
| `--actor <name>` | `apply` | Автор записи в `schema_migrations` |
| `--pre-hook <script>` | `apply` | Скрипт до применения (повторяемая опция) |
| `--post-hook <script>` | `apply` | Скрипт после применения (повторяемая опция) |
| `--hook-env <NAME>` | `apply` | Переменная окружения для скриптов (повторяемая опция) |
| `--hook-policy <any\|repo\|repo-strict>` | `apply` | Правила допуска скриптов |
| `--hook-allow-root <dir>` | `apply` | Дополнительный разрешённый каталог для скриптов (повторяемая опция) |
| `--hook-timeout <sec>` | `apply` | Ограничение времени работы скрипта (`0` отключает) |
| `--report-out <file>` | `apply` | Сохранить отчёт о применении в JSON |
| `--limit <n>` | `status` | Лимит строк истории (`1..5000`) |

### Как сочетать параметры

- `--from` и `--from-mapping` нельзя комбинировать.
- `--to` и `--to-mapping` нельзя комбинировать.
- Пути к маппингу можно передать в `diff` и при построении или проверке одного плана. Для каждой стороны сравнения команда [объединяет все её XML по порядку](xml-merge.md). Для `apply` нужны снимки или подключение к базе. `--verify-chain` проверяет только готовую цепочку планов.
- Для SQL нужен один драйвер. Команда берёт его из снимка или из `--db`. Для двух каталогов XML добавьте `--db pg` или `--db mysql`. Сравнение структуры работает и без драйвера.
- `--continue-on-error` требует `--tx-scope=none`.
- `--retry` несовместим с `--continue-on-error`.
- `--retry-base-ms` не может быть больше `--retry-max-ms`.
- `schema plan --verify-chain` нельзя комбинировать с `--verify`.
- Чтобы сохранить план, укажите `--out`. Для просмотра без записи используйте `--json`. При `--verify` команда читает существующий файл `--out`.

### Примеры

Возьмите [снимки `before.json` и `after.json`](schema-tools.md#сравнение-без-подключения-к-базе). Команды ниже покажут SQL, запишут план, проверят цепочку и сообщат, можно ли применить изменения. Их можно выполнить без сервера базы данных.

```bash
php vendor/bin/archetype schema diff --from var/schema/before.json --to var/schema/after.json --sql --show-rollback
mkdir -p var/schema/plans
php vendor/bin/archetype schema plan --from var/schema/before.json --to var/schema/after.json --out var/schema/plans/notes.json --pretty
php vendor/bin/archetype schema plan --verify-chain 'var/schema/plans/*.json' --json
php vendor/bin/archetype schema apply --from var/schema/before.json --to var/schema/after.json --db pg --preflight-only --json
```

Для [сравнения с XML](schema-tools.md#как-сравнить-снимок-с-маппингом) сохраните `notes.xml` в `var/schema/mapping`. В этом примере обе команды используют драйвер из `before.json`.

```bash
php vendor/bin/archetype schema diff --from var/schema/before.json --to-mapping var/schema/mapping --sql --show-rollback
php vendor/bin/archetype schema plan --from var/schema/before.json --to-mapping var/schema/mapping --json --pretty
```

После [настройки подключения](schema-tools.md#как-подключить-тестовую-базу) можно сохранить фактическую схему тестовой базы и посмотреть историю миграций.

```bash
php vendor/bin/archetype schema export --db pg --out var/schema/actual.json --pretty
php vendor/bin/archetype schema status --db pg --limit 50
```

## seed — загрузка тестовых данных

Подготовьте [файл с тестовой строкой](schema-tools.md#как-загрузить-тестовую-строку) и проверьте список найденных файлов. Для выполнения выберите отдельную тестовую базу, настройте [подключение](schema-tools.md#как-подключить-тестовую-базу) и уберите `--dry-run`.

```bash
php vendor/bin/archetype seed --in var/schema/fixtures/ --db pg --dry-run
```

### Опции

| Опция | Описание |
|-------|----------|
| `--in <path>` | SQL-файл или директория (обязательно) |
| `--db <driver>` | `pg` или `mysql` |
| `--schema <name>` | Схема PostgreSQL или база MySQL для команды |
| `--pattern <glob>` | Маска файлов (по умолчанию `*.sql`) |
| `--truncate` | Очистить таблицы перед загрузкой. Используйте отдельную тестовую базу |
| `--dry-run` | Показать план без выполнения |

## Вызов из PHP

Если проверка нужна в тесте или в команде вашего приложения, можно вызвать инструмент напрямую. Например, этот скрипт из корня приложения разбирает мапперы без подключения к базе и завершает работу с тем же кодом, что и проверка через CLI.

```php
<?php
declare(strict_types=1);

use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;

require __DIR__ . '/vendor/autoload.php';
try {
    $result = (new DiagnosticsTool(__DIR__))->execute(new DiagnosticsOptions(
        inputPaths: [__DIR__ . '/mappers'],
        noSql: true,
        strict: true,
    ));
} catch (ToolException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit($error->exitCode());
}

echo json_encode($result->toReportArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
exit($result->exitCode());
```

В `inputPaths` передайте список путей в том же порядке, в котором указали бы `--in`. Этот параметр есть у `DiagnosticsOptions`, `CodegenOptions` и `XmlMergeOptions`. У `SchemaOptions` два отдельных списка, `fromMapping` и `toMapping`.

Запустите скрипт из консоли. Если результат содержит ошибки разбора, `$result->hasErrors()` вернёт `true`, а `$result->exitCode()` — `2`. Если сам каталог `mappers` отсутствует, инструмент выбросит [`ToolException`](../../../src/Tool/ToolException.php) до создания отчёта. В этом случае скрипт напечатает причину в `STDERR`.

В PHP можно узнать и причину пропуска проверки. Например, у `DiagnosticsResult` есть свойства `sqlSkipReason` и `schemaSkipReason`. В JSON из `toReportArray()` виден только факт пропуска в `sql.skipped` и `schema.skipped`.

### Как выбрать инструмент

У каждого инструмента есть метод `execute()`. В таблице приведены ссылки на классы, в которых можно посмотреть точные имена аргументов, значения по умолчанию и поля результата.

| Команда | Инструмент | Аргумент | Результат |
| --- | --- | --- | --- |
| `codegen` | [`CodegenTool`](../../../src/Tool/CodegenTool.php) | [`CodegenOptions`](../../../src/Tool/CodegenOptions.php) | [`CodegenResult`](../../../src/Tool/CodegenResult.php) |
| `diagnostics` | [`DiagnosticsTool`](../../../src/Tool/DiagnosticsTool.php) | [`DiagnosticsOptions`](../../../src/Tool/DiagnosticsOptions.php) | [`DiagnosticsResult`](../../../src/Tool/DiagnosticsResult.php) |
| `l2-cache` | [`L2CacheTool`](../../../src/Tool/L2CacheTool.php) | [`L2CacheOptions`](../../../src/Tool/L2CacheOptions.php) | [`L2CacheResult`](../../../src/Tool/L2CacheResult.php) |
| `xml:merge` | [`XmlMergeTool`](../../../src/Tool/XmlMergeTool.php) | [`XmlMergeOptions`](../../../src/Tool/XmlMergeOptions.php) | [`XmlMergeResult`](../../../src/Tool/XmlMergeResult.php) |
| `schema` | [`SchemaTool`](../../../src/Tool/SchemaTool.php) | [`SchemaOptions`](../../../src/Tool/SchemaOptions.php) | [`SchemaResult`](../../../src/Tool/SchemaResult.php) |
| `seed` | [`SeedTool`](../../../src/Tool/SeedTool.php) | [`SeedOptions`](../../../src/Tool/SeedOptions.php) | [`SeedResult`](../../../src/Tool/SeedResult.php) |

### Где искать результат

- Если генератор сообщил о шести файлах, но на диске их нет, проверьте `dryRun`. В этом режиме `generatedPaths` содержит запланированные пути. При `list: true` свойство `listedPaths` содержит те же пути в алфавитном порядке.
- При объединении XML проверьте `hasConflicts()`. Массив `origins` подскажет, из какого файла взят каждый запрос.
- Для кэша сравните `availableCaches` и `selectedCaches`. Метод `hasActions()` показывает, были ли операции очистки. Их список находится в `actions`.
- У `SchemaResult` читайте поле, соответствующее действию. Например, `diff` содержит изменения структуры, `sqlDiff` — SQL, `plan` — план миграции, `applyInfo` — сведения о применении, `status` — историю.
- Для загрузки данных сравните найденные файлы в `files` с обработанными в `appliedFiles`. Счётчик `totalStatements` показывает число выполненных команд.

## Коды завершения

| Код | Что произошло |
| --- | --- |
| `0` | Команда завершилась успешно. В отчёте всё ещё могут быть предупреждения. |
| `1` | Общая ошибка команды или инструмента |
| `2` | Некорректные входные данные или ошибка проверки. Например, `diagnostics` нашла ошибку маппинга, `xml:merge --strict` обнаружил конфликт либо `l2-cache` не смог загрузить указанный маппер. |
| `20` | Изменение схемы нарушает требования совместимости |
| `21` | Обнаружены шаги, требующие ручного вмешательства |
| `22` | SQL нельзя выполнить повторно с тем же результатом |
| `23` | Невозможно продолжить откат |
| `24` | Отсутствует необходимое подтверждение плана |
| `30` | Ошибка чтения или записи файла |
| `40` | Ошибка базы данных |
| `41` | Сбой скрипта, запущенного при применении миграции |

## См. также

- [Диагностика](diagnostics.md)
- [Инструменты схемы](schema-tools.md)
- [XML-маппинг](xml-mapping.md)
- [Главная](../index.md)
