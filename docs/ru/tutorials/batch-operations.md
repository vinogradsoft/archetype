# 📦 Пакетные операции

Пошаговый туториал: как делать batch insert/update/delete и как подключать batch в write-graph через `UnitOfWork`.

---

## 📋 Содержание

1. [Зачем нужны batch-операции](#-зачем-нужны-batch-операции)
2. [Batch INSERT](#-batch-insert)
3. [Batch UPDATE](#-batch-update)
4. [Batch DELETE](#-batch-delete)
5. [Bulk DML через `bulkParam`](#-bulk-dml-через-bulkparam)
6. [Batch через `UnitOfWork` и owned-коллекции](#-batch-через-unitofwork-и-owned-коллекции)
7. [`batchChunk` - разбиение на пакеты](#-batchchunk---разбиение-на-пакеты)
8. [Batch-select для чтения связей](#-batch-select-для-чтения-связей)
9. [Подводные камни](#-подводные-камни)

---

## 🎯 Зачем нужны batch-операции

Без batch вы обычно получаете один SQL-запрос на один элемент.

С batch можно отправлять сразу пачку, что уменьшает:

- количество round-trip к БД;
- накладные расходы на парсинг SQL;
- время flush для больших коллекций.

### Пример из жизни

Есть заказ с 2000 позициями. Вы хотите:

- вставить/обновить/удалить позиции за минимальное число обращений к БД;
- сделать это предсказуемо по времени (чтобы `flush()` не превращался в “2k запросов”).

В Archetype для этого обычно используют:

- “batch SQL” через `<foreach>` (один statement, который разворачивает список в SQL);
- “bulk DML” через `bulkParam` (один statement, который выполняется много раз по элементам коллекции);
- batch в write-graph (`UnitOfWork`) для owned-коллекций (`insertBatch/updateBatch/deleteBatch/detachBatch`).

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

## 🧱 Bulk DML через `bulkParam`

`bulkParam` это режим для `<insert>/<update>/<delete>`, в котором Archetype генерирует цикл по коллекции и выполняет один и тот же SQL много раз, подставляя значения из “bulk item”.

Отличия от batch SQL через `<foreach>`:

- SQL остаётся статическим (без генерации `VALUES (...), (...), ...`);
- не упираетесь в лимиты размера запроса/количества плейсхолдеров на “один гигантский statement”;
- но round-trip к БД остаётся (это не один INSERT на 1000 строк).

### Пример: bulk insert

```xml
<insert id="insertItemsBulk" bulkParam="items">
  INSERT INTO items (id, order_id, name, price)
  VALUES (#{items.id}, #{items.orderId}, #{items.name}, #{items.price})
</insert>
```

```php
interface OrderRepository
{
    /** @param Item[] $items */
    public function insertItemsBulk(array $items): void;
}
```

Правила и ограничения:

- `bulkParam` поддерживается только для DML: `<insert>/<update>/<delete>`.
- `bulkParam` не поддерживается с dynamic SQL (узлы `if/foreach/...`) и с `${...}` (textSubstitution).
- В плейсхолдерах нельзя ссылаться на `#{items}` целиком, используйте поля элемента (`#{items.id}` или короткая форма `#{id}`).
- Nested bulk paths запрещены: `#{items.user.id}` не поддерживается.

Нюанс по провайдерам:

- для bulk-операций есть capability guard `ProviderCapabilities::FEATURE_BULK`.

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

`batchChunk` ограничивает размер одной пачки для relation batch (write-graph) и для batch-select.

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
- Для bulk (`bulkParam`) нельзя использовать dynamic SQL и `${...}`.
- `IN (...)` и `CASE`-батчи легко превратить в DoS, если размер списка приходит извне. Ограничивайте входные массивы и используйте chunking там, где это имеет смысл.

---

## 🔗 См. также

- [Batch-select и N+1](../reference/batch-select.md)
- [Unit of Work](../reference/unit-of-work.md)
- [Маппинг отношений](../reference/association-mapping.md)
- [Главная](../index.md)
