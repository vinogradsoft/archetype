# 🧬 Наследование

Маппинг иерархий классов: Single Table Inheritance (STI), Joined Table Inheritance (JTI), Table Per Class (TPC).

---

## 📋 Содержание

1. [Общий принцип](#-общий-принцип)
2. [Discriminator](#-discriminator)
3. [Single Table Inheritance (STI)](#-single-table-inheritance-sti)
4. [Joined Table Inheritance (JTI)](#-joined-table-inheritance-jti)
5. [Table Per Class (TPC)](#-table-per-class-tpc)
6. [Сравнение стратегий](#-сравнение-стратегий)

---

## 🎯 Общий принцип

Archetype поддерживает три стратегии маппинга иерархий наследования через элемент `<discriminator>`. Все три стратегии используют одну и ту же XML-конструкцию — различается только SQL и структура таблиц.

Базовый `resultMap` содержит `<discriminator>`, который по значению колонки направляет гидрацию на нужный дочерний `resultMap`:

```xml
<resultMap id="BaseMap" type="App\Base">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <discriminator column="type" default="error">
    <case value="child_a" resultMap="ChildAMap"/>
    <case value="child_b" resultMap="ChildBMap"/>
  </discriminator>
</resultMap>
```

---

## 🔀 Discriminator

### Атрибуты `<discriminator>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `column` | ✅ | Колонка с типом записи |
| `default` | | Поведение при неизвестном значении |

### Значения default

| Значение | Описание |
|----------|----------|
| `error` | Бросить исключение (по умолчанию) |
| `base` | Использовать базовый resultMap |

### Элемент `<case>`

| Атрибут | Обязательный | Описание |
|---------|:---:|----------|
| `value` | ✅ | Значение колонки-дискриминатора |
| `resultMap` | ✅ | ID resultMap для этого типа |

### Правила валидации

- Колонка discriminator **должна** быть объявлена как `<result>` в базовом resultMap
- Каждый дочерний resultMap **должен** иметь те же `<id>` свойства, что и базовый
- Вложенные discriminator (discriminator внутри дочернего resultMap) **не поддерживаются**
- Один resultMap не может использоваться в нескольких discriminator
- Минимум один `<case>` обязателен

---

## 📋 Single Table Inheritance (STI)

Все типы хранятся в **одной таблице**. Специфичные поля дочерних типов будут `NULL` для остальных.

### Схема БД

```sql
CREATE TABLE animals (
    id    SERIAL PRIMARY KEY,
    type  VARCHAR(20) NOT NULL,  -- discriminator
    name  VARCHAR(100) NOT NULL,
    barks INT,                   -- только для Dog
    lives INT                    -- только для Cat
);
```

### Сущности

```php
class Animal
{
    public int $id;
    public string $type;
    public string $name;
}

class Dog extends Animal
{
    public int $barks;
}

class Cat extends Animal
{
    public int $lives;
}
```

### XML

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

<select id="getAnimal" resultMap="AnimalMap">
  SELECT id, type, name, barks, lives
  FROM animals
  WHERE id = #{id}
</select>
```

### Поведение

```php
$animals = $mapper->getAnimals();
// Возвращает массив Animal, Dog, Cat в зависимости от type

$animal = $mapper->getAnimal(1);
// Если type='dog' → объект Dog
// Если type='cat' → объект Cat
// Если type='fish' → RuntimeException (default="error")
```

---

## 🔗 Joined Table Inheritance (JTI)

Общие поля — в **базовой таблице**, специфичные — в **дочерних таблицах**. Связь через одинаковый `id`.

### Схема БД

```sql
CREATE TABLE animals (
    id    SERIAL PRIMARY KEY,
    type  VARCHAR(20) NOT NULL,
    name  VARCHAR(100) NOT NULL
);

CREATE TABLE dogs (
    id    INT PRIMARY KEY REFERENCES animals(id),
    barks INT NOT NULL
);

CREATE TABLE cats (
    id    INT PRIMARY KEY REFERENCES animals(id),
    lives INT NOT NULL
);
```

### XML

Ключевое отличие — в дочерних resultMap указаны **несколько statement через запятую**:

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

<resultMap id="DogMap" type="App\Dog"
           insert="insertAnimal,insertDog"
           update="updateAnimal,updateDog"
           delete="deleteDog,deleteAnimal">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>
  <result property="barks" column="barks"/>
</resultMap>

<resultMap id="CatMap" type="App\Cat"
           insert="insertAnimal,insertCat"
           update="updateAnimal,updateCat"
           delete="deleteCat,deleteAnimal">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>
  <result property="lives" column="lives"/>
</resultMap>
```

### SELECT с JOIN

```xml
<select id="getAnimals" resultMap="AnimalMap">
  SELECT a.id, a.type, a.name, d.barks, c.lives
  FROM animals a
  LEFT JOIN dogs d ON d.id = a.id
  LEFT JOIN cats c ON c.id = a.id
</select>
```

### DML — по несколько statement на операцию

```xml
<!-- INSERT: сначала базовая, потом дочерняя -->
<insert id="insertAnimal">
  INSERT INTO animals (id, type, name)
  VALUES (#{id}, #{type}, #{name})
</insert>

<insert id="insertDog">
  INSERT INTO dogs (id, barks)
  VALUES (#{id}, #{barks})
</insert>

<insert id="insertCat">
  INSERT INTO cats (id, lives)
  VALUES (#{id}, #{lives})
</insert>

<!-- UPDATE: обновляем обе таблицы -->
<update id="updateAnimal">
  UPDATE animals SET type = #{type}, name = #{name} WHERE id = #{id}
</update>

<update id="updateDog">
  UPDATE dogs SET barks = #{barks} WHERE id = #{id}
</update>

<!-- DELETE: сначала дочерняя (FK), потом базовая -->
<delete id="deleteDog">
  DELETE FROM dogs WHERE id = #{id}
</delete>

<delete id="deleteAnimal">
  DELETE FROM animals WHERE id = #{id}
</delete>
```

### Порядок выполнения

| Операция | Порядок | Почему |
|----------|---------|--------|
| INSERT | `insertAnimal`, `insertDog` | Базовая таблица первой (FK) |
| UPDATE | `updateAnimal`, `updateDog` | Порядок не критичен |
| DELETE | `deleteDog`, `deleteAnimal` | Дочерняя первой (FK) |

> 💡 Archetype выполняет statement в том порядке, в котором они перечислены в атрибуте.

---

## 📦 Table Per Class (TPC)

Каждый тип — в **отдельной таблице** со всеми полями. Базовой таблицы нет.

### Схема БД

```sql
CREATE TABLE eagles (
    id        SERIAL PRIMARY KEY,
    type      VARCHAR(20) NOT NULL,
    name      VARCHAR(100) NOT NULL,
    wing_span FLOAT NOT NULL
);

CREATE TABLE penguins (
    id         SERIAL PRIMARY KEY,
    type       VARCHAR(20) NOT NULL,
    name       VARCHAR(100) NOT NULL,
    swim_speed FLOAT NOT NULL
);
```

### XML

```xml
<resultMap id="BirdMap" type="App\Bird">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>
  <discriminator column="type" default="error">
    <case value="eagle" resultMap="EagleMap"/>
    <case value="penguin" resultMap="PenguinMap"/>
  </discriminator>
</resultMap>

<resultMap id="EagleMap" type="App\Eagle"
           insert="insertEagle" update="updateEagle" delete="deleteEagle">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>
  <result property="wingSpan" column="wing_span"/>
</resultMap>

<resultMap id="PenguinMap" type="App\Penguin"
           insert="insertPenguin" update="updatePenguin" delete="deletePenguin">
  <id property="id" column="id"/>
  <result property="type" column="type"/>
  <result property="name" column="name"/>
  <result property="swimSpeed" column="swim_speed"/>
</resultMap>
```

### SELECT через UNION ALL

```xml
<select id="getBirds" resultMap="BirdMap">
  SELECT id, 'eagle' AS type, name, wing_span, NULL AS swim_speed
  FROM eagles
  UNION ALL
  SELECT id, 'penguin' AS type, name, NULL AS wing_span, swim_speed
  FROM penguins
</select>
```

### DML — по одному statement на тип

```xml
<insert id="insertEagle">
  INSERT INTO eagles (id, type, name, wing_span)
  VALUES (#{id}, #{type}, #{name}, #{wingSpan})
</insert>

<update id="updateEagle">
  UPDATE eagles SET name = #{name}, wing_span = #{wingSpan}
  WHERE id = #{id}
</update>

<delete id="deleteEagle">
  DELETE FROM eagles WHERE id = #{id}
</delete>
```

---

## 📊 Сравнение стратегий

| Критерий | STI | JTI | TPC |
|----------|-----|-----|-----|
| Количество таблиц | 1 | 1 + N | N |
| NULL-колонки | Да | Нет | Нет |
| SELECT | Просто | JOIN | UNION ALL |
| INSERT/UPDATE | 1 statement | 2+ statement | 1 statement |
| Добавить новый тип | Добавить колонки | Добавить таблицу | Добавить таблицу |
| Полиморфный запрос | Быстро | Средне (JOIN) | Медленнее (UNION) |
| Целостность данных | Слабая (NULL) | Сильная (FK) | Сильная |

### Когда что выбирать

**STI** — когда типов мало и мало специфичных полей:
- Простая иерархия (2–3 типа)
- Дочерние типы добавляют 1–2 поля
- Полиморфные запросы — основной сценарий

**JTI** — когда важна нормализация:
- Каждый тип имеет много специфичных полей
- Важна целостность данных (NOT NULL)
- Допустимы JOIN при запросах

**TPC** — когда типы почти независимы:
- Редко нужны полиморфные запросы
- Каждый тип — самостоятельная сущность
- Нужна максимальная производительность по типу

---

## 🔗 См. также

- [ResultMap и гидрация](result-mapping.md) — id, result, constructor
- [XML-маппинг (полная спецификация)](xml-mapping-reference.md) — discriminator в XML
- [Главная](../index.md) — навигация
