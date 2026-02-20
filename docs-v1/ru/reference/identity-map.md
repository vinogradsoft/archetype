# 🗺️ Identity Map

Гарантия уникальности объектов: один ключ → один экземпляр сущности в памяти.

---

## 📋 Содержание

1. [Что такое Identity Map](#-что-такое-identity-map)
2. [SharedIdentityMap](#-sharedidentitymap)
3. [Интеграция с MapperRegistry](#-интеграция-с-mapperregistry)
4. [Поведение при SELECT](#-поведение-при-select)
5. [Очистка](#-очистка)
6. [Взаимодействие с UoW](#-взаимодействие-с-uow)

---

## 🎯 Что такое Identity Map

Identity Map — паттерн, гарантирующий что в рамках одного контекста (запроса, сессии) для каждой комбинации `(тип, ключ)` существует ровно один объект в памяти.

Без Identity Map:

```php
$user1 = $mapper->getUser(1);
$user2 = $mapper->getUser(1);
// $user1 !== $user2 — два разных объекта с одинаковыми данными
```

С Identity Map:

```php
$user1 = $mapper->getUser(1);
$user2 = $mapper->getUser(1);
// $user1 === $user2 — один и тот же объект
```

### Зачем это нужно

- **Консистентность**: изменения в одном месте видны везде
- **Экономия памяти**: один объект вместо дубликатов
- **Корректность UoW**: Unit of Work отслеживает конкретный экземпляр

---

## 🧩 SharedIdentityMap

Реализация Identity Map в Archetype:

```php
use Archetype\Mapper\SharedIdentityMap;

$identityMap = new SharedIdentityMap();
```

### API

| Метод | Описание |
|-------|----------|
| `get(string $type, ?string $key): ?object` | Получить сущность по типу и ключу |
| `put(string $type, ?string $key, object $entity): void` | Сохранить сущность |
| `remove(string $type, ?string $key): void` | Удалить сущность |
| `clear(): void` | Очистить всю карту |

### Как формируется ключ

Внутри карты ключ — строка `"{type}:{key}"`:

```
App\User:42
App\Order:abc-123
```

- `type` — FQCN класса сущности
- `key` — значение первичного ключа (строковое представление)

> 💡 Если `key` равен `null`, все операции игнорируются (новая сущность без ID).

---

## 🔗 Интеграция с MapperRegistry

MapperRegistry автоматически создаёт и передаёт Identity Map всем сгенерированным мапперам:

```php
$mapperRegistry = new MapperRegistry([
    User::class => fn() => UserRegistry::create($clients),
    Order::class => fn() => OrderRegistry::create($clients),
]);

// Все мапперы разделяют один SharedIdentityMap
```

### Явная передача

Можно передать свой Identity Map:

```php
$identityMap = new SharedIdentityMap();

$mapperRegistry = new MapperRegistry(
    mappers: [...],
    identityMap: $identityMap,
);
```

### Получение

```php
$identityMap = $mapperRegistry->getIdentityMap();
```

---

## 📥 Поведение при SELECT

Сгенерированные мапперы проверяют Identity Map при гидрации:

1. Из БД приходит строка с `id = 42`, тип `App\User`
2. Маппер проверяет: `identityMap->get('App\User', '42')`
3. Если объект **найден** → возвращается существующий экземпляр (данные из БД не перезаписывают)
4. Если **не найден** → создаётся новый, помещается в карту, возвращается

```php
// Первый запрос: объект создаётся и помещается в карту
$user = $mapper->getUser(1);

// Второй запрос: объект берётся из карты
$sameUser = $mapper->getUser(1);

assert($user === $sameUser); // true — один экземпляр
```

### При загрузке коллекций

Если `getUsers()` возвращает пользователя с `id = 1`, и он уже есть в карте, используется существующий экземпляр:

```php
$user = $mapper->getUser(1);
$user->name = 'Modified';

$users = $mapper->getUsers(); // SELECT все пользователи
// Пользователь с id=1 в массиве — тот же объект с name='Modified'
```

### При загрузке связей

Identity Map работает и для ассоциаций:

```php
$order = $mapper->getOrder(1);       // загружает order.user через JOIN
$user = $mapper->getUser($order->user->id); // тот же объект
assert($order->user === $user); // true
```

---

## 🧹 Очистка

### Полная очистка

```php
$identityMap->clear();
```

После очистки следующий SELECT создаст новые объекты.

### Удаление одной сущности

```php
$identityMap->remove(User::class, (string) $user->id);
```

### Когда очищать

- **Между HTTP-запросами** — если MapperRegistry переиспользуется
- **После flush** — если нужно перечитать данные из БД
- **При длительных процессах** — для освобождения памяти

---

## 🔄 Взаимодействие с UoW

### attach

`attach()` помещает сущность в Identity Map, делая её «известной» системе без отслеживания изменений:

```php
$uow->attach($user);
// Теперь $user будет возвращаться из Identity Map при запросах
```

### merge

`merge()` обновляет данные существующего экземпляра в Identity Map данными из нового объекта:

```php
$freshUser = $mapper->getUser(1); // Новые данные из БД
$uow->merge($freshUser);
// Существующий экземпляр в карте обновлён
```

### remove

`remove()` удаляет сущность и из Identity Map:

```php
$uow->remove($user);
$uow->flush();
// $user удалён из БД и из Identity Map
```

---

## 🔗 См. также

- [Unit of Work](unit-of-work.md) — attach, merge, remove
- [Архитектура](architecture.md) — MapperRegistry
- [Главная](../index.md) — навигация
