# Working on Archetype

Archetype is a SQL-first Data Mapper for PHP 8.4+. It compiles XML and PHP attributes into PHP classes that bind arguments, execute application SQL and build objects. Move decisions that depend only on the mapping into the compiler.

Start with the [working example](README.md), [contributor guide](CONTRIBUTING.md) and the relevant [English](docs/en/index.md) or [Russian](docs/ru/index.md) reference. The [architecture guide](docs/ru/reference/architecture.md) maps compiler stages to classes.

## Where to make a change

- Trace a failing method from its XML or PHP attributes through `MapperDraft`, `MappingCompiler`, `CompiledMapping` and `StubGenerator`. Inspect generated files under `var/`, fix the producing stage and regenerate.
- Keep parsing, linking, validation, planning and PHP emission separate. Both input formats share statement semantics. Keep `Codegen\Ir` independent of other project layers. Resolve known types, access paths and SQL variants during compilation. Renderers consume these decisions.
- Generated PHP and runtime helpers must work without the compiler. Keep static SQL and bindings direct. Emit ordinary PHP for dynamic branches and loops. Avoid repeating reflection, mapping analysis or dialect selection on each call when the answer is known at build time.
- The generated repository implements the application interface. The registry creates the mapper. The mapper coordinates data access, object construction and managed state. For write changes, check identity, snapshots, cache effects and rollback through `UnitOfWork`.
- Before the first stable release, breaking changes are acceptable when they simplify the design. Migrate affected callers, tests, examples and documentation together. Remove superseded paths without leaving compatibility shims solely for older versions.

## XML validation and editor support

- The PHP compiler defines and enforces the mapping rules. Validate mappings in PHP independently of the XSD. Never restrict a feature just because the schema cannot express it.
- The [mapper schema](resources/xsd/mapper-v1.xsd) provides IDE completion and early feedback. Mirror every rule that XSD 1.0 can express reliably for a single input file. Leave checks that need more context to PHP. For example, an `<include>` may reference a fragment defined in another file.
- When XML syntax changes, test valid inputs and PHP diagnostics for invalid inputs. Update the schema, [schema tests](tests/Unit/CodegenXsdHintTest.php), fixtures and documentation where applicable. Explain intentional differences in the tests.

## SQL and generated code

- Reuse the shared SQL lexer and clause helpers. Respect quoting, comments, parameter paths and statement boundaries. Distinguish bound values (`#{...}`) from text substitutions (`${...}`). Keep dialect syntax separate from capabilities reported by a live client.
- When rewriting SQL, verify the final statement, active bindings and returned or affected rows. Test static and dynamic forms, automatic and fixed dialects where relevant. If a required filter cannot be applied reliably, report the error before executing the query.
- For a new dynamic SQL node, cover parsing and every applicable `SqlVisitor` pass, including planning, generation and `explain`.
- Exercise generated methods through a real call. Inspect any generated PHP diff before updating [contract snapshots](tests/Integration/CodegenContractSnapshotTest.php). For performance-sensitive changes, compare equivalent workloads and query counts. Measure compilation and execution separately.

## Verification

Run commands from the repository root. Install development dependencies with `composer install` if needed. Use `php bin/archetype` in this checkout. Start with a focused regression test in `tests/Unit` or `tests/Integration` and small synthetic inputs in `tests/fixtures`.

```sh
composer test -- --filter MappingCompilerTest
php bin/archetype explain --in tests/fixtures/xml/e2e --statement pageForShare --dialect mariadb
php bin/archetype diagnostics --in tests/fixtures/xml/e2e --strict --no-sql
```

Use focused checks while iterating. Follow the [contributor checklist](CONTRIBUTING.md) before submitting a patch. See [CI](.github/workflows/ci.yml) for the full matrix.

| Change | Checks |
| --- | --- |
| PHP code | `composer lint`, `composer analyse`, `composer test` |
| Dependencies between layers or generated classes | `composer test-architecture -- --fail-on-skipped` |
| SQL and query counts | `composer test -- --testsuite sql-contract --fail-on-skipped` |
| Security-sensitive behavior | `composer test-security -- --fail-on-skipped` |
| Database-specific behavior | `composer test-e2e -- --fail-on-skipped` with the affected drivers |
| Distribution or installation | `bash tests/Package/verify.sh` checks `HEAD`. Pass a prepared ZIP to check uncommitted changes. |

The default suite uses SQLite and includes the architecture, security and SQL contract checks. Some cache tests require Redis or Memcached. Server E2E tests change and remove tables. Use dedicated disposable databases, pairing PostgreSQL with MySQL and then MariaDB as described in [CONTRIBUTING.md](CONTRIBUTING.md).

For user-visible changes, update the affected English and Russian documentation and [changelog](CHANGELOG.md). Note any required regeneration or migration. Report checks run, failures and skips. Keep credentials, local setup, generated output and benchmark reports out of patches.
