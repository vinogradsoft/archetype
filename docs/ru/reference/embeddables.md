# Как собрать одно значение из нескольких столбцов

В строке товара есть `price_amount` и `price_currency`. В PHP удобнее работать с одним свойством `$product->price` типа `?Money`. Цена принадлежит товару, у неё нет собственного ключа и для неё не нужен второй запрос.

Для такого значения используется `embeddableMap`. Обычный [конвертер](type-conversion.md) получает значение одного столбца. Вложенная карта одновременно видит сумму и валюту, поэтому может передать их в конструктор вместе.

## От столбцов к аргументам конструктора

Предположим, в приложении есть такой класс.

```php
namespace App\Catalog;

final readonly class Money
{
    public function __construct(public int $amount, public string $currency)
    {
    }
}
```

Во фрагменте ниже карта `MoneyMap` ничего не знает о товарах. Имена столбцов `amount` и `currency` получат префикс `price_` в месте использования карты.

```xml
<embeddableMap id="MoneyMap" type="App\Catalog\Money"
               constructor="explicit" nullIfAll="true">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" cast="int" required="true"/>
  <result property="currency" column="currency" required="true"/>
</embeddableMap>

<resultMap id="ProductMap" type="App\Catalog\Product" update="updateProduct">
  <id property="id" column="id" cast="int"/>
  <result property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>

<select id="getProduct" resultMap="ProductMap">
  SELECT id, name, price_amount, price_currency
  FROM products WHERE id = #{id}
</select>
```

Строка со значениями `1500` и `RUB` даст `new Money(1500, 'RUB')`. Если у товара есть ещё и закупочная цена, ту же `MoneyMap` можно применить к другому свойству с префиксом `cost_`. В этом случае запрос должен вернуть и `cost_amount`, и `cost_currency`.

## Когда у товара нет цены

Пропущенный столбец и значение `NULL` имеют разный смысл. Сначала маппер проверяет, что запрос вернул все столбцы с учётом префикса. Отсутствие `price_currency` всегда будет ошибкой. Затем он проверяет сами значения.

| `price_amount` | `price_currency` | С `nullIfAll="true"` | С `nullIfAny="true"` |
| --- | --- | --- | --- |
| `1500` | `RUB` | `Money(1500, 'RUB')` | `Money(1500, 'RUB')` |
| `0` | `RUB` | `Money(0, 'RUB')` | `Money(0, 'RUB')` |
| `NULL` | `NULL` | `null` | `null` |
| `1500` | `NULL` | Ошибка обязательного поля | `null` |

В таблице оба поля помечены `required="true"`, как в примере. Выберите `nullIfAll`, если хотите заметить частично заполненную цену. `nullIfAny` пригодится, если неполное значение в исходных данных принято считать отсутствующим. Вместе эти флаги использовать нельзя.

Когда правило вернуло `null`, маппер пропускает приведения типов, конвертеры, проверку `required` и создание объекта. Свойство `Product::$price` должно допускать такое значение.

## Как записать цену

Добавьте в тот же маппер карту записи и запрос. В PHP-интерфейсе методам соответствуют сигнатуры `getProduct(int $id): Product` и `updateProduct(Product $product, array $fields): void`.

```xml
<writeMap id="ProductWrite" type="App\Catalog\Product">
  <field property="id" column="id" write="never"/>
  <field property="name" column="name"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_" write="both"/>
</writeMap>

<update id="updateProduct" writeMap="ProductWrite">
  UPDATE products
  <set>
    <if test="fields.name">name = #{name},</if>
    <if test="fields.price_amount">price_amount = #{price_amount},</if>
    <if test="fields.price_currency">price_currency = #{price_currency},</if>
  </set>
  WHERE id = #{id}
</update>
```

Внутри карты записи `#{price_amount}` получает значение из `price.amount`, а `#{price_currency}` — из `price.currency`. Отдельные свойства `price_amount` и `price_currency` у `Product` не нужны.

В этом примере `ProductMap` ссылается на `updateProduct`. Для отслеживания изменений маппер включает в снимок вложенные поля с `write="update"` или `write="both"`. Оба сегмента каждого пути должны существовать в карте чтения. Если в `ProductWrite` указана цена с полем `minor`, а в `ProductMap` у цены есть только `amount` и `currency`, сборка остановится на ссылке `price` в `ProductWrite`. Проверьте названия свойств в обеих картах. Префиксы могут различаться.

Для отдельного SQL-метода, который не участвует в обновлении графа, можно описать входное значение только в `writeMap`. При чтении пути `price.amount` маппер сначала получает `price`. Если значение равно `null`, он сразу передаёт `NULL`.

```php
$product = $catalog->getProduct(7);
$product->price = null;
$catalog->updateProduct($product, ['price_amount' => true, 'price_currency' => true]);
```

Если оба столбца допускают `NULL`, этот вызов очистит цену. При [частичном обновлении](../cookbook/partial-updates.md) включайте в маску обе колонки, если они должны измениться вместе. Если очистить только сумму, в таблице останется валюта. При следующем чтении `nullIfAll` не сработает, и маппер обнаружит пропущенную сумму.

## Правила карты

| Настройка | Что она определяет |
| --- | --- |
| `id`, `type` | Обязательное имя карты и полное имя класса значения |
| `constructor` | Способ создания объекта. Настройка карты имеет приоритет над настройкой маппера |
| `readAccess`, `writeAccess` | Чтение свойств и присваивание значений по [правилам карты результата](result-mapping.md) |
| `nullIfAll`, `nullIfAny` | Когда вместо объекта возвращается `null` |
| `write` у `<embeddable>` в `writeMap` | В каких операциях участвуют поля. Допустимы `insert`, `update`, `both` и `never` |

В `embeddableMap` нужен хотя бы один `<result>`. Внутри неё нельзя объявлять `<id>`, связи и другие вложенные карты. У каждого поля обязательны `property` и `column`. Можно указать `required`, выбрать `cast` или `converter`, задать `secret` и переопределить доступ к свойству. Для `secret="true"` укажите `converter` на поле или общий `secretConverter` у маппера.

При `constructor="explicit"` блок `<constructor>` обязателен. Аргументы перечисляют в порядке вызова, каждый ссылается на объявленное свойство. При `auto` имена аргументов определяются по конструктору класса. В обоих случаях класс должен быть доступен при генерации. При `none` объект создаётся без вызова конструктора. Так происходит и по умолчанию, если режим не задан ни у карты, ни у маппера.

[Атрибуты XML](xml-mapping-reference.md) · [Пример карты в тестах библиотеки](../../../tests/fixtures/xml/codegen/codegen-embeddable.xml)
