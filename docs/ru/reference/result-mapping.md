# Как из строки получается объект

В таблице `weather_stations` есть столбцы `station_key` и `degrees_c`. Объект `Station` в [первом уроке](../tutorials/getting-started.md) называет эти значения `code` и `temperature`. Их соответствие задаёт `resultMap`. Чтение строки и заполнение объекта по этой карте называют гидрацией.

```xml
<resultMap id="StationMap" type="App\Weather\Station" update="changeTemperature">
  <id property="code" column="station_key"/>
  <result property="temperature" column="degrees_c" cast="int"/>
</resultMap>
```

Для строки с `station_key = 'MSK-01'` и `degrees_c = '12'` маппер прочитает ключ `'MSK-01'` и запишет в `temperature` целое число `12`. У `<id>` есть дополнительная роль. По нему маппер узнаёт уже загруженную станцию и может использовать тот же экземпляр при повторном чтении.

Если у столбца в `SELECT` есть псевдоним, укажите в `column` именно его. Например, для `SELECT degrees_c AS degrees` карта должна читать `column="degrees"`.

## Атрибуты resultMap

Указывайте `id` карты в запросе, например `<select id="readStation" resultMap="StationMap">`. Тип метода определит, нужен один объект или список. Для числа, строки и результата в виде массива достаточно [`resultType`](xml-mapping.md).

| Атрибут | Обязательный | Значения | Примечание |
|---------|:---:|----------|------------|
| `id` | Да | Идентификатор | Уникальное имя карты |
| `type` | Да | Полное имя класса | Класс сущности |
| `idStrategy` | | `assigned` / `generated` | По умолчанию `assigned` |
| `persistMissingId` | | `error` / `insert` | Только с `idStrategy="generated"` |
| `insert` | | Имена запросов через запятую | Порядок вставок |
| `update` | | Имена запросов через запятую | Порядок обновлений |
| `delete` | | Имена запросов через запятую | Порядок удалений |
| `constructor` | | `auto` / `explicit` / `none` | По умолчанию наследуется от маппера |
| `readAccess` | | `reflection` / `getter` / `mixed` | Чтение свойств объекта |
| `writeAccess` | | `reflection` / `setter` / `mixed` | Как заполнять поля объекта из строки SQL |
| `assign` | | `reflection` / `setter` | Как присваивать связи и отдельно полученный ключ после вставки |

## Атрибуты id и result

| Атрибут | Обязательный | Примечание |
|---------|:---:|------------|
| `property` | Да | Имя свойства сущности |
| `column` | Да | Колонка SQL-результата |
| `cast` | | Встроенное преобразование |
| `converter` | | Полное имя класса конвертера |
| `secret` | | При `true` применяется конвертер поля или `secretConverter` маппера |
| `readAccess` | | `reflection` / `getter` / `mixed` |
| `writeAccess` | | `reflection` / `setter` / `mixed` |
| `assign` | | На отдельном поле задаёт способ записи значения в это поле. Предпочитайте `writeAccess` |
| `getter` | | Только при `readAccess="getter"` |
| `setter` | | Только при `writeAccess="setter"` |

## Кто назначает идентификатор

Если приложение заранее знает ID, оставьте `idStrategy="assigned"` и установите свойство перед `add()`. Так мы создаём пользователя в [уроке про запись](../tutorials/using-unit-of-work.md).

Если ключ выдаёт база, выберите `idStrategy="generated"`. Парсер потребует ровно один `<id>`. Укажите, как вставка вернёт созданное значение, и проверьте ID у объекта после `flush()`. Ключ понадобится, например, для вставки связанных строк.

При обычном вызове `persist()` маппер ожидает, что объект уже имеет ключ. По умолчанию его отсутствие приводит к ошибке. Если для генерируемого ключа вызов без ID должен означать вставку, задайте `persistMissingId="insert"` и имя запроса `insert` в `resultMap`. При `assigned` атрибут `persistMissingId` недопустим.

## Когда вызывается конструктор

| `constructor` | Как создаётся объект |
| --- | --- |
| `none` | Без вызова конструктора. Этот режим действует, если настройка отсутствует и у карты, и у маппера. |
| `auto` | По именам аргументов `__construct` и свойств из `id`, `result` и `embeddable` |
| `explicit` | В порядке `<arg>`, перечисленных в `<constructor>` |

Для `auto` и `explicit` класс с публичным конструктором должен быть доступен при разборе. `explicit` требует блока `<constructor>`. Его аргументы ссылаются на объявленные поля или вложенные объекты. Например, в следующей карте конструктор пользователя принимает адрес почты.

```xml
<resultMap id="UserMap" type="App\User\User"
           idStrategy="generated"
           persistMissingId="insert"
           constructor="explicit"
           insert="insertUser" update="updateUser" delete="deleteUser">
  <constructor>
    <arg property="email"/>
  </constructor>

  <id property="id" column="id"/>
  <result property="email" column="email"/>
  <result property="status" column="status" cast="enum:App\User\UserStatus"/>
  <result property="secretEmail" column="secret_email" secret="true"/>
</resultMap>
```

Это фрагмент другого маппера. Для него нужны класс пользователя с соответствующими свойствами, перечисление `UserStatus`, запросы записи и `secretConverter` на `<mapper>`. У поля `secretEmail` задано `secret="true"`. Обработку при записи задайте также в [`propertyMap`](type-conversion.md).

## Как выбирается доступ к свойствам

Названия `readAccess` и `writeAccess` относятся к объекту PHP. При загрузке строки маппер **записывает** значение в объект. При получении ключа или создании снимка он **читает** его из объекта.

Сначала учитывается настройка поля, затем карты, затем маппера. Для чтения доступны `reflection`, `getter` и `mixed`, для записи — `reflection`, `setter` и `mixed`. По умолчанию имена методов строятся из свойства. Например, для `temperature` это `getTemperature()` и `setTemperature()`.

```xml
<result property="temperature" column="degrees_c" cast="int"
        readAccess="getter" getter="degrees"
        writeAccess="setter" setter="setDegrees"/>
```

Такую настройку имеет смысл использовать, если в вашем классе действительно есть методы `degrees()` и `setDegrees()`. Для открытых свойств из первого урока достаточно исходной карты.

### Чем assign отличается от writeAccess

На уровне `<mapper>` и `<resultMap>` эти настройки можно сочетать. Например, имя автора нужно записать прямо в свойство, а список публикаций передать методу `setPosts()`. Покажем это на [примере с двумя способами загрузки](../tutorials/working-with-relations.md).

Добавьте в класс `App\Feed\Author` метод с временным выводом для проверки.

```php
public function setPosts(array $posts): void
{
    echo 'setPosts ', count($posts), PHP_EOL;
    $this->posts = $posts;
}
```

В `mappers/feed/batched.xml` добавьте `writeAccess="reflection"` и `assign="setter"` к открывающему тегу карты `BatchedAuthor`. Оставьте остальные поля и запросы без изменений.

```xml
<resultMap id="BatchedAuthor" type="App\Feed\Author"
           writeAccess="reflection" assign="setter">
  <id property="id" column="id" cast="int"/>
  <result property="name" column="name"/>
  <collection property="posts" select="postsByAuthor"
              column="user_id" batch="true" batchChunk="100"/>
</resultMap>
```

Повторите [генерацию и запуск `feed.php`](../tutorials/working-with-relations.md#сравните-результаты). Сразу после `batched` станут видны три строки — `setPosts 2`, `setPosts 1` и `setPosts 0`. Последняя строка показывает, что для Ada метод получил пустой массив. Для `id` и `name` сеттеры не потребовались. Вывод `joined` остался прежним.

После проверки верните исходную карту, повторите генерацию и уберите временный метод из `Author`.

При вставке `assign` определяет и способ записи отдельно полученного ID. Если маппер получает всю строку через `returning="*"` и заполняет объект по карте результата, действуют правила `writeAccess` для полей.

У отдельного `<id>` или `<result>` атрибут `assign` задаёт тот же способ записи, что и `writeAccess`. Если на одном поле эти атрибуты различаются, парсер сообщит о конфликте. Чтобы настройку поля было проще отличить от настройки связей, используйте для поля `writeAccess`.

### Чтение ключей и снимков

Для извлечения идентификаторов, снимков и значений графа записи генератор выбирает способ чтения при сборке маппера. Явный `readAccess="getter"` вызывает метод чтения, а `readAccess="reflection"` использует `MapperHelper::readKey`.

При `mixed` или без явного режима генератор читает известное публичное свойство напрямую через `($entity->name ?? null)`. Для неинициализированного свойства результатом будет `null`. Для непубличных свойств, свойств с хуками, классов с `__get` или `__isset` и элементов пакета без известного типа сохраняется чтение через `MapperHelper::readKey`.

При привязке параметров SQL генератор также может подобрать публичный `getName()` или `isActive()` по соглашению. Если снимок и SQL должны читать одно и то же вычисленное значение, укажите `readAccess="getter"` явно.

## Если карта не проходит проверку

Внутри одной карты проверьте повторы `property` и `column`. Для вложенного значения используйте [`embeddable`](embeddables.md) или [связь](association-mapping.md). Нельзя обозначить вложенное свойство точкой в `<result property="…">`.

Если указываете собственное имя метода в `getter` или `setter`, задайте на том же поле `readAccess="getter"` или `writeAccess="setter"` соответственно. Для одного поля выбирайте один [способ преобразования](type-conversion.md) — `cast` либо `converter`.

[Элементы XML](xml-mapping-reference.md) · [Карта идентичности](identity-map.md) · [Разбор ошибок](troubleshooting.md)
