# Templates

This directory contains starter assets for new projects.
XML boilerplate templates mirror `tests/fixtures/xml/examples` and are kept in sync.

IDE-only XSD for XML autocomplete:
- `resources/xsd/mapper-v1.xsd`
- Templates in `xml/` already include `xsi:noNamespaceSchemaLocation`.
- XSD is not used by runtime parser/diagnostics validation.

Templates:
- `xml/boilerplate-assigned.xml` (assigned id + CRUD)
- `xml/boilerplate-generated.xml` (generated id + persistMissingId)
- `xml/boilerplate-owned.xml` (owned collection + orphanRemoval)
- `xml/boilerplate-link.xml` (many-to-many link/unlink helpers)
- `xml/boilerplate-embeddable.xml` (embeddable value object mapping)
- `starter/` (minimal runnable project skeleton)
