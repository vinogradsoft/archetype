# Specs

This folder contains reference XML + SQL fixtures used for documentation and manual verification.
They are not a separate test suite by themselves.

Directories:
- v0: early minimal schema + XML examples.
- v1: main reference domain XML (users/posts/comments).
- v1-batch-composite: batch composite select example (schema + seed).
- cross-db-http: cross-db + HTTP example schema + seed.
- xml-merge-monorepo: module override demo for `xml:merge` (`vendor -> app`, plus conflict case).

Related docs:
- The main XML reference lives in `docs-v1/ru/reference/xml-mapping-reference.md`.
- `xml:merge` reference: `docs-v1/ru/reference/xml-merge.md`.
