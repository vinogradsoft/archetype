# Как объединяются XML-файлы

Допустим, пакет поставляет запрос `getUser`, который ищет пользователя по ID. В вашем приложении он должен находить только активные учётные записи. Можно поместить свою версию `getUser` в отдельный файл с тем же пространством имён. При обновлении пакета не придётся заново править его XML.

Передайте каталог с исходными файлами прямо в `diagnostics` или `codegen`. Обе команды объединяют XML в памяти. `schema diff` и `schema plan` делают то же самое для каждого каталога в `--from-mapping` и `--to-mapping`. Запускайте `xml:merge` отдельно, когда хотите увидеть итоговый XML или выяснить, из какого файла взялся конкретный запрос.

## Пример в клоне библиотеки

После `composer install` откройте два файла в исходниках Archetype.

- [Базовый маппер](../../../tests/fixtures/xml/merge/ok/10-vendor/user.xml) задаёт `UserMap`, `getUser` и `renameUser`.
- [Изменение приложения](../../../tests/fixtures/xml/merge/ok/20-app/user-override.xml) содержит только `getUser` с дополнительным условием `AND active = 1`.

Выполните команду из корня клона. Подключение к базе не понадобится.

```bash
php bin/archetype xml:merge \
  --in tests/fixtures/xml/merge/ok \
  --out var/merged-xml/ok \
  --report-out var/merged-xml/ok/report.json \
  --json --pretty
```

Откройте каталог `var/merged-xml/ok/`. В нём будет один XML. Найдите в нём `active = 1`, затем проверьте, что `renameUser` тоже остался на месте. В `report.json` найдите массив `origins`. Для `getUser` в поле `sourceFile` будет файл из `20-app`, а для `renameUser` — файл из `10-vendor`.

Теперь можно проверить контракт и сгенерировать PHP.

```bash
php bin/archetype diagnostics --in var/merged-xml/ok --strict --json --no-sql
php bin/archetype codegen --in var/merged-xml/ok --out var/generated/xml-merge-ok
```

### Как пакет, модуль и приложение меняют один запрос

У [пакета](../../../tests/fixtures/xml/merge/weather/10-package/stations.xml) есть карта таблицы `stations`, SQL-фрагмент `scope` и два запроса. Запрос `stations` использует `scope`, а `countAll` считает все строки. [Модуль](../../../tests/fixtures/xml/merge/weather/20-module/stations.xml) меняет только `scope` на `temperature > 0`. [Приложение](../../../tests/fixtures/xml/merge/weather/30-app/stations.xml) задаёт свою версию `stations` с сортировкой по убыванию. В ней сохранён `<include refid="scope"/>`, поэтому фильтр модуля продолжает действовать.

Если в таблице записаны температуры −4, 12 и 15, запрос списка вернёт две строки с температурами 15 и 12. `countAll` по-прежнему вернёт 3. Это проверяет [тест на SQLite](../../../tests/Integration/MergedMappingInputTest.php).

Сравните схему по исходному каталогу со схемой по его экспорту. Для этого примера возьмите пустой выходной каталог вне дерева исходных XML.

```bash
php bin/archetype xml:merge --in tests/fixtures/xml/merge/weather --out var/merged-xml/weather --strict --json
php bin/archetype schema diff --from-mapping tests/fixtures/xml/merge/weather --to-mapping var/merged-xml/weather --json
```

В первом отчёте найдите `StationMap` и `countAll` из `10-package`, `scope` из `20-module` и `stations` из `30-app`. Во втором отчёте массив `changes` будет пустым. Карта таблицы сохранилась, хотя модуль и приложение её не повторяют.

### Что произойдёт при конфликте

В [другом наборе файлов](../../../tests/fixtures/xml/merge/conflict) приложение пытается заменить `<select id="getUser">` на `<update id="getUser">`. Имя совпадает, а операция меняется с чтения на запись. Это конфликт `type_mismatch`.

```bash
php bin/archetype xml:merge --in tests/fixtures/xml/merge/conflict --strict
```

Этот запуск специально завершится с кодом `2`. Без `--strict` команда `xml:merge` сохранит исходный `select` и сообщит о конфликте в отчёте. При `--strict` файлы `--out` и `--report-out` уже могут существовать к моменту выхода с ошибкой. Продолжайте сборку только после проверки кода завершения. `codegen`, `diagnostics`, `schema diff` и `schema plan` прекращают работу при конфликте. План миграции не записывается.

## Как определяется порядок

1. Для одного файла команда берёт только его. Для каталога она рекурсивно собирает `*.xml`, приводит пути к абсолютному виду через `realpath`, удаляет повторы и сортирует пути как строки. Поэтому `10-vendor` идёт раньше `20-app`. Символическая ссылка внутри дерева не даёт одному файлу второго места в очереди.
2. Файлы группируются по `namespace` корневого элемента. `App\Weather` и `\App\Weather` обозначают один маппер. Если пространство имён пусто, ключом служит `interface`, а при отсутствии обоих — путь к файлу. Группировка ещё не проверяет, что итоговая карта пригодна для генерации.
3. Одноимённые атрибуты `<mapper>` получают значения из последнего файла, в котором они указаны. Дочерние элементы сопоставляются по группе и `id`.

| Группа | Элементы | Что произойдёт при совпадении `id` |
| --- | --- | --- |
| `statement` | `select`, `insert`, `update`, `delete` | При одинаковом теге заменяется только версия с тем же `profile`. У всех версий одной операции должен совпадать тег. |
| `resultMap` | `resultMap` | Новая карта заменит прежнюю целиком, включая поля и связи. |
| `sql` | `sql` | Новый фрагмент заменит старый. |

Остальные узлы и узлы без `id` добавляются без поиска совпадений. Например, если нужно изменить одно поле в `UserMap`, в файле приложения придётся указать **всю** новую карту. Если меняется только запрос, как в нашем примере, повторять `UserMap` не нужно.

### Как переопределить SQL для одной базы

В [примере с профилями](../../../tests/fixtures/xml/profile/profile-select.xml) у `getUser` есть две версии. Вариант с `profile="pg"` читает `users_pg`, общий вариант читает `users`. Если в модуле определить `<select id="getUser" profile="pg">`, он заменит только первый вариант. Общий запрос и остальные операции сохранятся.

```bash
php bin/archetype codegen --in tests/fixtures/xml/profile --profile pg --out var/generated/profile-pg
php bin/archetype codegen --in tests/fixtures/xml/profile --out var/generated/profile-default
```

Сравните `ExampleUserDataAccess.php` в этих каталогах. Профиль выбирается при генерации. Если для выбранного профиля нет специального запроса, используется версия без `profile` при её наличии. Передайте такое же значение `--profile` в `diagnostics` для проверки этой сборки. Параметр `--fetch-profile` управляет загрузкой связей отдельно.

## Как использовать в приложении

Запускайте команды из каталога приложения. Первая напечатает отчёт, вторая сохранит объединённый XML и отчёт в отдельных файлах.

```bash
php vendor/bin/archetype xml:merge --in mappers --json --pretty
php vendor/bin/archetype xml:merge --in mappers --out var/merged --report-out var/merge-report.json --strict
```

Держите выходной каталог вне дерева `--in`, чтобы при повторном запуске результат предыдущей сборки не попал в исходный набор. Если хотите генерировать PHP именно по проверенной копии, передайте её путь генератору.

```bash
php vendor/bin/archetype codegen --in var/merged --out var/generated
```

### Как читать отчёт

| Поле | На какой вопрос отвечает |
| --- | --- |
| `input.path`, `input.files`, `input.count` | Все ли исходные файлы попали в обработку и в каком порядке? |
| `merged.mappers`, `merged.count`, `merged.writtenFiles`, `merged.outDir` | Сколько получилось мапперов и куда они записаны? |
| `origins` | Какой `sourceFile` дал итоговую версию элемента с указанными `mapperKey`, `kind` и `id`? У именованного варианта SQL указано также поле `profile`. |
| `conflicts` | Какие `currentFile` и `incomingFile` не удалось согласовать? В `message` указана причина. |
| `status` | Есть ли конфликт во всём наборе (`ok` или `conflict`)? |

## Ограничения входных файлов

Команда отклоняет `DOCTYPE`, загружает XML без сетевых обращений и сверяет прочитанные байты с хешем файла на момент проверки входных данных. Если символическая ссылка ведёт за пределы входного дерева, выберите другой входной каталог. Ограничение размера одного XML задаёт `ARCHETYPE_MAPPER_MAX_XML_BYTES`, по умолчанию это 10 МиБ. Оно действует на каждый исходный файл и при разборе объединённого маппера.

Если проверка объединённого маппера выявила ошибку, сообщение перечислит его файлы в порядке слияния. Чтобы найти конкретный запрос, посмотрите `origins` в отчёте `xml:merge`.

[Параметры команд](cli-reference.md) · [Справочник XML](xml-mapping-reference.md) · [Диагностика](diagnostics.md)
