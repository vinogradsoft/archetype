# Маппинг через PHP-атрибуты

[Справочник](README.md) · [Первое приложение на SQLite](../tutorials/getting-started.md) · [XML-маппинг](xml-mapping.md)

У одной и той же метеостанции можно запросить последнее показание или загрузить всю станцию. Для первого случая достаточно метода с атрибутом `#[Select]` и числовым результатом. Во втором нужно ещё объяснить, почему `degrees_c` попадает в `Station::$temperature`. Эту часть опишем в `<resultMap>` и сошлёмся на неё через `#[ResultMap]`.

Оба способа работают в одном приложении. Для XML и атрибутов действуют одинаковые [правила сигнатур](xml-mapping-reference.md#сигнатура-метода). Генератор читает атрибуты при сборке. Если изменить SQL над методом, повторите генерацию перед запуском.

Для `#[Mapper]` действуют те же [правила имени](xml-mapping-reference.md#mapper--корневой-элемент), что и для XML. Например, `App_2\Daily3` допустимо. Пробельные символы по краям строки, а затем начальные и конечные обратные слеши удаляются. Пустое имя, пустой сегмент или дефис в `App\Bad-Name` вызывают `MappingException` при разборе черновика. В сообщении указаны интерфейс, `#[Mapper]` и переданное имя.

## Выбор результата

| Результат | Возвращаемый тип метода | Что задать в атрибуте |
| --- | --- | --- |
| Одно показание или `null` | `?int` | `#[Select('SELECT degrees_c …')]` |
| Список показаний | `array` | `resultType: 'int'`, значение берётся из первой колонки каждой строки |
| Список строк с именами колонок | `array` | Достаточно `#[Select]`, генератор выведет `resultType: 'array'` |
| Одна станция или `null` | `?Station` | `#[Select]` и `#[ResultMap('StationMap')]` |
| Список станций | `array` | `#[Select]` и `#[ResultMap('StationMap')]` |

Для `resultType` допустимы `int`, `float`, `string`, `bool` и `array`. Имя класса в этом параметре приведёт к ошибке генерации. При чтении одного обязательного значения отсутствие строки вызывает исключение. Если отсутствие данных ожидаемо, укажите тип с `?`, например `?int`.

## Запросы без XML

Продолжите [пример с метеостанцией](../tutorials/getting-started.md). Сохраните исходный `run.php`. Он создаёт таблицу `weather_stations` в памяти и регистрирует подключение `default`. Дополнительная база данных не нужна.

### `src/Readings/Repository.php`

```php
<?php
declare(strict_types=1);

namespace App\Readings;

use Archetype\Mapping\Delete;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;

#[Mapper(namespace: 'App\Readings')]
interface Repository
{
    #[Insert('INSERT INTO weather_stations (station_key, degrees_c) VALUES (#{code}, #{value})')]
    public function add(string $code, int $value): void;

    #[Update('UPDATE weather_stations SET degrees_c = #{value} WHERE station_key = #{code}')]
    public function change(string $code, int $value): void;

    #[Select('SELECT degrees_c FROM weather_stations WHERE station_key = #{code}')]
    public function temperature(string $code): ?int;

    #[Select(sql: <<<'SQL'
        SELECT station_key, degrees_c FROM weather_stations
        <where>
            <if test="minimum != null">degrees_c >= #{minimum}</if>
        </where>
        ORDER BY station_key
        SQL
    )]
    public function search(?int $minimum): array;

    #[Select('SELECT degrees_c FROM weather_stations ORDER BY station_key', resultType: 'int')]
    public function temperatures(): array;

    #[Delete('DELETE FROM weather_stations WHERE station_key = #{code}')]
    public function remove(string $code): void;
}
```

`#{code}` и `#{value}` связываются по именам. В `change()` порядок аргументов метода отличается от порядка параметров в SQL. Вызовите `change('LED-02', 17)`, чтобы записать значение `17` для указанной станции.

В `search()` блок `<where>` добавляет условие только при заданном минимуме. Для многострочных запросов удобен синтаксис nowdoc. В строке SQL можно использовать `<if>`, `<choose>`, `<where>`, `<set>`, `<trim>`, `<foreach>` и `<bind>`. Синтаксис условий и примеры приведены в [справочнике динамического SQL](dynamic-sql-reference.md).

В обычном SQL атрибута можно написать `id < #{limit}`, `code<trim (label)`, `mask & 1` или строковый литерал `'<if>'`. Парсер распознаёт открывающие теги инструкций только за пределами кавычек и комментариев с учётом выбранного диалекта. При наличии такой инструкции весь текст запроса разбирается как фрагмент XML. Экранируйте `<` и `&` в тексте SQL, в том числе в литералах. Например, запишите `<if test="limit != null">AND id &lt; #{limit}</if>`. Ветки `<when>` и `<otherwise>` допустимы внутри `<choose>`.

## Получение объектов через XML

Если `AttributeParser::collectInto()` отклоняет группу методов, интерфейс и запросы черновика остаются прежними. В гибридном маппинге парсер проверяет оба пространства имён. Они могут различаться. Имена генерируемых классов определяет объединённый XML с учётом `name` и `classPrefix`. Настройка `client: 'primary'` в `#[Mapper]` применяется только к запросам из PHP. Если в `#[Select]` указать `client: 'replica'`, этот запрос выполнится через `replica`. Запрос из XML без `client` использует `default`.

Строка `"0"` тоже задаёт имя подключения. Если такой клиент используется в XML или PHP-атрибутах, сгенерируйте мапперы заново. Прежняя версия могла выбрать `default`.

У метода может быть только один атрибут запроса. `#[ResultMap]` допустим один раз и только вместе с `#[Select]`. При конфликте компилятор указывает интерфейс и метод.

Методы с атрибутами наследуют настройки XML-маппера, включая фильтры, разделение по арендаторам, мягкое удаление и аудит. Добавьте в интерфейс параметры активных политик, например `tenantId`. Текстовая подстановка `${...}` требует явного `textSubstitution` в XML. Для значений параметров используйте `#{...}`.

Используем класс `App\Weather\Station` из того же приложения. В новом интерфейсе метод `find()` берёт SQL из атрибута, а `all()` — из XML. Оба используют одну карту полей.

### `src/Reports/Repository.php`

```php
<?php
declare(strict_types=1);

namespace App\Reports;

use App\Weather\Station;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\Reports', xml: 'stations.xml')]
interface Repository
{
    #[Select('SELECT station_key, degrees_c FROM weather_stations WHERE station_key = #{code}')]
    #[ResultMap('StationMap')]
    public function find(string $code): ?Station;

    /** @return list<Station> */
    public function all(): array;
}
```

### `src/Reports/stations.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Reports" interface="App\Reports\Repository">
  <resultMap id="StationMap" type="App\Weather\Station">
    <id property="code" column="station_key"/>
    <result property="temperature" column="degrees_c" cast="int"/>
  </resultMap>

  <select id="all" resultMap="StationMap">
    SELECT station_key, degrees_c FROM weather_stations ORDER BY station_key
  </select>
</mapper>
```

Путь в `xml` отсчитывается от того каталога `--in`, в котором генератор нашёл PHP-интерфейс. Для команды ниже это `src/Reports`. Если передать следующий `--in` с XML того же `namespace`, сначала действуют [правила слияния](xml-merge.md). Так можно переопределить запрос `all` в модуле, оставив `StationMap` в базовом файле.

Затем генератор добавляет запрос `find` из PHP и проверяет итоговый контракт. Ссылки работают в обе стороны. Например, если перенести `changeTemperature()` из первого урока в `#[Update]`, оставьте `update="changeTemperature"` у `StationMap`. Так `flush()` продолжит находить операцию записи. Если определить один запрос и в XML, и над методом, генерация завершится ошибкой. Для гибридной сборки указывайте исходный каталог с интерфейсом. В экспорте `xml:merge` есть только XML.

## Генерация и запуск

Из корня учебного приложения выполните обе команды.

```sh
php vendor/bin/archetype codegen --in src/Readings --out var/generated
php vendor/bin/archetype codegen --in src/Reports --out var/generated
```

### `run-attributes.php`

```php
<?php
declare(strict_types=1);

use App\Readings\ReadingsRegistry;
use App\Reports\ReportsRegistry;
use Archetype\Mapper\SessionContext;

require __DIR__ . '/run.php';

$readings = ReadingsRegistry::create($clients, new SessionContext());
$readings->add('LED-02', 10);
$readings->change('LED-02', 17);
echo $readings->temperature('LED-02'), PHP_EOL;
echo $readings->search(16)[0]['station_key'], PHP_EOL;
echo implode(', ', $readings->temperatures()), PHP_EOL;

$reports = ReportsRegistry::create($clients, new SessionContext());
echo $reports->find('MSK-01')->temperature, PHP_EOL;
echo count($reports->all()), PHP_EOL;

$readings->remove('LED-02');
var_dump($readings->temperature('LED-02'));
```

Запустите `php run-attributes.php`. Первые две строки печатает исходное приложение. Последняя строка показывает результат чтения после удаления.

```text
12
15
17
LED-02
17, 15
15
2
NULL
```

## Параметры атрибутов

Все атрибуты находятся в пространстве имён `Archetype\Mapping`.

| Атрибут | Параметры и назначение |
| --- | --- |
| `Mapper` | Обязательный `namespace` задаёт пространство имён сгенерированных классов. `client` выбирает подключение по умолчанию (`default`). `xml` подключает файл для смешанного маппинга. |
| `Select` | Обязательный `sql` определяет запрос. `client` переопределяет подключение, `resultType` выбирает форму результата. `lookup: 'cache'` назначает [запрос по ID для L2](l2-cache.md#запрос-по-id-для-l2). `lookup: 'primaryKey'` дополнительно включает [поиск по полному ключу](identity-map.md#поиск-по-первичному-ключу) для допустимых запросов по карте объекта. |
| `Insert`, `Update`, `Delete` | Обязательный `sql` определяет операцию. Необязательный `client` выбирает подключение для этого метода. |
| `ResultMap` | `id` указывает карту из подключённого XML. Применяется вместе с `Select`. Одновременно указывать `resultType` нельзя. |

## Проверка и перенос существующего маппинга

- Объявите каждый метод репозитория ровно один раз в XML или с помощью атрибута операции. При переносе SQL в интерфейс уберите соответствующий элемент из XML.
- Сохраните в XML карты полей, связи, общие фрагменты и политики. Если переносите только SQL метода, сохраните ссылку на карту в `#[ResultMap]`.
- Для каждого параметра `#{...}` проверьте имя аргумента метода. Для доступа к свойству используйте `#{station.code}`. В SQL со значениями из запроса пользователя применяйте связанные параметры. Имена колонок выбирайте в приложении из заранее разрешённого списка.
- Используйте отдельные пространства имён для независимых мапперов. Исключите каталог вывода из каталога поиска интерфейсов. После изменения PHP или XML повторите генерацию и тесты.

См. также [настройку подключений](configuration.md), [контракт XML](xml-mapping-reference.md) и [команды генерации](cli-reference.md).
