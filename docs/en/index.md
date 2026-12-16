# Archetype documentation

[Project overview](../../README.md) · [Русский](../ru/index.md)

Archetype generates a PHP implementation of your repository interface. The SQL lives alongside the mapping, so you can see exactly which columns a read needs and which statement performs a write.

## Start with a working application

[Build a mapper with SQLite](getting-started.md). The walkthrough includes every file, a Composer setup for a local checkout, a table in memory and a read after a change has been flushed.

## Follow a query from source to database

1. [Describe the query](mapping.md). Bind arguments, map columns to properties and choose the return type.
2. [Generate and check the implementation](cli.md). Preview output, inspect diagnostics and keep generated classes on the application autoloader.
3. [Use the generated mapper](runtime.md). Register a connection, read an object, track changes and set a transaction boundary.

## Go further

The [Russian reference](../ru/reference/README.md) covers [dynamic SQL](../ru/reference/dynamic-sql-reference.md), [relations](../ru/reference/association-mapping.md), [batch loading](../ru/reference/batch-select.md), [second-level caching](../ru/reference/l2-cache.md) and [schema tools](../ru/reference/schema-tools.md).

For library development, see [Contributing](../../CONTRIBUTING.md). The [changelog](../../CHANGELOG.md) lists changes that affect applications.
