# Оформление заказа в интернет-магазине

[Учебные примеры](README.md) · [Unit of Work](using-unit-of-work.md) · [Пакетная запись](batch-operations.md)

Alex заказал две тетради и одну ручку. Магазин должен сохранить заказ со всеми позициями, а затем показать его в списке новых заказов. Завтра цены в каталоге могут измениться. Сумма вчерашнего заказа должна остаться прежней.

Поэтому в примере есть два разных поля цены. У товара хранится текущая цена, у позиции заказа — цена в момент покупки. Обе суммы указаны в копейках. Товар можно купить снова, а позиция принадлежит только одному заказу. Это различие определяет, какие объекты мы будем сохранять вместе.

## Что понадобится

Работаем в приложении из [первого урока](getting-started.md). Сохраните [`users-db.php`](first-crud.md#данные-для-следующих-уроков), если ещё этого не сделали. Он создаст базу SQLite в памяти и пользователя Alex с ID 7. Таблицы магазина и два товара создаст сам скрипт `checkout.php`.

Создайте каталог `src/Shop/`. Сначала опишем данные, с которыми работает приложение. В PHP-классах нет вызовов SQL.

### `src/Shop/Product.php`

```php
<?php
declare(strict_types=1);

namespace App\Shop;

final class Product
{
    public int $id;
    public string $name;
    public int $price;
}
```

### `src/Shop/OrderItem.php`

```php
<?php
declare(strict_types=1);

namespace App\Shop;

final class OrderItem
{
    public int $id;
    public int $orderId;
    public int $productId;
    public int $quantity;
    public int $price;

    public function subtotal(): int
    {
        return $this->quantity * $this->price;
    }
}
```

### `src/Shop/Order.php`

```php
<?php
declare(strict_types=1);

namespace App\Shop;

final class Order
{
    public int $id;
    public int $customerId;
    public string $status = 'new';

    /** @var OrderItem[] */
    public array $items = [];

    public function total(): int
    {
        $sum = 0;
        foreach ($this->items as $item) {
            $sum += $item->subtotal();
        }
        return $sum;
    }
}
```

## Что должен уметь репозиторий

Приложение прочитает каталог, сохранит заказ и найдёт его по статусу. Методы `insertOrder` и `insertItems` понадобятся мапперу, когда Unit of Work получит команду записать заказ.

### `src/Shop/Sales.php`

```php
<?php
declare(strict_types=1);

namespace App\Shop;

interface Sales
{
    /** @return Product[] */
    public function products(): array;

    public function insertOrder(Order $order): void;

    /** @param OrderItem[] $items */
    public function insertItems(array $items): void;

    public function getOrder(int $id): ?Order;

    /** @return Order[] */
    public function findOrders(?string $status): array;
}
```

## Как описать запись заказа

На карте `OrderMap` найдите два имени. Атрибут `insert="insertOrder"` указывает, как записать сам заказ. Внутри `collection` атрибут `insertBatch="insertItems"` задаёт запрос для его позиций. Режим `ownership="owned"` связывает их жизненный цикл с заказом.

В этом примере приложение назначает ключи заранее. До вызова `flush()` у каждой позиции должны быть собственный `id` и правильный `orderId`. Если база сама выдаёт ключи новых строк, учитывайте [ограничения пакетной вставки](../reference/association-mapping.md).

### `mappers/shop.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Shop" interface="App\Shop\Sales">
  <resultMap id="ProductMap" type="App\Shop\Product">
    <id property="id" column="id" cast="int"/>
    <result property="name" column="name"/>
    <result property="price" column="price" cast="int"/>
  </resultMap>

  <resultMap id="ItemMap" type="App\Shop\OrderItem" idStrategy="assigned">
    <id property="id" column="id" cast="int"/>
    <result property="orderId" column="order_id" cast="int"/>
    <result property="productId" column="product_id" cast="int"/>
    <result property="quantity" column="quantity" cast="int"/>
    <result property="price" column="price" cast="int"/>
  </resultMap>

  <resultMap id="OrderMap" type="App\Shop\Order"
             idStrategy="assigned" insert="insertOrder">
    <id property="id" column="id" cast="int"/>
    <result property="customerId" column="customer_id" cast="int"/>
    <result property="status" column="status"/>
    <collection property="items" resultMap="ItemMap" columnPrefix="item_"
                ownership="owned" insertBatch="insertItems" batchChunk="100"/>
  </resultMap>

  <select id="products" resultMap="ProductMap">
    SELECT id, name, price FROM products ORDER BY id
  </select>

  <insert id="insertOrder">
    INSERT INTO orders (id, customer_id, status)
    VALUES (#{order.id}, #{order.customerId}, #{order.status})
  </insert>

  <insert id="insertItems">
    INSERT INTO order_items (id, order_id, product_id, quantity, price) VALUES
    <foreach collection="items" item="line" separator="," empty="error">
      (#{line.id}, #{line.orderId}, #{line.productId}, #{line.quantity}, #{line.price})
    </foreach>
  </insert>

  <sql id="orderDetails">
    SELECT o.id, o.customer_id, o.status,
           i.id AS item_id, i.order_id AS item_order_id,
           i.product_id AS item_product_id, i.quantity AS item_quantity,
           i.price AS item_price
    FROM orders o LEFT JOIN order_items i ON i.order_id = o.id
  </sql>

  <select id="getOrder" resultMap="OrderMap">
    <include refid="orderDetails"/> WHERE o.id = #{id} ORDER BY i.id
  </select>

  <select id="findOrders" resultMap="OrderMap">
    <include refid="orderDetails"/>
    <where><if test="status != null">o.status = #{status}</if></where>
    ORDER BY o.id, i.id
  </select>
</mapper>
```

Оба запроса чтения используют `orderDetails`. Для каждой позиции база вернёт отдельную строку с тем же `o.id`. Маппер соберёт позиции в `Order::$items` по правилам из [урока о связях](working-with-relations.md). В запросе нет обращения к текущей цене из `products`.

## Сгенерируйте классы

Выполните из корня приложения обе команды. В каталоге `var/generated/App/Shop/` появится, среди прочего, класс `ShopRegistry`.

```sh
php vendor/bin/archetype diagnostics --in mappers/shop.xml --no-sql --strict
php vendor/bin/archetype codegen --in mappers/shop.xml --out var/generated
```

## Оформите заказ и измените цену в каталоге

Скрипт создаёт таблицы на том же соединении, через которое работают мапперы. Ограничение `CHECK` на количестве пригодится для проверки отката.

### `checkout.php`

```php
<?php
declare(strict_types=1);

use App\Shop\Order;
use App\Shop\OrderItem;
use App\Shop\ShopRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;

[$db, $clients] = require __DIR__ . '/users-db.php';
$db->update('PRAGMA foreign_keys = ON');
$db->update('CREATE TABLE products (
    id INTEGER PRIMARY KEY, name TEXT NOT NULL, price INTEGER NOT NULL
)');
$db->update('CREATE TABLE orders (
    id INTEGER PRIMARY KEY, customer_id INTEGER NOT NULL REFERENCES users(id),
    status TEXT NOT NULL
)');
$db->update('CREATE TABLE order_items (
    id INTEGER PRIMARY KEY, order_id INTEGER NOT NULL REFERENCES orders(id),
    product_id INTEGER NOT NULL REFERENCES products(id),
    quantity INTEGER NOT NULL CHECK (quantity > 0), price INTEGER NOT NULL
)');
$db->update("INSERT INTO products VALUES (1, 'Тетрадь', 4500), (2, 'Ручка', 2500)");

$mappers = new MapperRegistry([
    Order::class => static fn(SessionContext $context) => ShopRegistry::create($clients, $context),
]);
$shop = $mappers->getMapper(Order::class);
$work = new UnitOfWork($mappers, $db->getTransactionManager());

$order = new Order();
$order->id = 101;
$order->customerId = 7;
$cart = [1 => 2, 2 => 1];
foreach ($shop->products() as $product) {
    if (!isset($cart[$product->id])) {
        continue;
    }
    $item = new OrderItem();
    $item->id = 1001 + count($order->items);
    $item->orderId = $order->id;
    $item->productId = $product->id;
    $item->quantity = $cart[$product->id];
    $item->price = $product->price;
    $order->items[] = $item;
}

$work->add($order);
$work->flush();
$work->clearManagedState();

$db->update('UPDATE products SET price = 6000 WHERE id = 1');
$saved = $shop->getOrder(101) ?? throw new RuntimeException('Order not found');
echo 'Позиций в заказе — ', count($saved->items), PHP_EOL;
echo 'Сумма в копейках — ', $saved->total(), PHP_EOL;
echo 'Новых заказов — ', count($shop->findOrders('new')), PHP_EOL;
echo 'Отправленных заказов — ', count($shop->findOrders('shipped')), PHP_EOL;
```

Выполните `php checkout.php`.

```text
Позиций в заказе — 2
Сумма в копейках — 11500
Новых заказов — 1
Отправленных заказов — 0
```

Сумма равна `2 × 4500 + 2500`. Мы очистили состояние маппера и подняли цену тетради до 6000 копеек. При повторном чтении заказ всё равно стоит 115 рублей, потому что `OrderItem` хранит цену покупки.

## Что произойдёт, если позиция не сохранится

Поставьте в корзине для ручки количество `0`. Временно замените строку `$work->flush();` следующим блоком.

```php
try {
    $work->flush();
} catch (Throwable $error) {
    $work->clearManagedState();
    echo $error->getMessage(), PHP_EOL;
    echo count($shop->findOrders(null)), PHP_EOL;
    return;
}
```

При следующем запуске SQLite отклонит запись из-за `CHECK (quantity > 0)`. Проверьте причину в сообщении. Последняя строка должна содержать `0`. Заказ успел попасть в таблицу до попытки записи позиций, но обе операции входили в одну транзакцию. После отката в базе нет пустого заказа.

В приложении следует проверять количество до обращения к базе и выбирать уникальные ключи для каждого заказа. Здесь фиксированные ID удобны, поскольку каждый запуск создаёт новую базу. Если вы готовы перенести пример на постоянную БД, начните с [настройки подключения](../reference/configuration.md) и [проверок перед развёртыванием](path-to-production.md).
