# Archetype roadmap

Our goal for the first stable release is to let you add a mapping, regenerate PHP and use the new repository without maintaining a second list of entity classes. You keep control of the SQL, the repository interface and the transaction boundary.

Archetype will continue to resolve mapping decisions at build time. The generated PHP must run without the compiler or a dependency injection container.

For what works today, see the [documentation](docs/en/index.md) and [changelog](CHANGELOG.md).

## Before the first stable release

### Connect generated mappers to an application

- Generate service definitions for plain PHP applications and dependency injection containers.
- Build `MapperRegistry` from the mappings. Share one mapper instance per session across its repository and all the entity types it handles. Report ambiguous registrations before the first write.
- Let a repository expose just `find()` while the unit of work uses internal `INSERT`, `UPDATE` and `DELETE` statements. You can still expose direct writes when your application needs them.

### Keep objects and cached results consistent

- Let a write declare which cached queries in other mappers it affects. After a station is renamed and the change commits, the next weather report should show the new name. A rollback should leave the cached report usable.
- Treat unreadable entries as cache misses. Limit the size and nesting depth of serialised entries in Redis and Memcached without rechecking every row on a query cache hit.
- Let applications reload or detach one managed object while keeping other pending changes. Protect unsaved edits by default.
- Document and test how long-running workers start a fresh session for each job, including after a failed transaction.

### Map PHP values to SQL parameters

- Identify the statement, parameter path and expected conversion when a value cannot be bound. Report the problem at build time when the mapping gives enough information.
- Let authors declare one converter for both reading and writing while keeping separate conversions available.
- Let value objects serve as identifiers without requiring `__toString()` to produce the database key.

### Remove the built-in HTTP client for SQL gateways

Drop the `http` provider, its token handling and the package requirement for `ext-curl`. Applications using the gateway will need to [register their own client](docs/en/runtime.md#register-a-client-factory). PDO, read replicas and named connections remain part of the core.

## How we will check the release

We will install the package in a clean application and run the examples. We will check SQL, bindings, query counts, transactions and cache behaviour across the [CI matrix](.github/workflows/ci.yml) and publish migration steps for changes to mappings, registration and generated classes.

## Research

These questions can remain open at the first stable release.

- Can optional diagnostics flag incomplete JOIN conditions using a known schema?
- How could applications coordinate a commit across independent databases and recover after a failure? [Current multi-client transactions](docs/en/runtime.md#more-than-one-connection) can commit partially.

## Feedback

If a planned change affects your application, [share a small example](CONTRIBUTING.md) with the mapping, expected SQL and desired result.
