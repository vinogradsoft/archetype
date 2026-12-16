# Наследование

Archetype поддерживает полиморфную гидрацию через `<discriminator>` в `resultMap`.
STI/JTI/TPC задаются не отдельным флагом, а комбинацией SQL и DML-цепочек.

## Как это устроено

Базовый `resultMap` объявляет `discriminator` и направляет гидрацию в дочерние `resultMap` по значению колонки:

```xml
<resultMap id="AnimalMap" type="App\Animal">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>

  <discriminator column="type" default="error">
    <case value="dog" resultMap="DogMap"/>
    <case value="cat" resultMap="CatMap"/>
  </discriminator>
</resultMap>
```

## `<discriminator>`: контракт

### Атрибуты

| Атрибут | Обязательный | Значение |
|---------|:---:|----------|
| `column` | Да | имя колонки discriminator |
| `default` | | `error` (по умолчанию) или `base` |

### `<case>`

| Атрибут | Обязательный | Значение |
|---------|:---:|----------|
| `value` | Да | discriminator value |
| `resultMap` | Да | target resultMap для данного value |

## Что валидирует parser

Для `resultMap` с discriminator:

- должен быть минимум один `<id>`;
- `column` должен быть валидным identifier;
- `column` должен реально присутствовать в базовом `resultMap` (в `id/result/embeddable`-колонках);
- должен быть минимум один `<case>`;
- `case resultMap` должен существовать;
- nested discriminator запрещён (target resultMap не может иметь свой discriminator);
- один target `resultMap` нельзя использовать в двух разных discriminator-root;
- у базового и дочернего `resultMap` должны совпадать свойства и колонки `<id>` в том же порядке.
- Если типы доступны автозагрузчику, каждый вариант должен быть конкретным классом, совместимым с базовым типом. При `default="base"` базовый класс тоже должен быть конкретным.

## Выбор класса по строке

При создании и обновлении объекта маппер сначала читает колонку дискриминатора с учётом префикса. Целое число `1` и строка `"1"` из PDO выбирают один `<case value="1">`. Строка `"01"` выбирает отдельный вариант. Если колонки нет в результате SQL, маппер сообщает об ошибке независимо от `default`.

Значение без подходящего варианта при `default="error"` вызывает `RuntimeException`. При `default="base"` маппер использует базовый класс. При обновлении существующего объекта выбранный класс должен совпадать с текущим, иначе маппер выбросит `LogicException` до записи полей.

При доступе к свойствам через рефлексию ORM учитывает приватные поля родительских классов. Если свойство объявлено в нескольких классах иерархии, используется ближайшее объявление. То же правило применяется при привязке параметров, создании снимка и присвоении сгенерированного ключа.

## Single Table Inheritance (STI)

Все типы в одной таблице. Обычно по одному statement на операцию.

```xml
<resultMap id="DogMap" type="App\Dog">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>
  <result property="barks" column="barks"/>
</resultMap>

<resultMap id="CatMap" type="App\Cat">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>
  <result property="lives" column="lives"/>
</resultMap>

<select id="getAnimals" resultMap="AnimalMap">
  SELECT id, type, name, barks, lives
  FROM animals
</select>
```

## Joined Table Inheritance (JTI)

База в основной таблице, subtype-поля в дочерних таблицах.
В дочерних `resultMap` обычно задаются цепочки statement через запятую.

```xml
<resultMap id="DogMap" type="App\Dog"
           insert="insertAnimal,insertDog"
           update="updateAnimal,updateDog"
           delete="deleteDog,deleteAnimal">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>
  <result property="barks" column="barks"/>
</resultMap>
```

Порядок вызовов выполняется строго слева направо:

- `insert`: обычно `base -> child`;
- `delete`: обычно `child -> base`;
- `update`: порядок определяется вами в списке.

## Table Per Class (TPC)

Каждый subtype хранится в своей таблице.
Для полиморфного select обычно используется `UNION ALL` с явным alias discriminator-колонки.

```xml
<select id="getAnimal" resultMap="AnimalMap">
  SELECT id, 'eagle' AS type, name, wing_span, NULL AS swim_speed
  FROM eagles
  WHERE id = #{id}
  UNION ALL
  SELECT id, 'penguin' AS type, name, NULL AS wing_span, swim_speed
  FROM penguins
  WHERE id = #{id}
</select>
```

## Identity Map и UoW в иерархии

Для discriminator-иерархии parser приводит `identityType` к базовому типу.
Это значит:

- `Dog` и `Cat` из одного hierarchy хранятся в identity map под одним `type` (base type);
- `attach/merge` и snapshot-store (`UnitOfWork`) используют общий identity namespace иерархии;
- поведение подтверждается интеграционными тестами codegen (`STI/JTI/TPC`).

При вызове `insertGraph()`, `updateGraph()`, `deleteGraph()`, `attach()` и `merge()`
маппер выбирает объявление для точного класса объекта. Порядок `resultMap` в XML
на выбор SQL не влияет. Если для подтипа нет операции записи, вызов завершается
ошибкой. Владелец коллекции с `discriminator` использует ту же маршрутизацию
при каскадной записи каждого элемента и удалении через `removeOrphans()`.
Связь принимает объекты объявленного класса и перечисленных вариантов.
Одного наследования в PHP недостаточно. Пакетный SQL задаётся на самой связи
и обрабатывает всю порцию целиком. Для всех вариантов действует общий
[кеш корневой карты](l2-cache.md).

## Ограничения и практические правила

- `default="error"` даёт fail-fast на неожиданный discriminator (`RuntimeException`).
- `default="base"` полезен, если хотите принимать неизвестные subtype как базовый класс.
- Для JTI/TPC порядок DML-цепочек полностью на вашей стороне: runtime их не переставляет.
- Для TPC следите, чтобы все ветки `UNION ALL` возвращали совместимый набор колонок с корректными alias.
- Если в XML меняете `case`/resultMap-структуру, держите `id`-свойства base/child строго синхронными.

## См. также

- [ResultMap и гидрация](result-mapping.md)
- [XML mapping reference](xml-mapping-reference.md#discriminator)
- [XML mapping](xml-mapping.md)
- [Главная](../index.md)
