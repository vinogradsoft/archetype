# 📦 Пакетные операции

Пошаговый туториал: batch insert, batch update, batch delete и chunking.

---

## 📋 Содержание

1. [Зачем нужны batch-операции](#-зачем-нужны-batch-операции)
2. [Batch INSERT](#-batch-insert)
3. [Batch UPDATE](#-batch-update)
4. [Batch DELETE](#-batch-delete)
5. [batchChunk — разбиение на пакеты](#-batchchunk--разбиение-на-пакеты)
6. [Batch через UoW и owned-коллекции](#-batch-через-uow-и-owned-коллекции)
7. [Batch-select](#-batch-select)

---

## 🎯 Зачем нужны batch-операции

Одиночные операции на каждый элемент — медленно:

```
INSERT INTO items VALUES (1, 'A');  -- 1 запрос
INSERT INTO items VALUES (2, 'B');  -- 1 запрос
INSERT INTO items VALUES (3, 'C');  -- 1 запрос
-- 1000 элементов = 1000 запросов
```

Batch — за один запрос:

```sql
INSERT INTO items VALUES (1, 'A'), (2, 'B'), (3, 'C'), ...;
-- 1000 элементов = 1 запрос
```

---

## ➕ Batch INSERT

### XML

```xml
<insert id="insertItems">
  INSERT INTO items (name, price, order_id) VALUES
  <foreach collection="items" item="item" separator=",">
    (#{item.name}, #{item.price}, #{item.orderId})
  </foreach>
</insert>
```

### Интерфейс

```php
interface OrderRepository
{
    /** @param Item[] $items */
    public function insertItems(array $items): void;
}
```

### Использование

```php
$items = [
    new Item(name: 'Widget', price: 100, orderId: 1),
    new Item(name: 'Gadget', price: 200, orderId: 1),
    new Item(name: 'Gizmo', price: 150, orderId: 1),
];

$mapper->insertItems($items);
// INSERT INTO items (name, price, order_id) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?)
```

### С RETURNING (PostgreSQL)

```xml
<insert id="insertItems" keyProperty="items[].id">
  INSERT INTO items (name, price, order_id) VALUES
  <foreach collection="items" item="item" separator=",">
    (#{item.name}, #{item.price}, #{item.orderId})
  </foreach>
  RETURNING id
</insert>
```

---

## ✏️ Batch UPDATE

### Вариант 1: UPDATE с CASE

```xml
<update id="updatePrices">
  UPDATE items SET price = CASE id
  <foreach collection="items" item="item">
    WHEN #{item.id} THEN #{item.price}
  </foreach>
  END
  WHERE id IN
  <foreach collection="items" item="item" open="(" close=")" separator=",">
    #{item.id}
  </foreach>
</update>
```

### Вариант 2: Поштучно через цикл в PHP

Для сложных обновлений проще вызвать update в цикле, обернув в транзакцию:

```php
$tx->beginTransaction();
try {
    foreach ($items as $item) {
        $mapper->updateItem($item);
    }
    $tx->commit();
} catch (\Throwable $e) {
    $tx->rollBack();
    throw $e;
}
```

---

## ⚠️ Batch DELETE

### По списку ID

```xml
<delete id="deleteItems">
  DELETE FROM items
  WHERE id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</delete>
```

### Использование

```php
$mapper->deleteItems(ids: [1, 2, 3, 4, 5]);
// DELETE FROM items WHERE id IN (?, ?, ?, ?, ?)
```

---

## 📏 batchChunk — разбиение на пакеты

При большом количестве элементов можно разбить на чанки с помощью `batchChunk` на уровне owned-коллекций:

```xml
<collection property="items" resultMap="ItemMap"
            ownership="owned"
            insertBatchId="insertItems"
            updateBatchId="updateItems"
            deleteBatchId="deleteItems"
            batchChunk="1000"/>
```

При flush с 5000 элементов → 5 запросов по 1000.

### Почему нужен chunking

- PostgreSQL: ограничение на количество параметров (~32767)
- MySQL: ограничение `max_allowed_packet`
- Оптимальный размер пакета зависит от ширины строки и СУБД

### Рекомендуемые размеры

| Количество колонок | batchChunk |
|--------------------|-----------|
| 2–5 | 1000–5000 |
| 5–10 | 500–1000 |
| 10–20 | 200–500 |
| 20+ | 100–200 |

---

## 🔄 Batch через UoW и owned-коллекции

UoW автоматически использует batch для owned-коллекций, если указаны `insertBatchId`/`updateBatchId`/`deleteBatchId`:

### XML

```xml
<resultMap id="OrderMap" type="App\Order"
           insert="insertOrder" update="updateOrder" delete="deleteOrder">
  <id property="id" column="id"/>
  <result property="total" column="total"/>
  <collection property="items" resultMap="ItemMap"
              ownership="owned"
              insertBatchId="insertItems"
              deleteBatchId="deleteItems"
              batchChunk="1000"/>
</resultMap>

<insert id="insertItems">
  INSERT INTO items (name, price, order_id) VALUES
  <foreach collection="items" item="item" separator=",">
    (#{item.name}, #{item.price}, #{item.orderId})
  </foreach>
</insert>

<delete id="deleteItems">
  DELETE FROM items WHERE id IN
  <foreach collection="ids" item="id" open="(" close=")" separator=",">
    #{id}
  </foreach>
</delete>
```

### PHP

```php
$order = new Order();
$order->total = 450;
$order->items = [
    new Item(name: 'A', price: 100),
    new Item(name: 'B', price: 200),
    new Item(name: 'C', price: 150),
];

$uow->add($order);
$uow->flush();
// 1. INSERT order
// 2. INSERT items (batch)
```

---

## 🔎 Batch-select

Отдельная тема — пакетная **загрузка** связанных сущностей через `batch="true"` для решения N+1:

```xml
<association property="author"
             select="findUsersByIds" column="user_id"
             batch="true" batchChunk="200"/>
```

Подробнее: [Batch-select и N+1](../reference/batch-select.md).

---

## 🔗 См. также

- [Batch-select и N+1](../reference/batch-select.md) — пакетная загрузка
- [Динамический SQL](../reference/dynamic-sql-reference.md) — foreach
- [Unit of Work](../reference/unit-of-work.md) — flush и owned-коллекции
- [Главная](../index.md) — навигация
