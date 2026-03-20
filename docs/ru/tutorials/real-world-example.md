# 🏪 Сквозной пример: интернет-магазин

Полный рабочий пример от пустого каталога до работающего кода.
Три сущности, отношения, UnitOfWork, динамический SQL — всё в одном месте.

**Задача:** построить минимальный backend каталога товаров с заказами.

---

## 📋 Содержание

1. [Что строим](#-что-строим)
2. [Структура проекта](#-структура-проекта)
3. [Сущности](#-сущности)
4. [Интерфейс репозитория](#-интерфейс-репозитория)
5. [XML-маппер](#-xml-маппер)
6. [Генерация кода](#-генерация-кода)
7. [Bootstrap](#-bootstrap)
8. [Сервис: создание заказа](#-сервис-создание-заказа)
9. [Сервис: список заказов с фильтром](#-сервис-список-заказов-с-фильтром)
10. [Запуск](#-запуск)

---

## 🎯 Что строим

```text
Product (id, name, price)
    |
Order (id, customer_name, status, created_at)
    |
    └── OrderItem (id, order_id, product_id, quantity, price)
```

Операции:
- Получить список товаров.
- Создать заказ с позициями через UnitOfWork.
- Получить список заказов с фильтром по статусу (dynamic SQL).

---

## 📁 Структура проекта

```text
shop/
├── composer.json
├── mappers/
│   ├── product.xml
│   └── order.xml
├── src/
│   ├── Product/
│   │   ├── Product.php
│   │   └── ProductRepository.php
│   └── Order/
│       ├── Order.php
│       ├── OrderItem.php
│       └── OrderRepository.php
├── var/generated/          ← сюда codegen
└── run.php                 ← точка входа
```

---

## 🏗️ Сущности

```php
// src/Product/Product.php
namespace App\Product;

final class Product
{
    public int $id;
    public string $name;
    public int $price; // в копейках
}
```

```php
// src/Order/Order.php
namespace App\Order;

final class Order
{
    public int $id;
    public string $customerName;
    public string $status = 'new';
    public string $createdAt;

    /** @var OrderItem[] */
    public array $items = [];
}
```

```php
// src/Order/OrderItem.php
namespace App\Order;

final class OrderItem
{
    public int $id;
    public int $orderId;
    public int $productId;
    public int $quantity;
    public int $price;
}
```

---

## 📝 Интерфейс репозитория

```php
// src/Product/ProductRepository.php
namespace App\Product;

interface ProductRepository
{
    public function getProduct(int $id): Product;

    /** @return Product[] */
    public function getAllProducts(): array;
}
```

```php
// src/Order/OrderRepository.php
namespace App\Order;

interface OrderRepository
{
    public function getOrder(int $id): Order;

    /** @return Order[] */
    public function findOrders(?string $status): array;

    public function insertOrder(Order $order): void;

    public function insertItem(OrderItem $item): void;
}
```

---

## 📄 XML-маппер

### product.xml

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Product" interface="App\Product\ProductRepository">

  <resultMap id="ProductMap" type="App\Product\Product">
    <id property="id" column="id"/>
    <result property="name" column="name"/>
    <result property="price" column="price"/>
  </resultMap>

  <select id="getProduct" resultMap="ProductMap">
    SELECT id, name, price
    FROM products
    WHERE id = #{id}
  </select>

  <select id="getAllProducts" resultMap="ProductMap">
    SELECT id, name, price
    FROM products
    ORDER BY name
  </select>

</mapper>
```

### order.xml

```xml
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Order" interface="App\Order\OrderRepository">

  <resultMap id="OrderMap" type="App\Order\Order"
             idStrategy="generated" insert="insertOrder">
    <id property="id" column="id"/>
    <result property="customerName" column="customer_name"/>
    <result property="status" column="status"/>
    <result property="createdAt" column="created_at"/>

    <!-- JOIN-связь: позиции заказа -->
    <collection property="items" resultMap="OrderItemMap" columnPrefix="item_"/>
  </resultMap>

  <resultMap id="OrderItemMap" type="App\Order\OrderItem"
             idStrategy="generated" insert="insertItem">
    <id property="id" column="id"/>
    <result property="orderId" column="order_id"/>
    <result property="productId" column="product_id"/>
    <result property="quantity" column="quantity"/>
    <result property="price" column="price"/>
  </resultMap>

  <!-- Чтение одного заказа с позициями (JOIN) -->
  <select id="getOrder" resultMap="OrderMap">
    SELECT
      o.id, o.customer_name, o.status, o.created_at,
      oi.id AS item_id,
      oi.order_id AS item_order_id,
      oi.product_id AS item_product_id,
      oi.quantity AS item_quantity,
      oi.price AS item_price
    FROM orders o
    LEFT JOIN order_items oi ON oi.order_id = o.id
    WHERE o.id = #{id}
  </select>

  <!-- Список заказов с фильтром по статусу (dynamic SQL) -->
  <select id="findOrders" resultMap="OrderMap">
    SELECT
      o.id, o.customer_name, o.status, o.created_at,
      oi.id AS item_id,
      oi.order_id AS item_order_id,
      oi.product_id AS item_product_id,
      oi.quantity AS item_quantity,
      oi.price AS item_price
    FROM orders o
    LEFT JOIN order_items oi ON oi.order_id = o.id
    <where>
      <if test="status != null">
        o.status = #{status}
      </if>
    </where>
    ORDER BY o.created_at DESC
  </select>

  <!-- Создание заказа -->
  <insert id="insertOrder" keyProperty="id" returning="id">
    INSERT INTO orders (customer_name, status, created_at)
    VALUES (#{customerName}, #{status}, CURRENT_TIMESTAMP)
  </insert>

  <!-- Создание позиции заказа -->
  <insert id="insertItem" keyProperty="id" returning="id">
    INSERT INTO order_items (order_id, product_id, quantity, price)
    VALUES (#{orderId}, #{productId}, #{quantity}, #{price})
  </insert>

</mapper>
```

### Что здесь использовано

| Концепция | Где | Описание |
|-----------|-----|----------|
| `resultMap` | оба маппера | Маппинг колонок на свойства сущности |
| `idStrategy="generated"` | OrderMap, OrderItemMap | ID генерируется БД (SERIAL) |
| `collection` + `columnPrefix` | OrderMap → items | JOIN-связь Order → OrderItem |
| `<where>` + `<if>` | findOrders | Dynamic SQL: фильтр по статусу, если передан |
| `returning="id"` | insert | Получение ID после INSERT (PostgreSQL) |

---

## ⚙️ Генерация кода

```bash
php vendor/bin/archetype codegen --in mappers --out var/generated
```

Перед codegen полезно проверить валидность:

```bash
php vendor/bin/archetype diagnostics --in mappers --strict
```

Обновите autoload:

```bash
composer dump-autoload
```

---

## 🧩 Bootstrap

```php
// bootstrap.php
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use App\Order\Order;
use App\Order\OrderRegistry;
use App\Product\ProductRegistry;

require_once __DIR__ . '/vendor/autoload.php';

// 1. Подключение к БД
$clients = new ClientRegistry();
$clients->registerPdoPg('default', [
    'host' => $_ENV['DB_HOST'] ?? '127.0.0.1',
    'dbname' => $_ENV['DB_NAME'] ?? 'shop',
    'username' => $_ENV['DB_USER'] ?? 'postgres',
    'password' => $_ENV['DB_PASS'] ?? 'secret',
]);

// 2. Mapper-ы для чтения
$productMapper = ProductRegistry::create($clients);
$orderMapper = OrderRegistry::create($clients);

// 3. UnitOfWork для записи (если нужно)
$mapperRegistry = new MapperRegistry([
    Order::class => fn() => OrderRegistry::create($clients),
]);

$tx = $clients->get('default')->getTransactionManager();
$uow = new UnitOfWork($mapperRegistry, $tx);
```

---

## 🛒 Сервис: создание заказа

```php
// Создаём заказ с двумя позициями

$order = new Order();
$order->customerName = 'Иван Петров';
$order->status = 'new';

$uow->add($order);
$uow->flush(); // order.id теперь заполнен

// Позиции
$item1 = new OrderItem();
$item1->orderId = $order->id;
$item1->productId = 1;
$item1->quantity = 2;
$item1->price = 1500;

$item2 = new OrderItem();
$item2->orderId = $order->id;
$item2->productId = 3;
$item2->quantity = 1;
$item2->price = 3200;

$orderMapper->insertItem($item1);
$orderMapper->insertItem($item2);

echo "Заказ #{$order->id} создан\n";
```

> Здесь используются оба подхода: UoW для основной сущности (Order)
> и прямой вызов mapper для дочерних (OrderItem). В реальном проекте
> с `ownership="owned"` можно вставлять граф целиком через UoW.

---

## 🔍 Сервис: список заказов с фильтром

```php
// Все заказы
$allOrders = $orderMapper->findOrders(null);

// Только новые (dynamic SQL: <if test="status != null">)
$newOrders = $orderMapper->findOrders('new');

foreach ($newOrders as $o) {
    echo "Заказ #{$o->id}: {$o->customerName} ({$o->status})\n";
    foreach ($o->items as $item) {
        echo "  - товар #{$item->productId}: {$item->quantity} x {$item->price}\n";
    }
}
```

---

## ▶️ Запуск

Создайте таблицы:

```sql
CREATE TABLE products (
    id SERIAL PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    price INT NOT NULL
);

CREATE TABLE orders (
    id SERIAL PRIMARY KEY,
    customer_name VARCHAR(255) NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'new',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE order_items (
    id SERIAL PRIMARY KEY,
    order_id INT NOT NULL REFERENCES orders(id),
    product_id INT NOT NULL REFERENCES products(id),
    quantity INT NOT NULL,
    price INT NOT NULL
);

INSERT INTO products (name, price) VALUES
  ('Кофе молотый 250г', 750),
  ('Чай зелёный 100 пак', 450),
  ('Какао 200г', 520);
```

Запуск:

```bash
php run.php
```

---

## 🧭 Что использовано в этом примере

| Концепция | Где изучить подробнее |
|-----------|----------------------|
| XML-маппинг | [XML-маппинг (основы)](../reference/xml-mapping.md) |
| Отношения (collection + JOIN) | [Маппинг отношений](../reference/association-mapping.md) |
| Dynamic SQL (`<if>`, `<where>`) | [Динамический SQL](../reference/dynamic-sql-reference.md) |
| UnitOfWork | [Unit of Work](../reference/unit-of-work.md) |
| ClientRegistry | [Конфигурация](../reference/configuration.md) |
| RETURNING id | [Insert + returning](../reference/xml-mapping.md#-insert--создание-записей) |

---

## 🔗 См. также

- [Быстрый старт](getting-started.md) — минимальный рабочий путь
- [Первое CRUD-приложение](first-crud.md) — детальный CRUD
- [Пакетные операции](batch-operations.md) — bulk insert/update
- [Путь в прод](path-to-production.md) — checklist перед релизом
