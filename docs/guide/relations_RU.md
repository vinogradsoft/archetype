# Relations (RU)

Кратко: связи, ownership, orphanRemoval.

## Основные варианты
- `<association>` — 1‑1 / many‑to‑one
- `<collection>` — 1‑N

### Пример: association
```
<association property="profile"
             select="getProfileByUserId"
             column="id"/>
```

### Пример: collection
```
<collection property="projects"
            select="getProjectsByUserId"
            column="id"
            collectionClass="Archetype\Util\ArrayList"/>
```

## Ownership
- `ownership="owned"` — управляешь зависимой сущностью (insert/update/delete).
- `deleteMode="detach"` — при удалении разрываем связь, не удаляем дочернюю сущность.
- `orphanRemoval="true"` — orphan удаляется (по owner или batch).

Подробности: `docs/design/uow-design_RU.md` и `docs/reference/xml-spec-v1.md`.
