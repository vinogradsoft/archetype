# Как передавать параметры и обрабатывать закрытые данные

[Справочник](README.md) · [Подготовка приложения к запуску](../tutorials/path-to-production.md) · [Журнал SQL](logging.md)

Пользователь ввёл имя и выбрал сортировку по адресу. Оба значения пришли из одной формы, но участвуют в запросе по-разному. Имя нужно сравнить с данными в строке. Сортировка определяет, какая колонка появится в `ORDER BY`.

| Что меняется | Как передать |
|---|---|
| ID, имя, дата или другая величина | Параметром `#{…}` |
| Набор значений для `IN` | Через [`<foreach>`](dynamic-sql-reference.md#foreach) с отдельными параметрами |
| Порядок сортировки | Через `<choose>` или выбор из заданного в приложении списка |
| Набор колонок отчёта | Через [проекцию](query-api.md#projection) или список разрешённых колонок |
| Подзапрос из кода приложения | Объектом [`BindableQuery`](bindable-query.md) вместе с его параметрами |

## Значения в WHERE

Для метода `getUser(int $id)` достаточно одного параметра.

```xml
<select id="getUser" resultMap="UserMap">
  SELECT id, email, name FROM users WHERE id = #{id}
</select>
```

Маппер передаёт значение `id` клиенту отдельно от SQL. У параметра `#{id}` не нужны кавычки. Внутри строкового литерала такая последовательность останется текстом.

У `PdoClient` запрос с параметрами проходит через `prepare()` и `execute()`. При чтении без параметров клиент может вызвать `query()` с готовым SQL. Значения, заранее вставленные в текст запроса, станут частью этого текста. [Параметры PDO](configuration.md#pdo-параметры) и отключённая по умолчанию эмуляция подготовленных запросов этого не меняют.

## Выбор сортировки

Если в форме два варианта, их удобно перечислить прямо в маппере. У метода `findUsers(string $name, bool $byEmail)` второй аргумент выбирает одну из двух заранее известных веток.

```xml
<select id="findUsers" resultMap="UserMap">
  SELECT id, email, name FROM users WHERE name = #{name}
  <choose>
    <when test="byEmail">ORDER BY email, id</when>
    <otherwise>ORDER BY id</otherwise>
  </choose>
</select>
```

Если одну и ту же сортировку используют несколько запросов, список допустимых вариантов можно хранить в PHP. Передайте в приложение ключ `email`, а значение SQL возьмите из словаря.

```php
use Archetype\Sql\SqlIdentifiers;

$sort = 'email';
$orderBy = SqlIdentifiers::identifierFromAllowlist($sort, [
    'email' => 'email ASC, id',
    'name' => 'name ASC, id',
], 'order-by');
```

Для этого варианта замените второй параметр интерфейса на `string $orderBy` и передайте в него полученную строку. В XML предыдущий запрос замените следующим.

```xml
<select id="findUsers" resultMap="UserMap" textSubstitution="identifier">
  SELECT id, email, name FROM users WHERE name = #{name}
  ORDER BY ${orderBy}
</select>
```

### Где проходит граница проверки

`${…}` вставляет текст непосредственно в SQL. Режим задаёт `textSubstitution` у `<mapper>` или конкретного запроса. Настройка запроса имеет приоритет.

| Режим | Как маппер обрабатывает текст |
|---|---|
| `none` по умолчанию | Парсер отклоняет подстановку |
| `identifier` | Принимает имена, проекции с `AS` или ключи сортировки |
| `raw` | Вставляет текст без такой проверки |

Существующее имя колонки может быть корректным с точки зрения SQL, но недоступным для выбора в конкретном отчёте. Список допустимых вариантов определяет приложение. Для нескольких ключей используйте `SqlIdentifiers::identifierListFromAllowlist()`. Форма допустимого имени и модификаторы зависят от [выбранного метода](dynamic-sql-reference.md). Вызовы функций оставляйте в SQL маппера, в том числе при выборе по словарю.

Не передавайте полученный из формы SQL в `raw`, `globalFilter` или условие `PolicyScopeProvider`. В примере [подзапроса для рассылки](bindable-query.md) текст подзапроса определён в PHP. Строка поиска передаётся как параметр.

## Что означает secret

`secret="true"` сообщает парсеру, что поле должно пройти через конвертер. У `resultMap` и `embeddableMap` настройка относится к чтению значения из строки. У `propertyMap` она относится к получению параметра для записи.

```xml
<mapper namespace="App\User" secretConverter="App\Security\SecretStringConverter">
  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="email" column="email" secret="true"/>
  </resultMap>

  <propertyMap id="UserProps" type="App\User\User" access="reflection">
    <property name="email" secret="true"/>
  </propertyMap>
</mapper>
```

`App\Security\SecretStringConverter` — класс приложения. Способ преобразования данных определяет его реализация. Если у поля задан свой `converter`, он имеет приоритет. Если нет ни своего, ни общего конвертера, парсер сообщит об ошибке.

Атрибут сам по себе не шифрует значения и не меняет содержимое журнала. [Пример конвертера](../cookbook/custom-converters.md) показывает, как согласовать чтение и запись одного поля.

## Что остаётся в журнале

Для наблюдения за временем выполнения обычно достаточно типа операции, подключения и длительности. Пример получателя `sink` приведён в [разделе о журналировании](logging.md). При запуске приложения можно проверить, что для `QueryLogger` включена обработка параметров.

```php
use Archetype\Diagnostics\QueryLogger;
use Archetype\Diagnostics\QueryLoggerPolicy;

$logger = QueryLogger::forProduction($sink, slowThresholdMs: 50.0);
QueryLoggerPolicy::assertProductionSafe($logger, 'db-main');
```

В `forProduction()` без пользовательского `bindRedactor` все привязки, включая позиционные и переименованные, заменяются на `null` для `sink`, `traceHook` и `slowQueryHook`. `assertProductionSafe()` проверяет наличие обработчика. За содержимое результата собственной функции отвечает приложение. Литералы SQL, дополнительные поля и результат `explainProvider` могут содержать исходные значения. [Проверьте все получатели](logging.md#какие-данные-попадут-в-журнал) на тестовых данных, прежде чем включать подробный вывод.
