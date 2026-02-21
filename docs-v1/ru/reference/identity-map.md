# 🗺️ Identity Map

`SharedIdentityMap` обеспечивает правило «один `(type, key)` -> один объект» в рамках общего `MapperRegistry`.

---

## 📋 Содержание

1. [Что хранит Identity Map](#-что-хранит-identity-map)
2. [`SharedIdentityMap` API](#-sharedidentitymap-api)
3. [Интеграция с `MapperRegistry`](#-интеграция-с-mapperregistry)
4. [Когда `select` использует Identity Map](#-когда-select-использует-identity-map)
5. [Relations и ограничения](#-relations-и-ограничения)
6. [`attach` / `merge` в runtime](#-attach--merge-в-runtime)
7. [Очистка и жизненный цикл](#-очистка-и-жизненный-цикл)

---

## 🎯 Что хранит Identity Map

Ключ в карте строится как `"{type}:{key}"`, где:
- `type` - `identityType` сущности (обычно FQCN);
- `key` - строковый ID (или составной ключ вида `a|b|c`).

Повторная загрузка того же ключа возвращает тот же экземпляр:

```php
$u1 = $userMapper->getUser(42);
$u2 = $userMapper->getUser(42);

assert($u1 === $u2);
```

---

## 🧩 `SharedIdentityMap` API

```php
use Archetype\Mapper\SharedIdentityMap;

$map = new SharedIdentityMap();
```

| Метод | Поведение |
|-------|-----------|
| `get(string $type, ?string $key): ?object` | Чтение объекта по ключу |
| `put(string $type, ?string $key, object $entity): void` | Сохранение объекта |
| `remove(string $type, ?string $key): void` | Удаление объекта |
| `clear(): void` | Полная очистка |

Если `key === null`, операции `get/put/remove` выполняются как no-op (или `null` для `get`).

---

## 🔗 Интеграция с `MapperRegistry`

`MapperRegistry` создаёт общий `SharedIdentityMap` автоматически и инжектит его в мапперы через `setIdentityMap(...)`.

```php
$registry = new MapperRegistry([
    User::class => fn() => UserRegistry::create($clients),
    Order::class => fn() => OrderRegistry::create($clients),
]);
```

Можно передать свой экземпляр:

```php
$identityMap = new SharedIdentityMap();
$registry = new MapperRegistry(
    mappers: [...],
    identityMap: $identityMap,
);
```

Или получить текущий:

```php
$identityMap = $registry->getIdentityMap();
```

---

## 📥 Когда `select` использует Identity Map

Для `select resultMap="..."` identity включается только если одновременно:
- у `resultMap` есть `<id>`;
- `readOnly != true`;
- `noIdentity != true`.

В этом режиме сгенерированный метод делает `identityGet(...)` перед сборкой объекта и `identityPut(...)` после сборки. Вместе с этим пишется snapshot (`snapshotPut(...)`).

Для `readOnly="true"` или `noIdentity="true"`:
- `identityGet/identityPut/snapshotPut` в метод не генерируются;
- на каждую строку строится новый объект.

Для `select resultType="..."` (scalar/array без `resultMap`) identity map не используется.

---

## 🔗 Relations и ограничения

Для `resultMap` с relations (`association`/`collection`) действуют parser-ограничения:
- `stream="true"` запрещён;
- `readOnly="true"` и `noIdentity="true"` запрещены.

В relation-гидрации:
- root-сущность проходит через global identity map (`identityGet/identityPut`);
- вложенные объекты дедуплицируются внутри текущего результата;
- для вложенных объектов global `identityPut` не выполняется (snapshot пишется только когда у target есть ID-key).

---

## 🔄 `attach` / `merge` в runtime

Сгенерированные мапперы с ID-`resultMap` получают identity-методы (`attachXxx`, `mergeXxx`) и реализуют `AttachMergeMapper`, если в mapper нет statement c id `attach`/`merge`.
`UnitOfWork::attach()`/`UnitOfWork::merge()` просто делегируют в этот контракт.

### `attach`

- вычисляет identity key (все части ключа должны быть ненулевыми и непустыми);
- если ключ отсутствует -> `RuntimeException`;
- если в map уже есть другой объект с тем же ключом -> `RuntimeException`;
- иначе кладёт объект в identity map и пишет snapshot.

### `merge`

- вычисляет identity key;
- если ключ отсутствует -> `RuntimeException`;
- если объект с таким ключом уже есть, возвращает существующий экземпляр;
- если объекта нет, кладёт переданный объект в map, пишет snapshot и возвращает его.

`merge` не копирует поля в существующий объект.

---

## 🧹 Очистка и жизненный цикл

Очистка всей карты:

```php
$registry->getIdentityMap()->clear();
```

Удаление конкретного ключа:

```php
$registry->getIdentityMap()->remove(User::class, (string) $user->id);
```

На `deleteGraph` сгенерированные write-методы удаляют сущность из identity map автоматически (если удалось вычислить key).

Практика для long-running процессов:
- очищать map между независимыми job/request;
- не держать один `MapperRegistry` бесконечно без `clear()`.

---

## 🔗 См. также

- [Unit of Work](unit-of-work.md)
- [Caching](caching.md)
- [XML mapping reference](xml-mapping-reference.md)
- [Главная](../index.md)
