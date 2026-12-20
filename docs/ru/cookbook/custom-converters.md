# Как преобразовать значение при чтении и записи

В каталоге все цены указаны в рублях. База хранит целое число копеек, а в PHP с ценой работает объект `Price`. Покупатель получил скидку в 100 копеек. Как убедиться, что в таблицу попадёт `1400`, если изначально там было `1500`?

Для этого нужны два преобразования. При чтении маппер передаёт значение столбца в `from()`, а при записи получает параметр SQL из `to()`. Проверим оба направления на одной строке.

## Цена в одной валюте

Возьмите [проект из урока про CRUD](../tutorials/first-crud.md#данные-для-следующих-уроков). Скрипт создаст отдельную таблицу `offers` в памяти.

### `src/Pricing/Price.php`

```php
<?php
declare(strict_types=1);

namespace App\Pricing;

final readonly class Price
{
    public function __construct(public int $kopecks)
    {
        if ($kopecks < 0) {
            throw new \InvalidArgumentException('Price cannot be negative');
        }
    }
}
```

Драйвер может вернуть целое число в виде строки. Прежде чем создавать цену, проверим, что значение целое. Иначе обычное приведение `(int)` могло бы отбросить дробную часть.

### `src/Pricing/PriceConverter.php`

```php
<?php
declare(strict_types=1);

namespace App\Pricing;

final class PriceConverter
{
    public function from(int|string $value): Price
    {
        $kopecks = filter_var($value, FILTER_VALIDATE_INT);
        if ($kopecks === false) {
            throw new \UnexpectedValueException('Expected whole kopecks');
        }

        return new Price($kopecks);
    }

    public function to(Price $price): int
    {
        return $price->kopecks;
    }
}
```

### `src/Pricing/Offer.php`

```php
<?php
declare(strict_types=1);

namespace App\Pricing;

final class Offer
{
    public int $id;
    public Price $price;
}
```

### `src/Pricing/Offers.php`

```php
<?php
declare(strict_types=1);

namespace App\Pricing;

interface Offers
{
    public function offer(int $id): ?Offer;
    public function reprice(Offer $offer): void;
    public function storedPrice(int $id): int;
}
```

У `resultMap` и `propertyMap` разные задачи. Первый описывает, как заполнить `Offer` из строки. Второй описывает, как прочитать свойство `price` при подстановке параметра `#{offer.price}`. Чтобы проверить, что хранит база, метод `storedPrice()` вернёт число напрямую.

### `mappers/pricing.xml`

```xml
<mapper namespace="App\Pricing" interface="App\Pricing\Offers">
  <resultMap id="OfferMap" type="App\Pricing\Offer">
    <id property="id" column="id" cast="int"/>
    <result property="price" column="price_kopecks" converter="App\Pricing\PriceConverter"/>
  </resultMap>
  <propertyMap id="OfferProps" type="App\Pricing\Offer">
    <property name="price" converter="App\Pricing\PriceConverter"/>
  </propertyMap>

  <select id="offer" resultMap="OfferMap">
    SELECT id, price_kopecks FROM offers WHERE id = #{id}
  </select>
  <update id="reprice">
    UPDATE offers SET price_kopecks = #{offer.price} WHERE id = #{offer.id}
  </update>
  <select id="storedPrice" resultType="int">
    SELECT price_kopecks FROM offers WHERE id = #{id}
  </select>
</mapper>
```

### `pricing.php`

```php
<?php
declare(strict_types=1);

use App\Pricing\Price;
use App\Pricing\PricingRegistry;
use Archetype\Mapper\SessionContext;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('CREATE TABLE offers (id INTEGER PRIMARY KEY, price_kopecks INTEGER NOT NULL)');
$db->update('INSERT INTO offers VALUES (1, 1500)');

$offers = PricingRegistry::create($clients, new SessionContext());
$offer = $offers->offer(1) ?? throw new RuntimeException('Missing offer');
echo $offer->price->kopecks, PHP_EOL;

$offer->price = new Price($offer->price->kopecks - 100);
$offers->reprice($offer);
echo $offers->storedPrice(1), PHP_EOL;
```

```bash
php vendor/bin/archetype codegen --in mappers/pricing.xml --out var/generated
php pricing.php
```

Сначала вы увидите `1500` из объекта `Price`, затем `1400` из таблицы. Замените скидку на `1500`. Нулевая цена допустима, поэтому вторая строка должна содержать `0`. Если скидка больше цены, конструктор отклонит значение ещё до вызова `reprice()`.

## Когда достаточно готового преобразования

Если в PHP тоже нужны целые копейки, достаточно `cast="int"`. Для UUID, который конструктор принимает в том же виде, в каком его хранит база, можно указать класс. Для статической фабрики перечисления укажите имя метода.

```xml
<result property="uuid" column="uuid" cast="class:App\ValueObject\Uuid"/>
```

```xml
<result property="status" column="status" cast="enum:App\UserStatus::fromDb"/>
```

Это фрагменты карты чтения. При записи UUID в текстовый столбец может понадобиться обратное преобразование. Следующий пример предполагает, что `Uuid` проверяет формат в конструкторе и реализует `__toString()`.

```php
namespace App\Converter;

final class UuidConverter
{
    public function from(mixed $value): \App\ValueObject\Uuid
    {
        return new \App\ValueObject\Uuid((string) $value);
    }

    public function to(mixed $value): mixed
    {
        return (string) $value;
    }
}
```

Укажите этот класс в `converter` на соответствующих `<result>` и `<property>`, как в примере с ценой. У одного поля может быть только один из атрибутов `cast` и `converter`.

## Как хранить сумму вместе с валютой

Если у товара есть столбцы `price_amount` и `price_currency`, конвертер одного значения уже не видит всю цену. Опишите [вложенный объект](../reference/embeddables.md) с двумя аргументами конструктора.

```xml
<embeddableMap id="MoneyMap" type="App\ValueObject\Money"
               constructor="explicit" nullIfAll="true">
  <constructor>
    <arg property="amount"/>
    <arg property="currency"/>
  </constructor>
  <result property="amount" column="amount" cast="int"/>
  <result property="currency" column="currency"/>
</embeddableMap>

<resultMap id="ProductMap" type="App\Product\Product">
  <id property="id" column="id" cast="int"/>
  <embeddable property="price" map="MoneyMap" columnPrefix="price_"/>
</resultMap>
```

Префикс `price_` применяется к обоим столбцам. При `nullIfAll="true"` два значения `NULL` означают, что цены нет. Свойство `Product::$price` в таком случае должно допускать `null`.

## Дата и время

Выберите формат по фактическому типу столбца. В этом примере приложение и база трактуют строку без часового пояса как UTC. Для Unix-времени храним число секунд.

```php
namespace App\Converter;

final class DateTimeDbConverter
{
    public function from(string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
    }

    public function to(\DateTimeImmutable $value): string
    {
        return $value->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}

final class DateTimeUnixConverter
{
    public function from(int|string $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $value);
    }

    public function to(\DateTimeImmutable $value): int
    {
        return $value->getTimestamp();
    }
}
```

```xml
<result property="createdAt" column="created_at"
        converter="App\Converter\DateTimeDbConverter"/>

<propertyMap id="UserProps" type="App\User\User">
  <property name="createdAt" converter="App\Converter\DateTimeDbConverter"/>
</propertyMap>
```

При проверке сохраните одну дату с ненулевым смещением и сравните `getTimestamp()` до и после записи. Оба варианта здесь сохраняют время с точностью до секунды.

## JSON со списком значений

Если столбец содержит JSON-массив, проверьте форму данных после декодирования. Синтаксически корректная строка `"red"` тоже является JSON, но списком она не станет.

```php
namespace App\Converter;

final class JsonConverter
{
    public function from(string $value): array
    {
        $list = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        if (!is_array($list)) {
            throw new \UnexpectedValueException('Expected a JSON array');
        }

        return $list;
    }

    public function to(array $list): string
    {
        if (!array_is_list($list)) {
            throw new \InvalidArgumentException('Expected a list');
        }

        return json_encode($list, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
```

```xml
<result property="meta" column="meta_json" converter="App\Converter\JsonConverter"/>

<propertyMap id="UserProps" type="App\User\User">
  <property name="meta" converter="App\Converter\JsonConverter"/>
</propertyMap>
```

Проверьте и пустой список. После записи он должен остаться `[]`. Если вы удалили элемент из середины списка, восстановите последовательные индексы вызовом `array_values()` перед сохранением.

## Что делать с NULL и закрытыми данными

При чтении `NULL` маппер пропускает преобразование в `resultMap` и `embeddableMap`. При записи через `propertyMap` значение `null` может попасть в `to()`. Для необязательной цены измените тип свойства на `?Price` и объявите `to(?Price $price): ?int` с возвратом `$price?->kopecks`.

Для полей с общей политикой обработки укажите `secretConverter` в `<mapper>` и пометьте поле с обеих сторон.

```xml
<mapper namespace="App\User"
        secretConverter="App\Security\SecretStringConverter">

  <resultMap id="UserMap" type="App\User\User">
    <id property="id" column="id"/>
    <result property="token" column="token" secret="true"/>
  </resultMap>

  <propertyMap id="UserProps" type="App\User\User" access="reflection">
    <property name="token" secret="true"/>
  </propertyMap>
</mapper>
```

У отдельного поля можно задать собственный `converter`. Если нет ни такого конвертера, ни общего `secretConverter`, парсер отклонит `secret="true"`. Каким образом преобразовать значение, определяет ваш класс. Сам флаг не шифрует данные. В сообщении об ошибке достаточно назвать поле и ожидаемый формат. Исходный токен туда включать не стоит.

[Справочник по типам и преобразованиям](../reference/type-conversion.md) · [Практические задачи](README.md)
