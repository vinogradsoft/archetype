# XML merge: monorepo override example

This folder contains a minimal module-style example for `xml:merge`.

## Structure

- `ok/10-vendor/user.xml` — base mapper from vendor module.
- `ok/20-app/user-override.xml` — app override (`last wins`) for `select id="getUser"`.
- `conflict/10-vendor/user.xml` — same base mapper.
- `conflict/20-app/user-conflict.xml` — conflicting override (`update id="getUser"`).

Priority is defined by file path sorting. In this fixture:
- `10-vendor` is applied first.
- `20-app` overrides it.

## Run (OK case)

```bash
php bin/archetype xml:merge \
  --in docs-v1/specs/xml-merge-monorepo/ok \
  --out var/merged-xml/ok \
  --report-out var/merged-xml/ok/report.json \
  --json --pretty
```

Then validate/generate from merged XML:

```bash
php bin/archetype diagnostics --in var/merged-xml/ok --strict --json --pretty
php bin/archetype codegen --in var/merged-xml/ok --out var/generated/xml-merge-ok
```

## Run (conflict case)

```bash
php bin/archetype xml:merge \
  --in docs-v1/specs/xml-merge-monorepo/conflict \
  --strict
```

Expected result: merge conflict because `getUser` changes type (`select` -> `update`).
