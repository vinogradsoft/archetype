# Преобразование типов

Один драйвер может вернуть признак активности как число `0`, другой — как строку `"false"`. В PHP `(bool) "false"` даёт `true`. Если база хранит слова `true` и `false`, выбирайте `strict:bool`. Он различает эти строки и отклоняет неизвестные значения.

## Где применяется преобразование

| Карта | Направление | Что происходит с `null` |
| --- | --- | --- |
| `resultMap`, `embeddableMap` | Из результата SQL в объект | Преобразование пропускается |
| `propertyMap` | Из свойства объекта в параметр SQL | Преобразование получает и `null` |

На каждом поле выбирайте что-то одно. `cast` задаёт готовое правило, `converter` указывает класс с вашей логикой. Правила чтения и записи описываются отдельно. Если в базе лежит число копеек, а в объекте хранится цена, проверьте [оба направления на одной строке](../cookbook/custom-converters.md).

## Обычное приведение

```xml
<result property="id" column="id" cast="int"/>
<result property="price" column="price" cast="float"/>
<result property="name" column="name" cast="string"/>
<result property="active" column="active" cast="bool"/>
```

Здесь действуют правила PHP для `int`, `float`, `string` и `bool`. Они удобны, когда формат входных данных уже известен. Например, идентификатор `"17"` станет числом `17`. У этого подхода есть цена. Строка `"ошибка"` при приведении к `int` превратится в `0`.

## Строгая проверка

```xml
<result property="id" column="id" cast="strict:int"/>
<result property="score" column="score" cast="strict:float"/>
<result property="active" column="active" cast="strict:bool"/>
<result property="code" column="code" cast="strict:string"/>
```

Если значение не подходит, маппер выбросит `RuntimeException`. При чтении строки из базы и подготовке параметра SQL действуют одни и те же ограничения.

- `strict:int` принимает целое число, десятичную строку с необязательным минусом или целый `float` в пределах `PHP_INT_MIN…PHP_INT_MAX`. Начальные нули разрешены. Выход за границу диапазона вызывает ошибку.
- `strict:float` отклоняет `NaN`, бесконечность, переполнение и округление ненулевого значения до нуля. Целое число или строка из цифр с необязательным знаком должны точно представляться в `float`. Например, `"9007199254740993"` потеряло бы единицу. Для дробной и экспоненциальной записи действует обычная точность `float`. Если важна точность десятичного значения, используйте строку или конвертер.
- `strict:bool` принимает `bool`, `0/1`, строки `"0"/"1"`, а также `"true"/"false"`.
- `strict:string` принимает только строки. Например, целое число `7` не превратится в `"7"` автоматически.

У `strict:bool` регистр слов не важен. Пробелы вокруг значения не удаляются. Для необязательного поля учитывайте разницу между чтением и записью. Строгое преобразование `null` в `propertyMap` приведёт к исключению. Если столбец допускает `NULL`, опишите это в методе `to()` своего конвертера.

## Перечисления и классы

```xml
<result property="status" column="status" cast="enum:App\UserStatus"/>
<result property="status" column="status" cast="enum:App\UserStatus::fromDb"/>
```

В первой строке используется `UserStatus::from($value)`. Для этого перечислению нужен базовый тип `int` или `string`. Во второй строке за преобразование отвечает ваш статический метод. Он пригодится, если, например, коды статусов в старой таблице отличаются от значений перечисления.

```xml
<result property="uuid" column="uuid" cast="class:App\Value\Uuid"/>
<result property="period" column="period" cast="class:App\Period::fromString"/>
```

Запись `class:App\Value\Uuid` создаёт `new Uuid($value)`. Если объект создаётся статической фабрикой, укажите её после `::`. Конструктор или фабрика получают значение одного столбца. Для объекта из нескольких столбцов используйте [вложенную карту](embeddables.md).

## Собственный конвертер

Пусть столбец `metadata_json` хранит текст JSON, а `metadata` в PHP содержит массив. В карте результата укажите класс, который декодирует строку.

```xml
<result property="metadata" column="metadata_json" converter="App\Converter\JsonConverter"/>
```

При чтении маппер вызывает `from($value)`. Если у класса есть только `to()`, для чтения будет вызван он. Когда направления различаются, явно реализуйте оба метода. На этапе разбора XML проверяется синтаксис полного имени класса. Для проверки самой реализации нужен вызов маппера.

Обратное преобразование настраивается в `propertyMap`.

```xml
<propertyMap id="UserProps" type="App\User">
  <property name="metadata" converter="App\Converter\JsonConverter"/>
</propertyMap>
```

При подготовке параметра маппер вызывает `to($value)`. Оставляйте в объекте массив до самого вызова. Если заранее выполнить `json_encode()`, второе кодирование может превратить документ в JSON-строку. Один экземпляр конвертера может обработать несколько запросов, поэтому не храните в нём данные конкретного запроса.

## Откуда брать значение для SQL

```xml
<propertyMap id="UserProps" type="App\User" access="auto">
  <property name="uuid" converter="App\Converter\UuidToString"/>
  <property name="status" cast="string"/>
</propertyMap>
```

`access` задаёт общее правило для `propertyMap`. Его можно уточнить у отдельного свойства.

| Значение | Как маппер получает данные |
| --- | --- |
| `auto` | Ищет подходящий метод `getName()` или `isActive()`, затем обращается к свойству |
| `property` | Читает открытое свойство объекта |
| `getter` | Вызывает метод чтения по соглашению об именах |
| `method` | Вызывает метод, указанный в `method="…"` |
| `reflection` | Читает свойство через Reflection, в том числе непубличное |

## Поля с общей политикой обработки

```xml
<mapper namespace="App\User" secretConverter="App\Security\SecretStringConverter">
  <resultMap id="UserMap" type="App\User\User">
    <result property="email" column="email" secret="true"/>
  </resultMap>

  <propertyMap id="UserProps" type="App\User\User">
    <property name="email" secret="true"/>
  </propertyMap>
</mapper>
```

При `secret="true"` парсер берёт `converter` поля, а при его отсутствии — `secretConverter` из `<mapper>`. Если не задан ни один из них, парсер отклонит маппинг. Укажите правило и в карте чтения, и в карте параметров, если значение проходит в обоих направлениях.

Отдельно проверьте [настройки журналирования](logging.md). Преобразование данных в маппере само по себе не скрывает их в исключениях или сообщениях приложения.

[Карта результата](result-mapping.md) · [Примеры для денег, UUID, дат и JSON](../cookbook/custom-converters.md)
