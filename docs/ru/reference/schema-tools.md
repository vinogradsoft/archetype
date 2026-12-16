# Как сравнить схемы и проверить миграцию

[Справочник](README.md) · [Параметры команд](cli-reference.md#schema--инструменты-схемы) · [Диагностика мапперов](diagnostics.md)

Метеостанция из [первого урока](../tutorials/getting-started.md) показала резкий скачок температуры. Оказалось, что в этот день датчик перенесли в другое помещение. Чтобы сохранить такое пояснение, заведём таблицу заметок `station_notes`.

Сначала сравним два файла и проверим SQL без подключения к базе. Для второй части понадобится пустая тестовая база PostgreSQL, MySQL или MariaDB.

| Вопрос | Команда |
|---|---|
| Какие таблицы есть сейчас? | `schema export` |
| Чем отличаются две схемы? | `schema diff` |
| Что именно войдёт в миграцию? | `schema plan` |
| Можно ли применить изменения по заданным правилам? | `schema apply --preflight-only` |
| Как выполнить проверенные изменения? | `schema apply` |
| Какие миграции уже запускали? | `schema status` |
| Как загрузить тестовые строки? | `seed` |

## Сравнение без подключения к базе

Для начала нужны только два файла JSON. Сохраните их в каталоге `var/schema/` вашего приложения. В первом файле схема пустая. Во втором появится одна таблица. Для сравнения файлов не нужно создавать таблицу заранее.

### `var/schema/before.json`

```json
{
  "driver": "pgsql",
  "tables": {}
}
```

### `var/schema/after.json`

```json
{
  "driver": "pgsql",
  "tables": {
    "station_notes": {
      "columns": {
        "id": {"type": "integer", "nullable": false, "default": null},
        "body": {"type": "text", "nullable": false, "default": null}
      },
      "primaryKey": ["id"],
      "foreignKeys": [],
      "indexes": []
    }
  }
}
```

В снимке обязателен ключ `tables`. Каждой таблице нужна секция `columns`. У колонки `type` должен быть строкой, а `nullable` — логическим значением. Ошибка формата остановит команду до генерации SQL. Для MySQL и MariaDB укажите `"driver": "mysql"` в обоих файлах. В командной строке драйвер PostgreSQL называется `pg`, в снимке — `pgsql`.

```sh
php vendor/bin/archetype schema diff --from var/schema/before.json --to var/schema/after.json --json --pretty
php vendor/bin/archetype schema diff --from var/schema/before.json --to var/schema/after.json --sql --show-rollback
```

Первая команда покажет изменение структуры. Вторая выведет SQL для перехода от `before` к `after` и для обратного перехода. В прямом направлении ожидается `CREATE TABLE`, в обратном — `DROP TABLE`. **Откат этой миграции удалит заметки, добавленные после создания таблицы.** Возможность построить обратный SQL ещё не означает, что получится восстановить данные.

### Как читать результат сравнения

Структурное сравнение охватывает таблицы, колонки, их типы, допустимость `NULL`, значения по умолчанию, первичные и внешние ключи и индексы. Чтобы получить SQL и оценку риска в виде JSON, добавьте к команде с `--sql` параметр `--json`. При просмотре отчёта обратите внимание на следующие поля.

| Поле | На что смотреть |
|---|---|
| `statements` и `rollback` | Запросы для прямого и обратного перехода |
| `manual` и `warnings` | Что нужно решить или выполнить отдельно |
| `risk` и `rollbackPolicy` | Как команда оценивает риск изменения и возможность отката |
| `idempotent` и `idempotencyWarnings` | Что может произойти при повторном применении |

Генератор умеет добавлять и удалять таблицы и колонки, менять тип, допустимость `NULL` и значение по умолчанию, пересоздавать ключи и индексы. Переименование таблицы или колонки может потребовать ручного решения. Например, пара «удалить `note`, добавить `body`» сама по себе не говорит, что текст нужно перенести. Перенос и заполнение данных спланируйте отдельно.

## Сохранение и проверка плана

План `schema-migration-plan` хранит результат сравнения. Его удобно обсуждать вместе с изменениями маппинга. Создайте каталог `var/schema/plans` и сохраните первый план.

```sh
mkdir -p var/schema/plans
php vendor/bin/archetype schema plan --from var/schema/before.json --to var/schema/after.json --out var/schema/plans/notes.json --pretty
php vendor/bin/archetype schema plan --from var/schema/before.json --to var/schema/after.json --out var/schema/plans/notes.json --verify
php vendor/bin/archetype schema plan --verify-chain 'var/schema/plans/*.json' --json
```

`--verify` пересчитывает план и сравнивает его с уже существующим файлом `--out`. Для обычного создания плана укажите `--out` или запросите `--json` для вывода в терминал.

Для следующей миграции укажите `--prev` с идентификатором предыдущей. Команда `--verify-chain` проверяет связи между планами. Она принимает путь к файлу, каталогу или маску в кавычках. Это отдельная проверка, её нельзя совмещать с `--verify`. В нашем примере `planInfo.filesTotal` равно `1`. Оставьте `--json`, чтобы увидеть результат проверки. Без этого флага текущая версия CLI может вывести `null`.

### Что произойдёт при применении

```sh
php vendor/bin/archetype schema apply --from var/schema/before.json --to var/schema/after.json --db pg --preflight-only --json
php vendor/bin/archetype schema apply --from var/schema/before.json --to var/schema/after.json --db pg --dry-run
```

С двумя файлами и без дополнительных скриптов обе команды работают без подключения к серверу. `--preflight-only` показывает решение и причины. В нашем примере `apply.preflight.decision` в JSON равно `apply`. Значение `block` означает, что применение остановилось бы. Для автоматической проверки одного кода завершения здесь недостаточно.

`--dry-run` проверяет ограничения обычного запуска и пропускает исполнение SQL миграции. Если в качестве источника указан `db`, команда всё равно читает схему из базы. Если добавлены `--pre-hook` или `--post-hook`, соответствующие скрипты могут выполняться и при предварительной проверке.

## Как подключить тестовую базу

Дальше понадобится **отдельная пустая база** PostgreSQL, MySQL или MariaDB, в которой можно создать `station_notes` и таблицу истории `schema_migrations`. Создайте базу и выдайте права средствами своей СУБД. Укажите параметры в окружении процесса PHP.

| Параметр | PostgreSQL | MySQL или MariaDB |
|---|---|---|
| Сервер | `ARCHETYPE_SCHEMA_PG_HOST` | `ARCHETYPE_SCHEMA_MYSQL_HOST` либо `ARCHETYPE_SCHEMA_MYSQL_SOCKET` |
| База | `ARCHETYPE_SCHEMA_PG_DB` | `ARCHETYPE_SCHEMA_MYSQL_DB` |
| Пользователь | `ARCHETYPE_SCHEMA_PG_USER` | `ARCHETYPE_SCHEMA_MYSQL_USER` |
| Пароль, если нужен | `ARCHETYPE_SCHEMA_PG_PASS` | `ARCHETYPE_SCHEMA_MYSQL_PASS` |
| Порт, если отличается от стандартного | `ARCHETYPE_SCHEMA_PG_PORT` | `ARCHETYPE_SCHEMA_MYSQL_PORT` |
| Другие настройки | `ARCHETYPE_SCHEMA_PG_SSLMODE` | `ARCHETYPE_SCHEMA_MYSQL_CHARSET` |

Если отдельное значение отсутствует или пусто, команда ищет соответствующую переменную `ARCHETYPE_TEST_*`. Перед записью проверьте, какая база действительно выбрана. В примерах явно указан `--db pg`. Для MySQL и MariaDB используйте `--db mysql`. При автоматическом выборе и наличии обоих наборов параметров приоритет у PostgreSQL.

### Как снять исходную схему

```sh
php vendor/bin/archetype schema export --db pg --out var/schema/actual.json --pretty
php vendor/bin/archetype schema diff --from var/schema/before.json --to var/schema/actual.json --json
```

При работе с настоящим проектом исходным снимком должна быть **фактическая схема**. Пустой `before.json` годится только для нашей пустой учебной базы. Если сравнение выявило другие таблицы, остановитесь и разберитесь, какую базу вы выбрали. Для сравнения с сервером напрямую можно передать `db` вместо имени файла в `--from` или `--to`.

Для PostgreSQL параметр `--schema` задаёт имя схемы, для MySQL и MariaDB — имя базы. **В MySQL 8.4 передавайте имя базы явно.** Если тестовая база называется `weather_test`, используйте `schema export --db mysql --schema weather_test --out var/schema/actual.json --pretty`. В текущей версии автоматическое определение имени при экспорте может завершиться ошибкой `1064` рядом с `schema`.

Размер входного файла плана или снимка по умолчанию ограничен 50 МиБ. Настройка `ARCHETYPE_SCHEMA_MAX_JSON_BYTES` задаёт предел в байтах.

## Применение в учебной базе

Следующая команда **изменяет базу**. Выполните её после просмотра SQL и сравнения фактической схемы с исходным снимком.

```sh
php vendor/bin/archetype schema apply --from var/schema/before.json --to var/schema/after.json --db pg --actor tutorial --report-out var/schema/applied.json
php vendor/bin/archetype schema status --db pg --limit 10 --json --pretty
```

`schema apply` заново строит SQL по `--from` и `--to`. Файл плана из предыдущего раздела не является входным снимком. Отчёт `applied.json` содержит `sqlDiff` и раздел `apply` с результатом, настройками исполнения и сведениями об истории.

`schema status` показывает, есть ли таблица истории (`tableExists`), сводку (`summary`) и последние записи (`rows`). Для примера проверьте успешную запись с автором `tutorial`. Без `--actor` команда использует `ARCHETYPE_SCHEMA_ACTOR`, затем `USER` или `USERNAME`. По умолчанию выводятся до 100 строк истории, `--limit` принимает число от 1 до 5000.

### Когда команда останавливается

Если миграция требует ручного шага, сначала прочитайте `manual`. Например, перед добавлением обязательной колонки в уже заполненную таблицу может понадобиться отдельное заполнение значений.

| Параметр | Назначение |
|---|---|
| `--compat-strict` | Остановиться при несовместимом изменении схемы |
| `--manual-strict` | Остановиться при наличии ручных шагов |
| `--idempotent-strict` | Отклонить SQL, для которого повторное выполнение может изменить результат |
| `--fail-on-unapproved-manual` и `--manual-approval-plan` | Проверить подтверждения `manualSteps` в указанном плане |
| `--allow-manual` | Разрешить применение при наличии ручных шагов. Их содержимое команда за вас не выполнит |
| `--force` | Игнорировать отметку о выполненной миграции в истории |
| `--rollback` | Выполнить обратное изменение. Сначала проверьте `rollbackPolicy` и `rollback` |

Для проверки в CI удобно запускать структурное сравнение с `--compat-strict`, а сравнение SQL — с `--manual-strict` и `--idempotent-strict`. [Список параметров CLI](cli-reference.md#ключевые-опции-schema) показывает, какие опции принимает каждое действие.

### Транзакции и ошибки

По умолчанию `--tx-scope=auto` включает транзакцию для PostgreSQL. Для MySQL и MariaDB команда выполняет миграцию без общей транзакции. Режим `all` запрашивает транзакцию явно, `none` отключает её. Учтите, что некоторые операции DDL могут завершить транзакцию на сервере. После ошибки проверьте фактическую схему, прежде чем повторять команду.

- `--continue-on-error` разрешён только с `--tx-scope=none` и несовместим с повторными попытками `--retry`.
- `--retry-base-ms` задаёт начальную задержку, `--retry-max-ms` — верхнюю границу. Начальная задержка не должна превышать максимальную.
- `--lock-timeout` ограничивает ожидание блокировки PostgreSQL в секундах.

### Скрипты до и после применения

Параметры `--pre-hook` и `--post-hook` можно повторять. Скрипты получают ограниченное окружение. Через `--hook-env` передавайте только имена необходимых переменных. `--hook-timeout` задаёт ограничение времени в секундах, при нуле ограничение отключено.

По умолчанию `--hook-policy=any` не ограничивает скрипты каталогом проекта. В режиме `repo` они должны находиться в разрешённых каталогах. `repo-strict` дополнительно проверяет права доступа там, где это поддерживает система. Дополнительный каталог укажите через `--hook-allow-root`.

## Как сравнить снимок с маппингом

Если в XML уже описана структура таблицы, можно сравнить её со снимком. Поместите только этот файл в отдельный каталог. В обычном маппере без сведений о схеме тип PHP не определяет тип колонки SQL.

### `var/schema/mapping/notes.xml`

```xml
<mapper namespace="App\Notes">
  <resultMap id="NoteMap" type="App\Notes\Note" table="station_notes">
    <id property="id" column="id" dbType="integer"/>
    <result property="body" column="body" dbType="text" nullable="false"/>
  </resultMap>
</mapper>
```

```sh
php vendor/bin/archetype schema diff --from var/schema/before.json --to-mapping var/schema/mapping --json --pretty
```

В `changes` появится `+ table station_notes`. Так можно проверить, что CLI распознал таблицу и увидел её среди изменений.

Для такого сравнения нужны `table` у `resultMap`, `dbType` у колонок и явный `nullable` у `<result>`. Для `<id>` подразумевается `NOT NULL`. Тип нельзя вывести из `cast`. Внешние ключи из XML не извлекаются, поэтому при сравнении с существующей схемой проверьте их отдельно.

Параметры `--from-mapping` и `--to-mapping` работают в `diff` и `plan`. Передайте каталог XML вместо соответствующего `--from` или `--to`. Файлы ищутся рекурсивно. Атрибуты PHP источником схемы не служат.

**Почему здесь нет `--sql`?** При `--to-mapping` в целевой схеме отсутствует имя драйвера. В текущей версии `--sql` может вывести `Unsupported driver for SQL diff: unknown`, даже когда исходный снимок содержит `pgsql`. Для получения SQL, составления плана и применения миграции используйте два снимка, как в начале главы. `apply` принимает только снимки или `db`.

## Как загрузить тестовую строку

После создания `station_notes` можно добавить заметку. Создайте файл `var/schema/fixtures/note.sql`.

```sql
INSERT INTO station_notes (id, body) VALUES (1, 'Sensor moved');
```

```sh
php vendor/bin/archetype seed --in var/schema/fixtures/ --db pg --dry-run
php vendor/bin/archetype seed --in var/schema/fixtures/ --db pg
```

Первая команда показывает найденные файлы, вторая выполняет SQL. Вставка содержит явный ID, поэтому повторный запуск с той же строкой вызовет конфликт первичного ключа.

`--in` принимает файл или каталог. В каталоге по умолчанию ищутся `*.sql`, маску можно изменить через `--pattern`. В PostgreSQL `--schema` задаёт схему поиска, в MySQL и MariaDB выбирает базу. Параметр `--truncate` перед загрузкой очищает таблицы, кроме `schema_migrations`. Для этого примера он не требуется.
