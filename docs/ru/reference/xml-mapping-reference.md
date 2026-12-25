# Элементы и атрибуты XML-маппера

[Справочник](README.md) · [Как устроен XML-маппер](xml-mapping.md)

Здесь можно сверить имена атрибутов и допустимые сочетания. Примеры показывают отдельные фрагменты разных мапперов. Для запуска возьмите [полный пример с пользователями](../tutorials/first-crud.md).

- [Как назвать классы](#mapper--корневой-элемент) и [описать результат](#resultmap)
- [Конструктор](#constructor), [наследование](#discriminator) и [вложенный объект](#embeddablemap)
- [Чтение свойств](#propertymap), [запись полей](#writemap) и [общие фрагменты SQL](#sql--include)
- [Выборка](#select), [вставка](#insert), [получение ключа](#selectkey), [обновление](#update) и [удаление](#delete)
- [Параметры SQL и проверка маппинга](#общие-правила)

## mapper — корневой элемент

Из `namespace` генератор получает пространство имён классов и, по умолчанию, их общий префикс. В примере появятся `App\User\UserMapper` и `App\User\UserRegistry`. Атрибут `interface` связывает запросы с методами интерфейса. Здесь ему нужен метод `countUsers(): int`.

В `interface` укажите полное имя интерфейса. Каждый сегмент начинается с латинской буквы ASCII или `_`. Значение `interface="0"` считается ошибкой. Если интерфейса нет, пропустите атрибут.

В `namespace` укажите хотя бы один сегмент. Первый символ каждого сегмента — латинская буква ASCII или `_`, далее допустимы также цифры. В XML пишите один обратный слеш между сегментами, например `App_2\Daily3`. Парсер сначала убирает пробельные символы по краям строки, затем обратные слеши по краям. Значения `App\Bad-Name`, `App\2Daily` и `App\\Daily` вызывают `MappingException` при разборе черновика. После слияния файлов CLI показывает путь и строку исходного элемента `<mapper>`.

Если интерфейс добавляет [запросы через PHP-атрибуты](attribute-mapping.md#получение-объектов-через-xml), для генерации классов по-прежнему используется `namespace` из XML. Имя из `#[Mapper]` проходит ту же проверку и может отличаться.

```xml
<mapper namespace="App\User"
        interface="App\User\Repository"
        name="User"
        readAccess="reflection"
        writeAccess="reflection"
        constructor="auto"
        textSubstitution="none">
  <select id="countUsers" resultType="int">SELECT COUNT(*) FROM users</select>
</mapper>
```

| Атрибут | Обязательный | Значения | Описание |
|---------|:---:|----------|----------|
| `namespace` | Да | Пространство имён PHP | Пространство имён сгенерированных классов |
| `interface` | | FQCN | Интерфейс репозитория |
| `name` | | `^[A-Za-z_]\w*$` | Префикс классов (по умолчанию — последняя часть `namespace`) |
| `classPrefix` | | `^[A-Za-z_]\w*$` | Префикс классов. Если задан также `name`, значения должны совпадать |
| `readAccess` | | `getter\|reflection\|mixed` | Как читать свойства при подстановке параметров |
| `writeAccess` | | `setter\|reflection\|mixed` | Как заполнять свойства объекта из строки |
| `assign` | | `setter\|reflection` | Как присваивать связи и отдельно полученный ключ после вставки |
| `constructor` | | `auto\|explicit\|none` | Стратегия создания объекта |
| `textSubstitution` | | `raw\|identifier\|none` | Режим текстовой подстановки `${…}` |
| `softDeleteColumn` | | `column` или `table.column` | Колонка, по которой отбираются неудалённые строки |
| `globalFilter` | | SQL выражение | Фильтр, автоматически добавляемый к `<select>` |
| `tenantColumn` | | `column` или `table.column` | Колонка с идентификатором организации |
| `tenantParam` | | `^[A-Za-z_]\w*$` | Имя скалярного параметра с идентификатором организации |
| `secretConverter` | | FQCN | Общий конвертер полей с `secret="true"` |
| `auditCreatedAtColumn` | | `column` или `table.column` | Автозаполнение `CURRENT_TIMESTAMP` при `<insert>` |
| `auditUpdatedAtColumn` | | `column` или `table.column` | `CURRENT_TIMESTAMP` при вставке и обновлении |
| `auditCreatedByColumn` | | `column` или `table.column` | Автозаполнение из `auditActorParam` при `<insert>` |
| `auditUpdatedByColumn` | | `column` или `table.column` | Автозаполнение из `auditActorParam` при `<insert>/<update>` |
| `auditActorParam` | | `^[A-Za-z_]\w*$` | Имя скалярного параметра с идентификатором автора |

Настройте `tenantColumn` и `tenantParam` вместе. В [примере с двумя организациями](../cookbook/multi-tenancy.md) показано, как проверить изоляцию при чтении и записи. За выбор подключения отвечает `client` в конкретном запросе. [Пример с репликой](../cookbook/read-replicas.md) показывает, почему это важно сразу после обновления.

Явный метод репозитория принимает организацию и автора от приложения. В [графе записи](unit-of-work.md#организация-и-автор-записи) активный служебный параметр берётся из контекста операции даже при совпадении имени с полем или колонкой `writeMap`. Не включайте колонку организации в `SET`, в том числе в условные ветки маски.

Каждой заданной колонке `tenantColumn`, `auditCreatedByColumn` и `auditUpdatedByColumn` может соответствовать только одно свойство в `resultMap` или `writeMap`. Компилятор убирает имя таблицы из настройки политики и сравнивает оставшуюся часть с полным именем колонки в карте, включая префикс вложенного поля. При таком сравнении регистр латинских букв ASCII не учитывается. Проверка действует и при частичной валидации. Карта чтения и применимые карты записи одного объекта должны указывать на одно и то же свойство. Для организации, создателя и автора изменения используйте разные свойства.

Например, при `auditCreatedByColumn="docs.created_by"` нельзя сопоставить `created_by` свойству `creator`, а `CREATED_BY` свойству `copy`. Удалите дубликат или задайте дополнительному значению псевдоним `creator_copy` в SELECT и в карте. Если запрос читает `created_by AS author_id`, укажите для свойства `creator` колонку `author_id` в `resultMap` и `created_by` в `writeMap`. Ключи строки результата всегда читаются точно. Псевдонимы, не совпадающие с именами настроенных колонок политики, могут отличаться только регистром. После исправления карты перегенерируйте маппер.

Например, при `tenantColumn="tenant_id"` и `tenantParam="tenant"` запрос `SELECT s.offset FROM samples s ORDER BY s.offset LIMIT 1 OFFSET 0` получит `WHERE tenant_id = :tenant` перед `ORDER BY`. Оба вхождения `s.offset` обозначают колонку. Оставляйте в запросе одну инструкцию. Если незакрытый комментарий, непарная скобка или исполняемый комментарий MySQL мешает определить место для фильтра, Archetype сообщит об ошибке до выполнения запроса.

### Сигнатура метода

Если указан `interface`, парсер сверяет каждый запрос с методом, в том числе унаследованным. Например, для `find(string $code, int $year)` порядок аргументов останется тем же, даже если в SQL сначала встречается `#{year}`. Без интерфейса порядок аргументов определяется по маппингу.

Для `criteria`, `projection` и `pagination` нужен интерфейс. Укажите в методе параметр того типа, который задаёт соответствующий `id`. Например, запросу с `pagination="UserPage"` подходит `findUsers(UserPage $page): array`. Если интерфейса нет, полная компиляция завершится с ошибкой до записи PHP-файлов.

Объявляйте методы экземпляра с возвратом по значению. Параметр можно передать по ссылке, например `read(int &$id): ?int`. В записи `&read(int $id)` ссылка относится уже к результату. Такой метод репозиторий реализовать не может.

Имена параметров сохраняются и при именованном вызове. Например, метод `increment(int &$sql): int` с запросом `SELECT #{sql} + 1` можно вызвать как `$repo->increment(sql: $number)`. При `$number = 7` метод вернёт `8`, а в `$number` останется `7`. Для служебных переменных генератор подберёт свободные имена, даже если в сигнатуре уже есть `sql`, `client` или `value`. При записи объект по-прежнему может получить сгенерированный ключ, а переданный итератор расходуется при чтении.

Используйте один тип, например `int`, или тип с допустимым `null`, например `?User`. Объединения вроде `int|string`, пересечения `Countable&Iterator` и их сочетания парсер отклоняет целиком. В ошибке будет указано, какой тип и в каком методе нужно изменить. Для вариативных аргументов, например `int ...$ids`, используйте [foreach](dynamic-sql-reference.md#foreach).

В типе параметра `self` обозначает интерфейс, в котором объявлен метод. Возвращать этот интерфейс из запроса нельзя, даже если его имя записано явно. Для чтения объекта укажите тип из карты результата. Типы результата `static` и `never` тоже не поддерживаются.

Генератор сохраняет значения параметров интерфейса по умолчанию. Ссылки на `self::` и `parent::` разрешаются в классе или интерфейсе, объявившем метод. Можно использовать доступные константы и варианты `enum`. Приватная константа и создание объекта через `new` в значении по умолчанию не поддерживаются. Для такого объекта передавайте аргумент явно или создавайте его в вызывающем коде.

## resultMap

`id` карты используется в `<select resultMap="…">`, а `type` задаёт класс объекта. Атрибуты `insert`, `update` и `delete` указывают [Unit of Work](unit-of-work.md), какими запросами сохранять этот объект. Если вы только читаете данные, их можно опустить.

```xml
<resultMap id="UserMap" type="App\User\User"
           idStrategy="generated"
           persistMissingId="insert"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="status" column="status" cast="enum:App\UserStatus"/>
</resultMap>
```

### Атрибуты resultMap

| Атрибут | Обязательный | Значения | Описание |
|---------|:---:|----------|----------|
| `id` | Да | string | Уникальный ID в маппере |
| `type` | Да | FQCN | Класс сущности |
| `idStrategy` | | `assigned\|generated` | Источник ключа (по умолчанию `assigned`) |
| `persistMissingId` | | `error\|insert` | Как `persist()` обрабатывает объект без ключа (только при `generated`) |
| `insert` | | string | Имя запроса `<insert>` |
| `update` | | string | Имена запросов `<update>` через запятую |
| `delete` | | string | Имена запросов `<delete>` через запятую |
| `cacheUsage` | | `read_only\|nonstrict_read_write\|read_write` | Задаёт стратегию L2 для явного поиска по ключу |
| `cacheRegion` | | string | Имя региона объектов. Требует `cacheUsage`, по умолчанию совпадает с `type` |
| `readAccess` | | `getter\|reflection\|mixed` | Переопределение чтения |
| `writeAccess` | | `setter\|reflection\|mixed` | Переопределение записи |
| `assign` | | `setter\|reflection` | Как присваивать связи и отдельно полученный ключ в этой карте. [Пример с сеттером](result-mapping.md#чем-assign-отличается-от-writeaccess) |
| `constructor` | | `auto\|explicit\|none` | Переопределение конструктора |

### Атрибуты id / result

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `property` | Да | Имя свойства в сущности |
| `column` | Да | Имя колонки в SQL-результате |
| `cast` | | Приведение типа |
| `converter` | | Класс конвертера (метод `from()`) |
| `secret` | | `true\|false`. При `true` нужен `converter` поля или общий `secretConverter` |
| `readAccess` | | `getter\|reflection\|mixed` |
| `writeAccess` | | `setter\|reflection\|mixed` |
| `assign` | | На отдельном поле задаёт способ записи значения, как `writeAccess`. Разные значения на одном поле вызовут ошибку |
| `getter` | | Имя метода при `readAccess="getter"` |
| `setter` | | Имя метода при `writeAccess="setter"` |

### Значения cast

| Cast | Описание |
|------|----------|
| `int`, `float`, `string`, `bool` | Простое приведение |
| `strict:int`, `strict:float`, `strict:string`, `strict:bool` | [Проверка типа и диапазона](type-conversion.md). Для дробей сохраняются ограничения точности `float` |
| `enum:FQCN` | `FQCN::from($value)` |
| `enum:FQCN::method` | `FQCN::method($value)` |
| `class:FQCN` | `new FQCN($value)` |
| `class:FQCN::method` | `FQCN::method($value)` |

Для поля выберите `converter` или `cast`. При чтении `NULL` проходит без преобразования. При подготовке параметра через `propertyMap` правило применяется и к `null`. XSD проверяет написание `cast`, а компилятор дополнительно отклоняет зарезервированные PHP-имена классов. В [описании типов](type-conversion.md) есть примеры с перечислениями и классами.

## constructor

Если порядок аргументов важен, перечислите свойства в том порядке, в котором их принимает конструктор. В примере сначала передаётся `id`, затем `email`.

```xml
<resultMap id="UserMap" type="App\User\User" constructor="explicit">
  <constructor>
    <arg property="id"/>
    <arg property="email"/>
  </constructor>
  <id property="id" column="id"/>
  <result property="email" column="email"/>
</resultMap>
```

| Стратегия | Описание |
|-----------|----------|
| `auto` | Маппер сопоставляет имена параметров конструктора с `property` в `<id>`, `<result>` и `<embeddable>` |
| `explicit` | Порядок задаётся через `<constructor><arg property="..."/></constructor>` |
| `none` | Объект создаётся без вызова конструктора |

Режим задаётся на `mapper`, `resultMap` или `embeddableMap`. После изменения конструктора, в том числе у родителя, [повторите генерацию](result-mapping.md#когда-вызывается-конструктор).

## discriminator

Значение из колонки `type` определяет класс объекта. При `dog` маппер выберет `DogMap` и прочитает ещё и породу. Неизвестное значение при `default="error"` вызовет исключение.

```xml
<resultMap id="AnimalMap" type="App\Animal">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <discriminator column="type" default="error">
    <case value="dog" resultMap="DogMap"/>
    <case value="cat" resultMap="CatMap"/>
  </discriminator>
</resultMap>

<resultMap id="DogMap" type="App\Dog">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="breed" column="breed"/>
</resultMap>

<resultMap id="CatMap" type="App\Cat">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="lives" column="lives" cast="int"/>
</resultMap>
```

| Атрибут | Описание |
|---------|----------|
| `column` | Колонка, объявленная в `<id>` или `<result>` этой карты |
| `default` | `error` (`RuntimeException` при неизвестном значении) или `base` (объект базового типа) |

### Порядок запросов при наследовании

| Стратегия | Откуда читает `SELECT` | Как задать запись |
|---|---|---|
| STI | Одна таблица на всю иерархию | Обычно достаточно одного запроса на операцию |
| JTI | `JOIN` базовой и дочерней таблиц | Перечислите запросы через запятую. При вставке обычно нужна сначала базовая строка, при удалении — дочерняя |
| TPC | `UNION ALL` по таблицам конкретных типов | Обычно у каждого типа свой запрос |

Маппер выполняет запросы слева направо в порядке, указанном в карте. Примеры для трёх схем есть в разделе [Наследование](inheritance-mapping.md).

## embeddableMap

Сумма и валюта могут лежать в двух колонках одной строки. Карта собирает из них один объект `Money`. Если обе колонки содержат `NULL`, в примере получится `null`.

```xml
<embeddableMap id="MoneyMap" type="App\Money"
               constructor="explicit"
               nullIfAll="true">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Уникальный ID |
| `type` | Класс вложенного объекта |
| `nullIfAll` | Вернуть `null`, когда все поля равны `NULL` |
| `nullIfAny` | Вернуть `null`, когда хотя бы одно поле равно `NULL` |
| `constructor` | `auto\|explicit\|none` |
| `readAccess`, `writeAccess` | Как в resultMap |

## embeddable в resultMap

Префикс `price_` добавляется к именам из `MoneyMap`. Запрос для `ProductMap` должен вернуть `id`, `price_amount` и `price_currency`. Так можно [использовать одну карту](embeddables.md) для нескольких денежных сумм в одном объекте.

```xml
<resultMap id="ProductMap" type="App\Product">
  <id property="id" column="id"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>
```

| Атрибут | Описание |
|---------|----------|
| `property` | Имя свойства в сущности |
| `map` | ID `embeddableMap` |
| `columnPrefix` | Префикс для колонок (опционально) |

## propertyMap

Когда встречается `#{user.email}`, маппер должен прочитать адрес из объекта. В примере чтение `email` пойдёт через геттер, даже если у объекта есть публичное поле.

```xml
<propertyMap id="UserProps" type="App\User\User" access="auto">
  <property name="id" access="reflection"/>
  <property name="email" access="getter"/>
  <property name="createdAt" converter="App\Converter\DateTimeToUnix"/>
  <property name="uuid" cast="string"/>
</propertyMap>
```

| access | Описание |
|--------|----------|
| `auto` | Сначала геттер, затем публичное свойство, затем доступ через рефлексию |
| `getter` | `get{Name}()` / `is{Name}()` |
| `property` | Публичное свойство |
| `reflection` | Чтение объявленного свойства через Reflection, в том числе непубличного |
| `method` | Произвольный метод (требует атрибут `method`) |

Явную карту выбирает `writeMap.propertyMap`. Обе карты должны описывать один тип. Без явной ссылки компилятор берёт первую `propertyMap` для объявленного класса аргумента. Если класс заранее неизвестен, например для `object`, элемента `foreach` или `bulkParam`, маппер выбирает карту по фактическому классу объекта.

Если точного совпадения нет, применяется карта самого конкретного родительского класса или интерфейса. Правило распространяется и на поля `secret="true"`. Если подходят две карты несвязанных типов, укажите карту для конкретного класса. При неоднозначности компилятор сообщит об ошибке для известного класса, а маппер остановится до SQL для динамического аргумента.

| Вход | Что происходит с параметром SQL |
|---|---|
| Объект ожидаемого типа | Маппер читает свойство и применяет правило поля. При отсутствии правила передаёт значение как есть. |
| Массив или посторонний объект на месте `writeParam` | Сигнатура отклоняет вызов до SQL, даже если все ветки с полями пропущены. |
| Свободный массив без карты в методе без интерфейса, элемент `foreach` или `bulkParam` | Ключ должен существовать. Значение передаётся как есть, в том числе `null`, `0`, `"0"` и `false`. |
| Отсутствующее свойство | Для известного класса ошибку выдаёт компилятор. Динамический доступ проверяет конкретный объект при чтении. |
| `null` вместо объекта | Допустим при соответствующей сигнатуре интерфейса. В SQL передаётся `NULL` без обращения к свойству. |
| Свойство со значением `null` | Действуют [правила преобразования при записи](type-conversion.md#преобразование-параметров-sql). |

## writeMap

Карта задаёт, какие поля можно использовать при вставке и изменении. Например, у `id` в этой карте стоит `never`, у `status` — `update`. Пример совместного применения с маской полей есть в [руководстве по частичному обновлению](../cookbook/partial-updates.md).

```xml
<writeMap id="UserWrite" type="App\User\User">
  <field property="id" column="id" write="never"/>
  <field property="email" column="email" write="both"/>
  <field property="status" column="status" write="update"/>
</writeMap>
```

| write | Описание |
|-------|----------|
| `insert` | Только при INSERT |
| `update` | Только при UPDATE |
| `both` | INSERT и UPDATE (по умолчанию) |
| `never` | Игнорируется |

### Как связать карту с аргументом

В `insert`, `update` и `delete` имя объекта задаёт `writeParam`. При наличии интерфейса компилятор может вывести его по единственному параметру типа `writeMap.type`. Без интерфейса укажите `writeParam` и путь к полю. Отдельное имя `#{quantity}` в этом случае означало бы самостоятельный аргумент. Для коллекции и скалярных привязок используйте другие параметры.

В [примере остатков](../../../tests/fixtures/xml/examples/write-argument.xml) генератор создаёт метод `store(\stdClass $row)`. Вызов `$mapper->store((object) ['units' => '0'])` передаст целое число `0` в `:row__quantity`.

```xml
<mapper namespace="App\Stock">
  <propertyMap id="Fields" type="stdClass">
    <property name="units" cast="strict:int"/>
  </propertyMap>
  <writeMap id="Stock" type="stdClass" propertyMap="Fields">
    <field property="units" column="quantity"/>
  </writeMap>
  <insert id="store" writeMap="Stock" writeParam="row">
    INSERT INTO stock (quantity) VALUES (#{row.quantity})
  </insert>
</mapper>
```

После обновления перегенерируйте маппер и классы доступа к данным вместе. В `explain --json` раздел `inputs` показывает тип аргумента, имя свойства и правило преобразования.

## sql / include

```xml
<sql id="UserColumns">id, email, name</sql>

<select id="getUser" resultMap="UserMap">
  SELECT <include refid="UserColumns"/>
  FROM users WHERE id = #{id}
</select>
```

Объявляйте `<sql>` непосредственно внутри `<mapper>`. Вставить его с помощью `<include>` можно в запрос или в другой фрагмент. Если фрагменты ссылаются друг на друга по кругу, генерация остановится.

В `<include>` укажите `refid`. Внутри допустимы только пробельные символы и XML-комментарии. Текст фрагмента вставляется без дополнительных пробелов. Если между словами нужен разделитель, оставьте его в запросе или фрагменте.

Один фрагмент можно использовать и внутри `<foreach>`, и снаружи. В каждой точке вставки действуют свои аргументы, элементы и индексы циклов.

### Размер раскрытых фрагментов

При компиляции одного входного маппера суммируется объём всех вставок в операторы, включая варианты профилей. Предел задаёт `ARCHETYPE_MAPPER_MAX_XML_BYTES`, по умолчанию 10 МиБ. Размер самого XML проверяется отдельно. Каждое включение учитывает байты декодированного текста с пробелами и CDATA, имена динамических элементов, имена и значения их атрибутов, а также содержимое вложенных включений. XML-комментарии и сам тег `<include>` в сумму не входят. Для каждой верхнеуровневой динамической инструкции в неиспользуемых фрагментах объём её включений проверяется отдельно.

Ровно на границе сборка проходит. При превышении компилятор сообщает `Expanded SQL includes exceed … bytes` и указывает фрагмент. После обновления ошибка возможна даже для небольшого XML с повторными вставками. Сократите число повторений либо увеличьте лимит для доверенной сборки с достаточным запасом памяти. При этом вы разрешите и более крупные входные XML-файлы.

## select

Для объекта укажите `resultMap`, для скаляра или строки в виде массива — `resultType`. Вместе их задать нельзя. Пример ниже берёт блокировку при чтении и требует открытой транзакции.

```xml
<select id="getUser" resultMap="UserMap" client="default"
        lock="update" lockWait="nowait">
  SELECT id, email, name FROM users WHERE id = #{id}
</select>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода (обязательно) |
| `resultMap` | ID resultMap |
| `resultType` | `int\|float\|string\|bool\|array` |
| `client` | Имя клиента (по умолчанию `default`) |
| `lock` | `update\|share` — [блокировка строк](pessimistic-locking.md) в транзакции выбранного клиента |
| `lockWait` | `nowait\|skip_locked` (требует `lock`) |
| `stream` | `true\|false`. Читать строки последовательно |
| `readOnly` | `true\|false`. Пропустить карту идентичности и создание снимка |
| `lookup` | `cache` назначает [запрос по ID для L2](l2-cache.md#запрос-по-id-для-l2). `primaryKey` дополнительно включает [поиск в Identity Map перед SQL](identity-map.md#поиск-по-первичному-ключу). Требуются `resultMap` и типизированный интерфейс |
| `noIdentity` | `true\|false`. Отключить карту идентичности и создание снимка |
| `cacheTtl` | Срок хранения результата запроса в секундах. Укажите положительное целое число |
| `cacheRegion` | Имя региона запросов. Требует `cacheTtl` |
| `cacheMode` | `normal\|get\|put\|refresh`. Режим кэша запросов, требует `cacheTtl` |
| `criteria` | ID `<criteria>` |
| `projection` | ID `<projection>` |
| `pagination` | ID `<pagination>` |
| `softDelete` | `true\|false`. Применять ли фильтр мягкого удаления |
| `withDeletedParam` | Имя аргумента типа `bool`. Значение `true` включает в выборку удалённые строки |
| `policyScopeParam` | Имя параметра с `PolicyScopeProvider` |
| `globalFilter` | Дополнительный фильтр на уровне select |
| `applyGlobalFilter` | `true\|false`. Применять ли `globalFilter` маппера |
| `applyTenantScope` | `true\|false`. Применять ли фильтр организации из `<mapper>` |
| `profile` | Профиль SQL для генерации |
| `textSubstitution` | Режим `${}` |

### Сочетания атрибутов чтения

- `stream="true"` нельзя сочетать с `resultType="array"`.
- `cacheTtl` нельзя сочетать с `stream="true"` или `lock`.
- Для `lock` откройте транзакцию до вызова маппера. Блокирующий запрос нельзя использовать с `lookup` или как загрузчик кэшируемой коллекции.
- `stream/readOnly/noIdentity` не поддерживаются для `resultMap` со связями.
- `withDeletedParam` требует включённого фильтра мягкого удаления и параметра метода типа `bool`.
- `cacheRegion` и `cacheMode` у запроса требуют `cacheTtl`. Кэш объектов в `resultMap` настраивается отдельно.

### Общий фильтр для нескольких выборок

Для статического `<select>` компилятор добавляет в SQL условие организации, затем `globalFilter` маппера и запроса, затем проверку мягкого удаления. Условия попадают перед внешними `ORDER BY` и `LIMIT`. Значения параметров, в том числе идентификатор организации, передаются при каждом вызове.

При `policyScopeParam` постоянные фильтры остаются в шаблоне. Метод добавляет условие провайдера при вызове. При `withDeletedParam` аргумент управляет только проверкой мягкого удаления. Например, значение `true` позволяет увидеть удалённые записи своей организации с учётом `globalFilter`.

Для динамического SQL и текстовой подстановки компилятор объединяет постоянные условия и группирует альтернативы с `OR`. Метод находит внешний `WHERE` в собранном запросе, за один проход вставляет готовое условие и затем применяет необязательные фильтры.

Имена свойств внутри плейсхолдера могут совпадать с ключевыми словами SQL. Например, `#{scope.union}` обозначает свойство аргумента `scope`.

Парсер отклонит `UNION`, `INTERSECT` или `EXCEPT` на верхнем уровне, если к запросу нужно добавить фильтр организации, мягкого удаления, `policyScopeParam` или `globalFilter`. Условие в конце составного запроса могло бы затронуть только последнюю ветку.

Передавайте в `SqlPolicyScope` и `Query::where()` одно логическое выражение. В самом условии эти операции тоже запрещены на верхнем уровне. В подзапросе в скобках они разрешены, например `id IN (SELECT id FROM a UNION SELECT id FROM b)`.

Передавайте в `SqlPolicyScope` условие без комментариев. Область доступа может применяться на разных подключениях, поэтому `--текст` и `#` вне кавычек считаются возможным началом комментария. Для `textSubstitution="raw"` используйте только доверенный SQL. Укажите `ProviderCapabilities::$dialect` в собственном клиенте или выберите диалект при сборке. Если диалект неизвестен и границы строки или комментария зависят от СУБД, метод остановится до отправки запроса с обязательным фильтром.

Например, провайдер может вернуть `new SqlPolicyScope('region_id = :region', [':region' => 3])`. В `getBindings()` ключ будет записан как `region`. Область может сослаться на значение, уже привязанное методом. В таком случае пропустите этот ключ в своём массиве. При занятом имени `orgId` ключи `orgId` и `:orgId` приведут к конфликту, а `::orgId` нарушает [правила имён](bindable-query.md#что-передаёт-bindablequery).

После обновления заново сгенерируйте мапперы с фильтрами строк, особенно в режиме `auto`. Запишите исполняемые условия обычным SQL. В режимах `auto`, `mysql` и `mariadb` компилятор отклоняет исполняемые комментарии `/*! … */` и `/*M! … */` в `globalFilter` и там, где они мешают добавить статический фильтр. Если комментарий появился в динамической ветви, метод учитывает цель сборки или диалект клиента. PostgreSQL и SQLite трактуют его как обычный блочный комментарий. Для MySQL, MariaDB и неизвестного диалекта метод останавливается до отправки неоднозначного запроса.

Если обе выборки возвращают одинаковую колонку для фильтра, оберните их в подзапрос. Здесь фильтр `deleted_at IS NULL` относится к результату обеих веток. Для метода `countVisible(): int` понадобятся две таблицы с колонкой `deleted_at`.

```xml
<mapper namespace="App\Directory" interface="App\Directory\Repository"
        softDeleteColumn="deleted_at">
  <select id="countVisible" resultType="int">
    SELECT COUNT(*)
    FROM (
      SELECT deleted_at FROM users
      UNION ALL
      SELECT deleted_at FROM guests
    ) AS people
  </select>
</mapper>
```

Если условия различаются, задайте их в каждой ветке явно и проверьте, что в каждой исключены недоступные строки.

### Сброс кэша после записи

У `insert`, `update` и `delete` по умолчанию включён сброс всех регионов запросов текущего маппера. Для точечного сброса задайте `cacheEvictRegions="users.list, users.detail"`. Указывать можно только регионы, которые используются в `select` с `cacheTtl` в этом маппере. Параметр `cacheEvict="false"` отключает сброс и несовместим с `cacheEvictRegions`. См. [кэш запросов](l2-cache.md#границы-видимости).

## insert

В этом примере PostgreSQL возвращает `id`, а маппер записывает его в свойство объекта. Другие варианты и поведение при ошибке присваивания описаны в [разделе о ключах](xml-mapping.md#кто-назначает-ключ-при-вставке).

```xml
<insert id="insertUser" keyProperty="id" returning="id">
  INSERT INTO users (email, name) VALUES (#{user.email}, #{user.name})
</insert>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода (обязательно) |
| `client` | Имя клиента |
| `keyProperty` | Свойство для записи сгенерированного ID |
| `keyFromParam` | Взять ключ из параметра метода |
| `returning` | Имя колонки или `*` для `RETURNING` в PostgreSQL, SQLite и поддерживающих эту операцию версиях MariaDB |
| `resultMap` | ID resultMap (только при `returning="*"`) |
| `assignToParam` | Записать результат RETURNING в параметр |
| `writeMap` | ID writeMap |
| `writeParam` | Имя параметра для writeMap |
| `bulkParam` | Параметр `array` или `iterable` для пакетной вставки |
| `upsert` | Синтаксис обработки конфликтов `pg` или `mysql` |
| `upsertConflict` | Колонки для проверки конфликта через запятую (только с `upsert`) |
| `upsertUpdate` | Колонки для обновления через запятую (только с `upsert`) |

При `returning="id"` компилятор добавляет `RETURNING id` к статическому запросу при сборке. Если место вставки зависит от аргументов, метод добавит секцию после сборки SQL и применения политик вставки. Не дублируйте её в самом SQL. Конфликт с секцией из подстановки определяется до выполнения запроса.

Для `returning` допустимы `*` и имя колонки, в том числе с квалификатором. В `<selectKey>` допустим порядок `AFTER` и тип результата `int` или `string`. Значение `0` в этих атрибутах вызывает ошибку при проверке XML.

### Пакетная вставка и конфликты ключей

- `bulkParam` нельзя комбинировать с `returning`, `selectKey`, `keyProperty`, `keyFromParam`, `assignToParam`.
- `bulkParam` и `upsert` поддерживаются только для статического SQL (без динамического SQL и `${...}`).
- Директива `upsert` требует одного внешнего `INSERT`. В этом запросе недоступны `selectKey`, `keyProperty`, `keyFromParam`, `INSERT OR ...` и явно написанные секции конфликта. В смешанном маппинге задайте директиву в XML.
- Укажите в `upsertConflict` хотя бы одну колонку. Оба списка принимают простые имена без кавычек через запятую. Повторы без учёта регистра сохраняют первое написание. Без `upsert` оба атрибута запрещены.
- Для связи с `insertBatch` используйте обычную вставку. Общий результат UPSERT не подтверждает состояние каждого дочернего объекта. `bulkParam` с UPSERT допустим у самостоятельной команды, которой не нужно сбрасывать идентичности или кэшируемые коллекции по элементам.

В новую строку попадают все значения `VALUES`, включая добавленные политиками организацию и поля аудита. При конфликте только колонки из `upsertUpdate` получают предложенные значения. Например, `upsertUpdate="note,updated_by"` меняет текст и последнего редактора, сохраняя автора `created_by`.

При автоматических политиках вставки укажите список колонок и один источник `VALUES`. Можно передать несколько кортежей. Внешние `UNION`, `EXCEPT` и `INTERSECT` после `VALUES` запрещены, поскольку политика не охватывает все источники.

| Синтаксис | При конфликте | С `tenantColumn` и `tenantParam` |
| --- | --- | --- |
| `pg` со списком изменений | `ON CONFLICT (...) DO UPDATE` | Колонка организации обязательна в `upsertConflict` и запрещена в `upsertUpdate`. |
| `pg` без `upsertUpdate` или с пустым списком | `DO NOTHING` | Допустима глобальная цель. Пропуск может выдать существование значения у другой организации. |
| `mysql` с любым списком | `ON DUPLICATE KEY UPDATE`. При пустом списке первая колонка `upsertConflict` присваивается самой себе. Возможен запуск триггеров обновления. | Ошибка компиляции. Любой подходящий уникальный индекс может определить строку, в том числе при самообновлении. |

Проверьте [составной ключ организации](../cookbook/multi-tenancy.md#выберите-ключ-для-upsert) в самой БД. Используйте `NOT NULL` для организации и согласуйте сравнение её идентификаторов с приложением. Триггеры и ограничения SQLite с `ON CONFLICT REPLACE` не должны менять другие строки. Конфликт по другому ключу может завершиться ошибкой. Компилятор не запрашивает схему БД.

Без автоматической политики, в том числе при `applyTenantScope="false"`, приложение само передаёт и проверяет организацию. В общей таблице MySQL и MariaDB включите её в каждый применимый уникальный индекс, исключите её изменение и убедитесь, что все совпадения указывают на одну строку. Если вы сами написали секцию конфликта, за её условия и последствия отвечает приложение. Добавление организации в `VALUES` ограничивает только вставку.

Для получения ключа из `ON CONFLICT DO UPDATE` укажите `returning="id"`. При `DO NOTHING` пропущенная строка даёт `null` для метода с необязательным ключом. Для `upsert="mysql"` компилятор отклоняет неявные ключи `int` и `string`. Значение `lastInsertId` не позволяет надёжно определить затронутую строку. Используйте `void` или `bool`. Положительное число затронутых строк даёт `true`, отличить вставку от обновления по нему нельзя.

Для PostgreSQL и SQLite укажите `upsert="pg"`, для MySQL и MariaDB — `upsert="mysql"`. В одном маппере допустимы оба варианта. Для разных вариантов одного метода используйте `profile`. При фиксированной цели компилятор проверяет совместимость выбранного профиля с СУБД. При вызове метода клиент проверяет поддержку операции через `FEATURE_UPSERT`.

В режиме `auto` компилятор учитывает правила каждой СУБД из выбранной группы. Например, SQLite читает `[#{note}]` как имя колонки, а PostgreSQL воспринимает `#{idx}` в `items[#{idx}]` как параметр индекса массива. Клиент получает только привязки для своего варианта SQL. Для запроса `put` из файла `tags.xml` их покажет команда `php vendor/bin/archetype explain --in tags.xml --statement put --dialect sqlite --json`.

При UPSERT атрибут `returning` доступен только для `pg`. Если в SQL уже есть `RETURNING`, компилятор вставит секцию обработки конфликта перед ним. Совмещать такой запрос с атрибутом `returning` нельзя.

## selectKey

Если приложению нужен отдельный запрос для получения ключа, поместите его в `<selectKey>`. Он выполнится после вставки. В примере используется функция MySQL.

```xml
<insert id="insertUser">
  INSERT INTO users (email) VALUES (#{user.email})
  <selectKey order="AFTER" resultType="int" keyProperty="id">
    SELECT LAST_INSERT_ID()
  </selectKey>
</insert>
```

| Атрибут | Описание |
|---------|----------|
| `order` | Только `AFTER` |
| `resultType` | `int\|string` |
| `keyProperty` | Свойство для записи ключа |
| `keyFromParam` | Взять из параметра (тело пустое) |

Если метод принимает два объекта, укажите получателя как `keyProperty="user.id"`. В `add(User $user, User $source)` можно передать в `INSERT` значение `#{source.id}` и записать только что полученный ключ в `$user`. Если второй аргумент нигде не используется, компилятор сообщит его имя.

## update

Выражение в `SET` увеличивает версию в базе. Сравнение в `WHERE` защищает от перезаписи более свежих данных. [Проверка числа строк и обновление версии в объекте](optimistic-locking.md) выполняются при записи через `UnitOfWork`. При прямом вызове метода проверяйте его результат самостоятельно.

```xml
<update id="updateUser" optimisticLock="true" versionProperty="version">
  UPDATE users SET name = #{user.name}, version = #{user.version} + 1
  WHERE id = #{user.id} AND version = #{user.version}
</update>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода (обязательно) |
| `client` | Имя клиента |
| `writeMap` | ID writeMap |
| `writeParam` | Имя параметра для writeMap |
| `bulkParam` | Параметр `array` или `iterable` для пакетного обновления |
| `optimisticLock` | При `true` маппер в `UnitOfWork` выбрасывает исключение, если запрос не затронул ни одной строки |
| `versionProperty` | Свойство версии. При успешной записи через `UnitOfWork` увеличивается на единицу |

## delete

Здесь удаляется сама строка. Для [мягкого удаления](../cookbook/soft-deletes.md) используйте `UPDATE`, который заполняет дату удаления.

```xml
<delete id="deleteUser">
  DELETE FROM users WHERE id = #{id}
</delete>
```

| Атрибут | Описание |
|---------|----------|
| `id` | Имя метода (обязательно) |
| `client` | Имя клиента |
| `writeMap` | ID writeMap |
| `writeParam` | Имя параметра для writeMap |
| `bulkParam` | Параметр `array` или `iterable` для пакетного удаления |

Для `<update>` и `<delete>` действуют общие правила.

- `writeParam` без `writeMap` — ошибка.
- `bulkParam` не поддерживается с динамическим SQL и `${...}`.
- У `<update>` атрибут `versionProperty` требует `optimisticLock="true"`.

## Общие правила

Для `bulkParam="rows"` обязателен хотя бы один плейсхолдер вида `#{rows.id}`. Каждый элемент коллекции передаёт поля для одной операции. Параметры вроде `#{tenantId}` относятся ко всему вызову. Атрибут сам по себе транзакцию не открывает. См. [руководство по пакетным операциям](../tutorials/batch-operations.md) и [правила сброса при частичной записи](l2-cache.md#если-пакет-записался-частично).

### Плейсхолдеры

| Запись | Откуда берётся значение |
|---|---|
| `#{name}` | Скалярный параметр метода |
| `#{param.prop}` | Свойство объекта. Поддерживается один уровень вложенности |
| `#{prop}` | Сокращение при одном объектном аргументе, если имя свойства не занято параметром метода |
| `${name}` | Текстовая подстановка по правилам [`textSubstitution`](dynamic-sql-reference.md) |

### Объект как параметр SQL

Метод может принять `User` целиком. В XML укажите имя аргумента и одно свойство. Для запуска в [проекте из первого урока](../tutorials/getting-started.md) сохраните классы и интерфейс отдельно в `src/Blog`, а `posts.xml` поместите в корень проекта.

#### `src/Blog/User.php`

```php
<?php
declare(strict_types=1);

namespace App\Blog;

final class User
{
    public function __construct(public int $id) {}
}
```

#### `src/Blog/Post.php`

```php
<?php
declare(strict_types=1);

namespace App\Blog;

final class Post
{
    public int $id;
    public int $userId;
}
```

#### `src/Blog/Posts.php`

```php
<?php
declare(strict_types=1);

namespace App\Blog;

interface Posts
{
    /** @return list<Post> */
    public function getPostsByUser(User $user): array;
}
```

#### `posts.xml`

```xml
<mapper namespace="App\Blog" interface="App\Blog\Posts">
  <resultMap id="PostMap" type="App\Blog\Post">
    <id property="id" column="id"/>
    <result property="userId" column="user_id"/>
  </resultMap>
  <select id="getPostsByUser" resultMap="PostMap">
    SELECT id, user_id FROM blog_posts WHERE user_id = #{user.id} ORDER BY id
  </select>
</mapper>
```

#### Проверка на SQLite

Выполните в корне проекта команду генерации.

```sh
php vendor/bin/archetype codegen --in posts.xml --out var/generated --dialect sqlite
```

Добавьте этот блок в конец `run.php` из первого урока. После запуска `php run.php` под значениями температуры появятся строки `11,12` и `21`.

```php
$db->update('CREATE TABLE blog_posts (id INTEGER PRIMARY KEY, user_id INTEGER)');
$db->insert('INSERT INTO blog_posts VALUES (11, 1), (12, 1), (21, 2)');
$posts = \App\Blog\BlogRegistry::create($clients, new \Archetype\Mapper\SessionContext());
$user = new \App\Blog\User(1);
echo implode(',', array_column($posts->getPostsByUser($user), 'id')), PHP_EOL;
$user->id = 2;
echo implode(',', array_column($posts->getPostsByUser($user), 'id')), PHP_EOL;
```

В сгенерированном `BlogDataAccess` условие станет `WHERE user_id = :user__id`. При каждом вызове в параметры попадёт текущее значение `$user->id`. Для открытого `getId()` без обязательных аргументов автоматический режим выберет вызов геттера. Явные правила `propertyMap` задают способ доступа и преобразования.

`#{id}` сначала ищет аргумент `$id`. Если его нет, сокращение допустимо при единственном объектном аргументе. Для двух объектов укажите путь явно. В `test` и `bind` действуют те же правила. `#{userId}` не означает `#{user.id}`. Цепочки вроде `#{user.profile.id}` не поддерживаются.

Для известного класса опечатка `#{user.typo}` останавливает сборку. Для `object`, `stdClass` и динамических свойств чтение зависит от фактического объекта. При `?User $user` значение `null` передаётся в SQL как `NULL`. Если нужно пропустить предикат, оберните его в `<if test="user != null">`.

При динамическом чтении отсутствующее свойство вызывает ошибку. Существующее свойство со значением `null` даёт SQL `NULL`. Для типизированной маски `array $fields` в `<if test="fields.email">` отсутствие ключа по-прежнему пропускает ветку. Если указали `getter="customerNumber"` при `readAccess="getter"`, будет вызван именно `customerNumber()`, в том числе через `__call`.

**Загрузка коллекции из строки.** В `<collection property="posts" column="id" select="getPostsByUserId"/>` аргумент берётся из колонки родительской строки. Для такой связи объявите метод `getPostsByUserId(int $userId)` с `#{userId}`. Прямой вызов с `User` и загрузка связи принимают разные входы. Общий SQL можно вынести в `<sql>` и подключить через `<include>`.

Для проверки выполните `php vendor/bin/archetype explain --in posts.xml --statement getPostsByUser --json`. Поле `inputs` показывает путь и способ чтения, `variants` — имя параметра драйвера.

### Нормализация SQL

Парсер объединяет соседний текст, CDATA и статические `include` до поиска параметров. XML-комментарии не прерывают SQL-литерал. Например, `SELECT 'a<!-- пояснение -->#{p}'` возвращает строку `a#{p}` и не требует аргумента `p`. Это же правило действует для `${p}`. Не разрывайте кавычки и блочные комментарии динамическими тегами. Завершайте строчный комментарий переводом строки перед динамическим тегом.

При нормализации сохраняются пробелы внутри литералов и значимые переводы строк. У PostgreSQL `#` может быть оператором, у MySQL и MariaDB он начинает комментарий. Для переносимого строчного комментария используйте `-- ` с пробелом. Параметр, встречающийся только в комментарии выбранного диалекта, не передаётся драйверу. Сигнатура метода общая для обоих вариантов.

При `--dialect pg` у запроса `SELECT 5 /* a /* b */ #{ghost} */ + #{n}` один аргумент `n`. Внешний блок заканчивается на втором `*/`. Эти границы сохраняются при добавлении фильтра, даже если внутри комментария встречается `ORDER BY`. Компилятор проверяет закрытие блока и в запросах без параметров. В `auto` вложение вызывает ошибку до проверки сигнатуры. Для разных СУБД оставьте один уровень комментария, например `/* a и b */`.

Выбранные [правила кавычек](cli-reference.md) действуют при разборе и при добавлении фильтров, проекции, сортировки, пагинации и блокировки. Например, при `--dialect mysql` текст `'it\'s ORDER BY x'` останется строкой целиком. Для `upsert` эти же правила действуют и внутри `<include>`.

### Что проверить перед генерацией

Запустите [диагностику](diagnostics.md). Если ошибка указывает на карту или запрос, начните с соответствующей группы.

- **Имена и ссылки.** Каждое свойство и колонка в карте должны быть однозначны. Проверьте, что ссылки на `resultMap`, фрагменты `sql` и запросы ведут к существующим элементам. Циклы в `include` и во владении объектами недопустимы.
- **Поля.** Для `secret="true"` задайте `converter` на поле или `secretConverter` на маппере. На одном поле нельзя сочетать `converter` и `cast`.
- **Аргументы.** Сверьте имена в `#{…}` с сигнатурой метода. Во всём SQL маппинга, включая `globalFilter`, `selectKey` и `empty`, используйте `#{param}` вместо `:param`. Проверьте [границы параметров](dynamic-sql-reference.md#как-соединяются-фрагменты-sql) при пропуске веток. Аргумент для `policyScopeParam` должен реализовать `PolicyScopeProvider`.
- **Общие условия.** `globalFilter` должен содержать выражение без `;` и `${…}`. Настройте `tenantColumn` вместе с `tenantParam`.
- **Аудит.** Если указана хотя бы одна колонка автора (`auditCreatedByColumn` или `auditUpdatedByColumn`), задайте `auditActorParam`. Если обе колонки отсутствуют, уберите этот параметр.

Сочетания, зависящие от операции, перечислены в разделах [select](#select), [insert](#insert), [update](#update) и [delete](#delete). [XSD для IDE](../../../resources/xsd/mapper-v1.xsd) проверяет локальные правила, в том числе режимы записи, доступ к свойствам, дубли полей и параметры загрузки связей. `maxDepth`, `batchChunk` и `cacheTtl` принимают положительные десятичные числа до `PHP_INT_MAX`. Схема использует верхнюю границу для 64-разрядной платформы.

Компилятор PHP проверяет маппинг независимо от XSD. Он учитывает сочетания атрибутов, например `lazy` с `maxDepth` и `converter` с `cast`, разрешает ссылки между файлами, сверяет сигнатуры PHP и проверяет граф для выбранных профилей.

## См. также

- [Как связать SQL с методом PHP](xml-mapping.md)
- [Связи между объектами](association-mapping.md)
- [Как кэшировать объекты, запросы и коллекции](l2-cache.md)
- [Условия и циклы в динамическом SQL](dynamic-sql-reference.md)
- [Все разделы документации](../index.md)
