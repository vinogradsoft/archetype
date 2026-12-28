# Archetype documentation

[Project overview](../../README.md) · [Roadmap](../../ROADMAP.md) · [Русский](../ru/index.md)

> [!WARNING]
> Archetype is still in development. Try it with disposable data. APIs, mappings and generated code can change before the first stable release.
>
> We test Archetype on Linux. Windows is untested and currently unsupported.

Start with a question you can answer by running a few lines of PHP. If you read a temperature of `12`, set it to `15` and load the station again, which value comes back?

[Run the weather station](https://github.com/vinogradsoft/archetype-examples) or [build it step by step](getting-started.md). Try it twice, once with `flush()` and once without it. Each run starts with a fresh SQLite table in memory.

## Explore the example

| Question | Guide |
| --- | --- |
| How does `degrees_c` become `$station->temperature`? | [Follow a value through the mapping](mapping.md) |
| Can I use a PHP attribute for a query? | [Add a method that returns a single number](mapping.md#declare-a-query-with-php-attributes) |
| How do I check a change before replacing the generated classes? | [Preview the generated files](cli.md#check-and-generate-a-mapper) |
| Why can two reads give me the same PHP object? | [Look at identity and change tracking](runtime.md#understand-a-managed-object) |
| What happens to my edits if the transaction rolls back? | [Try a transaction](runtime.md#use-a-transaction) |

## Further reading

The [Russian guides](../ru/index.md) include runnable examples of [dynamic filters](../ru/tutorials/dynamic-sql.md), [loading related objects](../ru/tutorials/working-with-relations.md), [batch writes](../ru/tutorials/batch-operations.md) and [second-level caching](../ru/reference/l2-cache.md).

If you're changing Archetype itself, see [Contributing](../../CONTRIBUTING.md) for the test commands. Check the [changelog](../../CHANGELOG.md) before upgrading an application.
