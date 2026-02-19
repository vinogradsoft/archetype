# Видение Data Mapper (v1)

Этот документ фиксирует общее направление развития XML‑ориентированного data mapper.
Подробная спецификация XML — в `docs/reference/xml-spec-v1.md`, а семантика UoW — в `docs/design/uow-design_RU.md`.

## Цель
- Быстрый, сгенерированный код с минимальным runtime‑оверhead.
- Сущности — обычные PHP‑объекты без базовых классов.
- Максимум валидации и решений — на этапе генерации.

## Принципы
- Генерировать, а не интерпретировать.
- Явный SQL в XML (без авто‑SQL).
- Детерминированный вывод и предсказуемые ошибки.
- Минимум ветвлений и отсутствие граф‑сортировки во время выполнения.

## Входы
- XML mapper (MyBatis‑подобный).
- propertyMap/writeMap для доступа/конвертаций.
- В будущем: атрибуты/аннотации, схема БД как источник метаданных.

## Доступ к свойствам и value objects
- Допускаются приватные свойства.
- propertyMap задает стратегию чтения (`getter/property/reflection/method`).
- Конвертеры и `cast` поддерживают value objects.

## Привязка параметров
- Плейсхолдеры `#{param}`, `#{param.prop}` (глубина 1).
- Короткая форма `#{prop}` — только если один объектный параметр и нет конфликтов.
- Валидация имен параметров и свойств на этапе генерации.
- `<foreach>` поддерживает `#{item.prop}` для объектных элементов.

## Read mapping
- resultMap + `<association>/<collection>`.
- Локальный кэш на уровне метода.
- IdentityMap на уровне маппера: при наличии id‑колонок возвращается уже созданный объект.

## Write mapping
- writeMap описывает доступ/конвертации, но не генерирует SQL.
- writeMap может использоваться для allowlist полей при partial‑update (write=update/both).
- write‑graph и порядок операций задаются генерацией.
- ownership/orphanRemoval/detach на уровне XML формируют каскады и порядок.
- Для owned‑коллекций доступен batch‑insert/delete/update (insertBatch/deleteBatch/updateBatch) без foreach.

## Стратегия идентификаторов
- `assigned` требует id до insert.
- `generated` допускает null до insert; id устанавливается после insert.
- `persistMissingId="insert"` разрешает `persist()` без id (только при `generated`).

## Dynamic SQL
- Поддерживаются `if/choose/where/set/trim/foreach/bind`.
- `${}` возможны только при включенном textSubstitution.

## Unit of Work (явный)
- Явные операции `add/persist/remove/removeOrphans`.
- `attach/merge` для detached‑сущностей.
- Опциональный change‑tracking через `snapshot/markDirty`.
- Partial‑update через список `fields`.
- UoW вызывает мапперы через контракт WriteGraphMapper (без runtime‑discovery).

Подробности — в `docs/design/uow-design_RU.md`.

## Сгенерированные части
- DataAccess (SQL + биндинг).
- ObjectConstructor (быстрые гидраторы).
- Mapper/Repository + Registry.

## Производительность
- Граф операций фиксируется при генерации.
- Рантайм‑код максимально прямолинеен и предсказуем.

## Вне текущего scope
- Неявный change‑tracking по умолчанию.
- Автоматическая генерация SQL из writeMap.
- Глубокие property‑пути и сложные выражения в SQL.

## Идеи на будущее
- Schema‑driven генерация.
- Атрибуты/аннотации как входной формат.
- HTTP‑транспорт как альтернатива DB.
