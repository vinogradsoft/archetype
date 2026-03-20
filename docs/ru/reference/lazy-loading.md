# 💤 Ленивая загрузка

`lazy="true"` откладывает загрузку relation до первого обращения к lazy-объекту.

Страница синхронизирована с `MapperXmlParser`, `LazyClassGenerator`, `LazyLoaderRenderer`, `RelationCodeRenderer`.

---

## 📋 Содержание

1. [Когда работает lazy](#-когда-работает-lazy)
2. [XML-настройка](#-xml-настройка)
3. [Что генерируется](#-что-генерируется)
4. [Runtime-поведение](#-runtime-поведение)
5. [Ограничения parser](#-ограничения-parser)
6. [Практические ограничения runtime](#-практические-ограничения-runtime)
7. [Заметки по безопасности](#-заметки-по-безопасности)
8. [Когда использовать](#-когда-использовать)

---

## 🎯 Когда работает lazy

`lazy` поддерживается только для relation с `select`:

- `<association ... select="..." lazy="true"/>`
- `<collection ... select="..." lazy="true" collectionClass="..."/>`

Для JOIN-связей (`resultMap` + `columnPrefix`) lazy не применяется.

---

## 📝 XML-настройка

### Ленивая association

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>
  <result property="name" column="name"/>

  <association property="dna"
               select="getDnaByUserId"
               column="id"
               lazy="true"/>
</resultMap>

<select id="getDnaByUserId" resultMap="DnaMap">
  SELECT id, user_id, dna_chains
  FROM dna
  WHERE user_id = #{id}
</select>
```

### Ленивая collection

```xml
<resultMap id="UserMap" type="App\User\User">
  <id property="id" column="id"/>

  <collection property="projects"
              select="getProjectsByUserId"
              column="id"
              collectionClass="App\Collection\ProjectList"
              lazy="true"/>
</resultMap>

<select id="getProjectsByUserId" resultMap="ProjectMap">
  SELECT id, name
  FROM projects
  WHERE user_id = #{id}
</select>
```

### Составной ключ (column-map)

```xml
<association property="profile"
             select="findProfile"
             column="{userId=id, tenantId=tenant_id}"
             lazy="true"/>
```

---

## 🧩 Что генерируется

### 1) Lazy-классы

Генератор создаёт отдельные классы:

- для association: `final class {Property}Lazy extends TargetEntity`
- для collection: `final class {Property}Lazy extends collectionClass`

### 2) Loader-метод в mapper

Для relation `property="profile"` генерируется метод вида `loadProfile(...)`.

Parser дополнительно проверяет, чтобы имена generated loader methods не конфликтовали с другими методами (включая case-insensitive коллизии).

---

## ⚙️ Runtime-поведение

### На этапе гидрации parent-объекта

- Если relation-key из `column`/`column-map` равен `NULL`:
  - association -> присваивается `null`
  - collection -> присваивается пустая коллекция (`[]` или `collectionClass`-объект)
- Если key не `NULL`: создаётся lazy-proxy через `__lazyCreate()` и инициализируется `__lazyInit($mapper, $predicate, $parent)`.

### На первом вызове метода lazy-объекта

Прокси выполняет `__lazyLoad()`:

- вызывает loader mapper-метод;
- loader читает данные через `dataAccess->{selectId}`;
- заполняет proxy-объект и отключает loader-ссылку (дальше повторной загрузки нет).

### Нюанс для association

Association lazy-loader берёт первую строку результата (`$rows[0]`).
Если строк нет, бросается `RuntimeException("No rows returned for ...")`.

### Нюанс для параметров

- Для relation с одним параметром loader принимает scalar-предикат.
- Для `column-map` (несколько параметров) loader ожидает array с ключами параметров select.

---

## ✅ Ограничения parser

| Ограничение | Что будет при нарушении |
|-------------|--------------------------|
| `lazy` без `select` | parse error |
| `lazy` + `batch="true"` | parse error |
| lazy collection без `collectionClass` | parse error |
| `columnPrefix` вместе с `select` | parse error |
| `select` без `column` | parse error |
| lazy relation -> select без `resultMap` | parse error |
| lazy relation -> target resultMap содержит relations | parse error |

Дополнительно действуют стандартные relation-валидации (`column` identifier/map, сигнатуры select-методов и т.д.).

---

## ⚠️ Практические ограничения runtime

### Расширяемость target-класса

Lazy-класс наследуется от target-типа. Значит target должен быть расширяемым (не `final`).
То же относится к `collectionClass` для lazy collection.

Заметка: для association lazy также нужен расширяемый target entity. Если у вас entity `final`, используйте `select` + `batch="true"` или отдельный query-метод вместо lazy.

### Перехват только через переопределённые методы

- Для association generator переопределяет public-методы, кроме `static`, `final`, `__*`, `__construct`.
- Для collection generator переопределяет фиксированный набор методов коллекции (`get`, `add`, `merge`, `count`, `getIterator`, и др.).

Прямой доступ к свойствам объекта lazy-перехват не вызывает.

Практический вывод: в lazy-сценариях обращайтесь к данным через методы, которые реально перехватываются прокси.

---

## 📊 Когда использовать

Используйте lazy, когда:

- relation нужен не всегда;
- важен быстрый «тонкий» initial select;
- тяжёлые связи читаются редко.

Осторожно с lazy при чтении больших списков: легко получить N+1.
Для таких случаев лучше `batch="true"` или JOIN.

---

## 🔒 Заметки по безопасности

### N+1 как риск по нагрузке

Lazy удобен, но опасен тем, что количество запросов зависит от runtime-пути.
Если relation оказывается востребованным “в цикле по списку”, вы получаете N+1 без явного указания в SQL.

Практика:
- На списках использовать `batch="true"` или JOIN.
- Lazy оставлять для экранов “деталей”, когда вы контролируете место и частоту доступа.

### Внешние эффекты и retry

Lazy-загрузка делает скрытый DB-call при обращении к объекту. Не вызывайте её внутри кода, который:
- выполняет внешние эффекты (например, отправка событий/HTTP),
- или в местах, где повтор/rollback должен быть строго контролируем.

Смысл: скрытые запросы усложняют reasoning про транзакции, ретраи и нагрузку.

---

## 🔗 См. также

- [Маппинг отношений](association-mapping.md)
- [Batch-select и N+1](batch-select.md)
- [XML-маппинг (основы)](xml-mapping.md)
- [Главная](../index.md)
