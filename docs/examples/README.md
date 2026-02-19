# Examples (Docs)

Runnable examples live in a separate repo. Locally, you can keep them under `__dev/examples` (gitignored).

Human-friendly XML templates live in `resources/templates/xml`.
Test fixtures live in `tests/fixtures/xml/examples` (kept in sync with templates).

Current examples:
- basic-read.xml
- basic-crud.xml
- cross-db-http.xml
- generated-id.xml
- boilerplate-assigned.xml
- boilerplate-generated.xml
- boilerplate-owned.xml
- owned-relations.xml
- ownership-detach.xml
- ownership-orphan-removal.xml
- owned-insert-batch.xml
- owned-update-batch.xml
- owned-delete-batch.xml
- select-with-relations.xml
- select-batch-chunk.xml
- partial-update.xml
- write-map.xml

Boilerplate templates (minimal):
- boilerplate-assigned.xml (assigned id + CRUD)
- boilerplate-generated.xml (generated id + persistMissingId)
- boilerplate-owned.xml (owned collection + orphanRemoval)
- boilerplate-embeddable.xml (value object / embeddable map)
