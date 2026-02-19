# Specs (Docs)

This folder contains reference XML + SQL fixtures used for documentation and
manual verification. They are not a separate test suite by themselves.

Directories:
- v0: early minimal schema + XML examples.
- v1: main reference domain XML (users/posts/comments).
- v1-batch-composite: batch composite select example (schema + seed).
- cross-db-http: cross-db + HTTP example schema + seed.
- xml-merge-monorepo: module override demo for `xml:merge` (`vendor -> app`, plus conflict case).

Related docs:
- XML spec: `docs/reference/xml-spec-v1.md`
- UoW design: `docs/design/uow-design.md` / `docs/design/uow-design_RU.md`
- Examples (human-friendly): `docs/examples/README.md`
