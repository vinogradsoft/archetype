# Как загрузить связи пакетом и избежать N+1

Лента содержит сто публикаций разных авторов. Сначала вы загружаете список публикаций, затем для каждой отдельно запрашиваете автора. Получается 101 запрос. Эту ситуацию обычно называют N+1.

При `batch="true"` маппер сначала собирает ключи авторов. Если они помещаются в один пакет, вместо ста походов за авторами достаточно одного. Вместе с самой лентой получится два запроса. При `batchChunk="25"` те же сто ключей потребуют четырёх пакетов и пяти запросов в сумме.

Пакетная загрузка полезна и в обратную сторону, когда нужно показать авторов со всеми публикациями. В [уроке о связях](../tutorials/working-with-relations.md) можно сравнить её с `JOIN` на одних данных и посмотреть, что произойдёт при `LIMIT 1`.

## Базовая настройка

Задайте типы результатов в интерфейсе. Здесь оба запроса возвращают списки. Класс `App\Post\Post` содержит поля `id`, `title` и `author` типа `?App\User\User`. У пользователя есть `id` и `username`.

```php
namespace App\Queries\Basic;

interface Queries
{
    public function posts(): array;
    public function findUsersByIds(array $ids): array;
}
```

```xml
<mapper namespace="App\Queries\Basic" classPrefix="Post" interface="App\Queries\Basic\Queries">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="user_id"/>
    <result property="username" column="username"/>
  </resultMap>

  <resultMap id="PostMap" type="App\Post\Post">
    <id property="id" column="id"/>
    <result property="title" column="title"/>
    <association property="author"
                 select="findUsersByIds"
                 column="user_id"
                 batch="true"/>
  </resultMap>

  <select id="posts" resultMap="PostMap">
    SELECT id, title, user_id FROM posts ORDER BY id
  </select>

  <select id="findUsersByIds" resultMap="UserMap">
    SELECT id AS user_id, username
    FROM users
    WHERE id IN
    <foreach collection="ids" item="id" open="(" close=")" separator=",">
      #{id}
    </foreach>
  </select>
</mapper>
```

Обратите внимание на `id AS user_id` во втором запросе. В таблице авторов ключ называется `id`, в публикации — `user_id`. Благодаря псевдониму маппер может сопоставить результат с исходной публикацией. Если один автор написал две заметки, у обеих будет ссылка на того же автора.

## Как связать два запроса

Базовые требования одинаковы для `<association>` и `<collection>`. Укажите `select` и `column`. Сочетать `batch="true"` и `lazy="true"` нельзя. Если нужен отдельный запрос для пакета, укажите его имя в `selectBatchId`.

Пакетный запрос возвращает список по `resultMap`. Для метода подходят типы результата `array`, `iterable` или `mixed`. Аргумент у метода один — список ключей типа `array` или `iterable`. Имя параметра можно указать через `batchParam`. Если оно пропущено, парсер берёт имя единственного параметра. Это ограничение касается и параметров, которые добавили бы фильтры. Если один ID может встретиться у двух компаний, используйте составной ключ.

### Для ключевых колонок

Для `association` верните ключевые столбцы из `column` под теми же именами и сопоставьте их в `resultMap`. Учитывайте `columnPrefix` у вложенных полей.

Для каждой `<collection select="…" batch="true">` выберите один из двух вариантов ниже, в том числе при работе без L2. Без выбора компилятор отклонит пакетную связь. Чтобы загружать по одному владельцу, оставьте обычный `select` и удалите `batch`, `selectBatchId` и лишние параметры пакета. Правила для `association` и коллекций, которые собираются из одного JOIN, сохраняются.

### Позиция аргумента в порции

Пусть `offers(string $code, float $rate)` выбирает предложения по коду и ставке. Если СУБД сравнивает строки без учёта регистра, предложение с кодом `APR` подходит и для `apr`. Запрос `offersByKeys(array $keys)` должен вернуть его для каждой подходящей позиции.

```xml
<collection property="offers" column="{code=code,rate=rate}" select="offers"
            selectBatchId="offersByKeys" batch="true" batchPositionColumn="list_pos"
            batchChunk="40"/>

<select id="offers" resultMap="Offer">
  SELECT id, code, rate FROM offers
  WHERE code = #{code} AND rate = #{rate} ORDER BY id
</select>
<select id="offersByKeys" resultMap="Offer">
  <foreach collection="keys" item="key" index="pos" separator=" UNION ALL " empty="error">
    SELECT #{pos} AS list_pos, id, code, rate FROM offers
    WHERE code = #{key.code} AND rate = #{key.rate}
  </foreach>
  ORDER BY list_pos, id
</select>
```

Маппер убирает попадания в кэш, собирает одинаковые аргументы и нумерует каждую порцию с нуля. Для ключей `[A, B, C, A]` при попадании B позиции 0 и 1 относятся к A и C. У обеих ссылок на A один результат. SQL должен воспроизводить состав, повторы и порядок одиночного запроса. При равенстве значений сортировки добавьте уникальный критерий. Общий `LIMIT` может обрезать чужой список.

В `batchPositionColumn` укажите отдельный псевдоним. Он удаляется до гидратации. Не занимайте им ID, дискриминатор, поле версии или колонку вложенной связи. Допустимы целое и его точная десятичная запись в пределах порции. Отсутствие позиции в строке, `NULL`, `"01"`, дробь и выход за границы прерывают загрузку. Повторные псевдонимы может скрыть драйвер. Проверить, что автор SQL вернул все строки с верными номерами, можно сравнением с одиночной загрузкой.

При одном столбце привязывайте `#{key}`. Для нескольких нужен `selectBatchId` с именованными компонентами. У двух запросов должны совпадать клиент, правила видимости и карта результата. Запрос можно описать в `#[Select]` с `#[ResultMap]`, параметры связи остаются в XML. При единственном методе списка эталоном служит его вызов с одним исходным значением. Тип массива не задаёт преобразования отдельной колонки.

### Точные целые ключи

Для обычного целочисленного внешнего ключа можно сохранить короткий `IN`. Подтвердите, что сравнение, хранение и возврат всех компонентов сохраняют точное целое в диапазоне PHP. Одной сигнатуры `int` недостаточно. Например, в MySQL и MariaDB целому `1` могут соответствовать значения `"1"` и `"01"` текстовой колонки.

```xml
<collection property="posts" column="user_id" select="postsByUser"
            batch="true" keyComparison="exactInteger" batchChunk="100"/>

<select id="postsByUser" resultMap="Post">
  SELECT id, user_id, title FROM posts WHERE user_id IN
  <foreach collection="ids" item="id" open="(" close=")" separator="," empty="error">
    #{id}
  </foreach>
  ORDER BY user_id, id
</select>
```

Верните `user_id` под тем же именем и сопоставьте его в карте `Post`. Компилятор принимает прямой `IN` по колонке или кортежу с одним `foreach`, простой проекцией и сортировкой по колонкам. При отдельном одиночном запросе требуются прямые равенства, та же таблица, проекция и порядок внутри списка. Для `ABS`, дополнительных фильтров, JOIN, строк и смешанных ключей используйте позицию.

Без объявленного типа на входе требуется PHP `int`. Из результата можно взять также строку, которая без изменений преобразуется в целое и обратно. Все компоненты должны указывать на один ключ текущей порции. Нарушение прерывает загрузку.

Поток и другие непрозрачные значения не участвуют в поиске по кэшу и его заполнении. Каждый такой аргумент, как и пару PDO `[значение, тип]` при промахе, маппер передаёт в отдельной порции из одного элемента. Остальные промахи обрабатываются вместе. Подробности о типах и переходе на `c3:` есть в [справочнике L2](l2-cache.md#коллекции).

### Форма элемента в `foreach`

При одном столбце маппер передаёт плоский список, например `[7, 9]`. Для `column="user_id"` и `column="{ids=user_id}"` с параметром `ids` используйте `item="id"` и `#{id}`. Попытка привязать `#{id.user_id}` приведёт к ошибке разбора.

## Составные ключи

При нескольких столбцах маппер передаёт список именованных массивов, например `[['id' => 7, 'tenantId' => 3]]`. Имена элементов задаёт левая часть каждой пары в `column`. Обращайтесь к ним по имени, например `#{key.tenantId}`. Парсер проверяет прямые привязки элементов в `foreach`, включая вложенные условия.

В следующем примере `id` пользователя уникален только внутри арендатора. Объявите оба поля идентификатора в `UserMap` и верните их в основном запросе. Для пакетной загрузки нужен отдельный `selectBatchId`.

Добавьте поле `tenantId` в `App\User\User`.

```php
namespace App\Queries\Scoped;

interface Queries
{
    public function posts(): array;
    public function findUserByIdAndTenant(int $id, int $tenantId): ?\App\User\User;
    public function findUsersByIdAndTenant(array $keys): array;
}
```

```xml
<mapper namespace="App\Queries\Scoped" classPrefix="Post" interface="App\Queries\Scoped\Queries">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="user_id"/>
    <id property="tenantId" column="tenant_id"/>
    <result property="username" column="username"/>
  </resultMap>

  <resultMap id="PostMap" type="App\Post\Post">
    <id property="id" column="id"/>
    <result property="title" column="title"/>
    <association property="author"
                 select="findUserByIdAndTenant"
                 selectBatchId="findUsersByIdAndTenant"
                 batch="true"
                 batchParam="keys"
                 column="{id=user_id, tenantId=tenant_id}"/>
  </resultMap>

  <select id="posts" resultMap="PostMap">
    SELECT id, title, user_id, tenant_id FROM posts ORDER BY id
  </select>

  <select id="findUserByIdAndTenant" resultMap="UserMap">
    SELECT u.id AS user_id, u.tenant_id AS tenant_id, u.username
    FROM users u
    WHERE u.id = #{id} AND u.tenant_id = #{tenantId}
  </select>

  <select id="findUsersByIdAndTenant" resultMap="UserMap">
    SELECT u.id AS user_id, u.tenant_id AS tenant_id, u.username
    FROM users u
    WHERE (u.id, u.tenant_id) IN
    <foreach collection="keys" item="key" open="(" close=")" separator=",">
      (#{key.id}, #{key.tenantId})
    </foreach>
  </select>
</mapper>
```

Метод `findUserByIdAndTenant` получает значения `id` и `tenantId` отдельно. Метод `findUsersByIdAndTenant` получает только `keys`.

## Как выбрать размер пакета

`batchChunk` задаёт максимальное число ключей в одном вызове. Для ста пятидесяти ключей при таком ограничении достаточно одного пакета.

```xml
<association property="author"
             select="findUsersByIds"
             column="user_id"
             batch="true"
             batchChunk="200"/>
```

Укажите положительное целое число. Без пакетной операции чтения или записи парсер отклонит `batchChunk`. При выборе значения проверьте число параметров в готовом SQL. Например, для двухкомпонентного ключа пакет из 200 пар может потребовать 400 параметров. Учитывайте ограничения драйвера и измеряйте время на характерной выборке.

Для `batchPositionColumn` по умолчанию берётся 40 аргументов, максимум 500. Для `exactInteger` лимита в 40 ключей нет. План ограничивает число привязок значением 32 766. В примере со ставкой на пару приходится три привязки. При повторе позиции учитывается каждое вхождение. Для длинных запросов, вложенных циклов или более строгих ограничений драйвера уменьшите размер порции. Если MySQL запрещает повторно открыть временную таблицу в `UNION ALL`, прочитайте её один раз через JOIN со списком позиций. Соотнесите каждую позицию с исходным предикатом, сохранив типы привязок.

## Как маппер распределяет результат

При вложенных связях маппер собирает строки всех порций и попаданий в кэш, затем заполняет граф. Для [рекурсивной связи](association-mapping.md#как-ограничить-рекурсивное-чтение) одна такая загрузка занимает один уровень `maxDepth` независимо от `batchChunk`.

После чтения основного списка маппер запрашивает связанные данные и группирует их по ключу. У составного ключа учитывается порядок параметров одиночного запроса. В строковых ключах сохраняются значимые ведущие нули.

| Связь | Один или несколько результатов | Совпадений нет |
| --- | --- | --- |
| `association` | Первый объект группы | `null` |
| `collection` | Вся группа | Пустая коллекция |

При `collectionClass` маппер заполнит [ваш класс коллекции](../cookbook/custom-collections.md). При `backref` один элемент может ссылаться только на одного владельца. Конфликт владельцев или разные аргументы одного владельца на одном пути приводят к ошибке. Данные одного ID должны совпадать во всех списках. Плоская карта сохраняет повторные ID, вложенная объединяет строки одного ID внутри каждого списка. Списки попадают в L2 после успешной загрузки всех порций, гидратации и присваиваний. Если у одиночной связи неожиданно вернулось несколько строк, проверьте уникальность ключа в самой базе.

## Пакетная запись дочерних объектов

`batch="true"` определяет способ чтения. Для записи коллекции с `ownership="owned"` отдельно указываются методы `insertBatch`, `updateBatch`, `deleteBatch` или `detachBatch`. Если нужно указать имена их аргументов, используйте соответственно `insertBatchParam`, `updateBatchParam`, `deleteBatchParam` и `detachBatchParam`.

```xml
<collection property="projects"
            resultMap="ProjectMap"
            columnPrefix="project_"
            ownership="owned"
            insertBatch="insertProjectsBatch"
            updateBatch="updateProjectsBatch"
            deleteBatch="deleteProjectsBatch"
            batchChunk="1000"/>
```

Эти методы применяются только к `<collection ownership="owned">`. Укажите целевую `resultMap` на самой коллекции. Её можно использовать вместе с `select`, который возвращает тот же тип. `detachBatch` работает только с `deleteMode="detach"`.

Пакетный метод принимает только коллекцию. Если хотя бы одной дочерней карте нужна организация или для операции нужен автор, выберите [поэлементную запись с контекстом](unit-of-work.md#пакетная-запись-и-контекст-организации). Общий справочник можно по-прежнему записывать пакетами.

Для `insertBatch` ключ каждого дочернего объекта должен быть известен до
вставки. Один возвращённый ключ нельзя распределить между строками.
Если у целевой карты или хотя бы одного варианта `discriminator` задано
`idStrategy="generated"`, используйте отдельную вставку для каждого объекта.
Маппер проверяет класс, наличие ID и смену ключа управляемого объекта до
отправки порции. Внутри одной порции вставки или обновления ID должны быть
уникальны. Для отката уже отправленных порций нужна общая транзакция.

После вставки маппер регистрирует каждый объект и его снимок. При обновлении
он исключает устаревший экземпляр с тем же ключом. Для простого `CASE` по ID
генератор определяет, какие поля можно пометить записанными. Например, здесь
в снимке изменится только `name`.

```xml
<update id="updateProjectsBatch">
  UPDATE projects
  <set>
    name = CASE id
    <foreach collection="items" item="project" separator=" ">
      WHEN #{project.id} THEN #{project.name}
    </foreach>
    END
  </set>
  WHERE id IN
  <foreach collection="items" item="project" open="(" close=")" separator=",">
    #{project.id}
  </foreach>
</update>
```

Для вычисления вроде `UPPER(#{project.name})`, дополнительного фильтра или
другой формы SQL маппер исключает затронутые объекты и снимки из сессии.
Перечитайте строки перед следующей правкой. Если в том же `flush()` ожидает
автоматическое обновление исключённого объекта, ORM прерывает запись,
чтобы сохранить результат вычисления. В стандартном транзакционном режиме
вся операция откатывается.

## Как выбрать способ чтения

| Что нужно показать | Откуда взять связанные строки |
| --- | --- |
| Обязательные данные в той же строке | `JOIN` с картой результата. Дополнительных запросов нет. |
| Список с большим числом связанных объектов | Пакет по ключам. Количество дополнительных запросов зависит от числа пакетов. |
| Отдельную карточку, только если её откроют | [Отложенная загрузка](lazy-loading.md). Первый вызов метода может потребовать запроса. |
| Связь одного объекта отдельным запросом | `select` без пакета. При переходе к списку проверьте количество обращений к базе. |

## См. также

- [Маппинг отношений](association-mapping.md)
- [Ленивая загрузка](lazy-loading.md)
- [Unit of Work](unit-of-work.md)
- [Главная](../index.md)
