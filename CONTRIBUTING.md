# Contributing to Archetype

For a bug report, include the PHP version, the database driver, a small mapper, the interface and the difference between the expected and actual result. Use synthetic data. Please report security issues [privately](SECURITY.md).

## Set up a checkout

For an external contribution, fork `vinogradsoft/archetype` and create a branch from the latest upstream `develop`.

Use PHP 8.4 or later with DOM, cURL, PDO, PDO SQLite and the extensions required by PHPUnit. Install Composer 2.2 or later.

```sh
composer install
composer validate --strict
composer test
```

The default suite runs unit, integration and SQL contract tests. SQLite tests create their own data. Integration tests for optional cache backends can be skipped when their services or extensions are unavailable. No application checkout or database dump is required.

## Make a change

1. Reproduce the behavior in a focused test. Put test classes and reusable helpers under `tests/Unit`, `tests/Integration` or `tests/Support`. Keep input files in `tests/fixtures`.
2. Follow the mapping through parsing, linking, contract checks, planning and PHP generation. Fix the source of a generated behavior. You can inspect generated files under `var/`.
3. For XML contract changes, check the [editor schema](resources/xsd/mapper-v1.xsd), parser diagnostics and relevant mapping examples. For SQL changes, check the affected database drivers.
4. Update the [documentation](docs/en/index.md) and [changelog](CHANGELOG.md) for user-visible changes.

Use a focused test while iterating. Before submitting, run the checks below.

```sh
composer test -- --filter SchemaToolJsonInputTest
composer lint
composer analyse
composer test
composer test-architecture -- --fail-on-skipped
composer test-security -- --fail-on-skipped
php bin/archetype diagnostics --in tests/fixtures/xml/e2e --strict --no-sql
```

The architecture and security groups also run in the default suite. The SQL contract suite checks generated statements and query counts. Run it separately with `composer test -- --testsuite sql-contract --fail-on-skipped`.

The architecture tests resolve references to PHP types in `src/` and representative generated mappers. Keep the intermediate representation independent of other project layers. Resolve references in `Codegen\Linking`. Validators and planners read the sealed mapping independently. Planners supply data to renderers. When changing these boundaries, compare direct compilation with [partial validation followed by composition](docs/en/mapping.md#check-and-extend-a-partial-mapping). Runtime classes and generated PHP must work without the compiler. A cycle within `Archetype` reports the type chain and the first source location for each edge. The check ignores comments, string literals, dynamic names and unused imports.

Keep `Archetype\Sql` independent of all other project namespaces. Both `Database` and `Query` use this layer directly and must work without `Codegen`. Put quoting and token rules in `Sql`, mapper directive checks in `Codegen\Dialect`, and server capability detection in `Database`. `Query\QueryInterpolation` reads nested queries and merges their bindings.

## Test database behavior

Use **dedicated disposable databases**. These tests create, modify and remove tables. Install PDO PostgreSQL and PDO MySQL. Create one empty PostgreSQL database and one empty MySQL or MariaDB database and grant the test users access to them.

Copy [.env.example](.env.example) to a private file and edit the values for your test servers. Export them to the process running PHPUnit. With a trusted, shell-compatible `.env` at the repository root, run

```sh
(
  set -a
  . ./.env
  set +a
  composer test-e2e -- --fail-on-skipped
)
```

Both connections are required for the cross-database tests. CI pairs PostgreSQL 16 with MariaDB 11 and MySQL 8.4 in separate jobs. To check row locks locally, run the following command with the same environment. The tests open two independent sessions per database.

```sh
composer test-e2e -- --filter DbE2ePessimisticLockTest --fail-on-skipped
```

Keep credentials, local configuration and generated code out of patches.

## Verify the package

The [CI workflow](.github/workflows/ci.yml) checks the archive on PHP 8.4, 8.5 and 8.6. Run the same check with Bash, Git, Composer, `diff` and PDO SQLite.

```sh
bash tests/Package/verify.sh
```

The script archives `HEAD`, installs the ZIP into a temporary application without development dependencies, compares the installed files with the checkout, and runs the [English](docs/en/getting-started.md) and [Russian](docs/ru/tutorials/getting-started.md) example as one application. To check a prepared archive that includes local changes, pass its path as the first argument.

## Submit a patch

Push your branch to your fork and [open a pull request](https://docs.github.com/en/pull-requests/how-tos/create-pull-requests/creating-a-pull-request-from-a-fork). Select `vinogradsoft/archetype` as the base repository and `develop` as the base branch. Maintainers merge accumulated changes from `develop` into `main` separately.

Describe the behavior change, any mapping or generation steps that consumers must repeat, and the checks you ran. Include a regression test for a fix. Keep unrelated formatting, local reports and generated output out of the patch.
