# 📦 Пакетные операции

Пошаговый туториал: как делать batch insert/update/delete и как подключать batch в write-graph через `UnitOfWork`.

---

## 📋 Содержание

1. [Зачем нужны batch-операции](#-зачем-нужны-batch-операции)
2. [Batch INSERT](#-batch-insert)
3. [Batch UPDATE](#-batch-update)
4. [Batch DELETE](#-batch-delete)
5. [Batch через `UnitOfWork` и owned-коллекции](#-batch-через-unitofwork-и-owned-коллекции)
6. [`batchChunk` - разбиение на пакеты](#-batchchunk---разбиение-на-пакеты)
7. [Batch-select для чтения связей](#-batch-select-для-чтения-связей)
8. [Подводные камни](#-подводные-камни)

---

## 🎯 Зачем нужны batch-операции

Без batch вы обычно получаете один SQL-запрос на один элемент.

С batch можно отправлять сразу пачку, что уменьшает:

- количество round-trip к БД;
- накладные расходы на парсинг SQL;
- время flush для больших коллекций.

---

## ➕ Batch INSERT

```xml
<insert id="insertItemsBatch">
  INSERT INTO items (id, order_id, name, price)
  VALUES
  <foreach collection="items" item="item" separator=",">
    (#{item.id}, #{item.orderId}, #{item.name}, #{item.price})
  </foreach>
</insert>
```

```php
interface OrderRepository
{
    /** @param Item[] $items */
    public function insertItemsBatch(array $items): void;
}
```

---

## ✏️ Batch UPDATE

Частый шаблон - `CASE` + `IN`:

```xml
<update id="updateItemsBatch">
  UPDATE items
  <set>
    price = CASE id
    <foreach collection="items" item="item" separator=" ">
      WHEN #{item.id} THEN #{item.price}
    </foreach>
    END
  </set>
  WHERE id IN
  <foreach collection="items" item="item" open="(" close=")" separator=",">
    #{item.id}
  </foreach>
</update>
```

---

## ⚠️ Batch DELETE

```xml
<delete id="deleteItemsBatch">
  DELETE FROM items
  WHERE id IN
  <foreach collection="items" item="item" open="(" close=")" separator=",">
    #{item.id}
  </foreach>
</delete>
```

Если удобнее удалять по массиву ID, можно использовать `collection="ids"` и `item="id"`.

---

## 🔄 Batch через `UnitOfWork` и owned-коллекции

Для write-graph batch на relation используются атрибуты:

- `insertBatch` / `insertBatchParam`;
- `updateBatch` / `updateBatchParam`;
- `deleteBatch` / `deleteBatchParam`;
- `detachBatch` / `detachBatchParam` (для `deleteMode="detach"`).

Пример owned-коллекции:

```xml
<resultMap id="OrderMap" type="App\Order\Order"
           insert="insertOrder" update="updateOrder" delete="deleteOrder">
  <id property="id" column="id"/>
  <result property="total" column="total"/>

  <collection property="items"
              resultMap="ItemMap"
              ownership="owned"
              insertBatch="insertItemsBatch"
              updateBatch="updateItemsBatch"
              deleteBatch="deleteItemsBatch"
              batchChunk="1000"/>
</resultMap>
```

```php
$uow->add($order);
$uow->flush();
```

`UnitOfWork` при flush будет использовать batch-statement-ы для этой коллекции.

---

## 📏 `batchChunk` - разбиение на пакеты

`batchChunk` ограничивает размер одной пачки.

```xml
<collection property="items"
            resultMap="ItemMap"
            ownership="owned"
            insertBatch="insertItemsBatch"
            deleteBatch="deleteItemsBatch"
            batchChunk="1000"/>
```

Если элементов 5000 и `batchChunk="1000"`, будет 5 batch-вызовов.

Рекомендация старта:

- узкие записи: `1000`;
- широкие записи: `200-500`.

---

## 🔎 Batch-select для чтения связей

Отдельный сценарий: `batch="true"` для relation с `select`, чтобы убрать N+1.

```xml
<association property="author"
             select="findUsersByIds"
             column="user_id"
             batch="true"
             batchChunk="200"/>
```

Это batch для чтения, а не для write-graph.

---

## ⚠️ Подводные камни

- Write-batch атрибуты (`insertBatch/updateBatch/deleteBatch/detachBatch`) разрешены только для `ownership="owned"` у `<collection>`.
- `batchChunk` должен быть положительным целым.
- Если у batch-statement параметр называется не `items`, задайте `*BatchParam` (`insertBatchParam`, `updateBatchParam` и т.д.).
- Для `batch="true"` (select relation) нельзя одновременно включать `lazy="true"`.

---

## 🔗 См. также

- [Batch-select и N+1](../reference/batch-select.md)
- [Unit of Work](../reference/unit-of-work.md)
- [Маппинг отношений](../reference/association-mapping.md)
- [Главная](../index.md)
