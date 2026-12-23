# Contributing to Archetype

For a bug report, include the PHP version, the database driver, a small mapper, the interface and the difference between the expected and actual result. Use synthetic data. Please report security issues [privately](SECURITY.md).

## Set up a checkout

For an external contribution, fork `vinogradsoft/archetype` and create a branch from the latest upstream `develop`.

Use PHP 8.4 or later with DOM, cURL, PDO, PDO SQLite and the extensions required by PHPUnit. Install Composer 2.2 or later. Enable `ext-memcached` in the PHP CLI for static analysis. Neither PHPStan profile needs a running cache server.

```sh
composer install
composer validate --strict
composer test
```

The default suite runs unit, integration and SQL contract tests. SQLite tests create their own data. Integration tests for optional cache backends can be skipped when their services or extensions are unavailable. No application checkout or database dump is required.

Archetype is in active development. With scripts enabled, Composer prints a warning after installing or updating this checkout. Applications that depend on the library do not run these root scripts. Use synthetic data while evaluating changes.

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
composer analyse-strict
composer test
composer test-architecture -- --fail-on-skipped
composer test-security -- --fail-on-skipped
php bin/archetype diagnostics --in tests/fixtures/xml/e2e --strict --no-sql
```

The architecture and security groups also run in the default suite. The SQL contract suite checks generated statements and query counts. Run it separately with `composer test -- --testsuite sql-contract --fail-on-skipped`.

The architecture tests resolve references to PHP types in `src/` and representative generated mappers. Keep the intermediate representation independent of other project layers. Resolve references in `Codegen\Linking`. Validators and planners read the sealed mapping independently. Planners supply data to renderers. When changing these boundaries, compare direct compilation with [partial validation followed by composition](docs/en/mapping.md#check-and-extend-a-partial-mapping). Runtime classes and generated PHP must work without the compiler. A cycle within `Archetype` reports the type chain and the first source location for each edge. The check ignores comments, string literals, dynamic names and unused imports.

Keep `Archetype\Sql` independent of all other project namespaces. Both `Database` and `Query` use this layer directly and must work without `Codegen`. Put quoting and token rules in `Sql`, mapper directive checks in `Codegen\Dialect`, and server capability detection in `Database`. `Query\QueryInterpolation` reads nested queries and merges their bindings.

## Static analysis and mutation testing

`composer analyse` checks `src/` at PHPStan level 6 with selected [strict rules](https://github.com/phpstan/phpstan-strict-rules) and [disallowed calls](https://github.com/spaze/phpstan-disallowed-calls). The rules in [phpstan.neon.dist](phpstan.neon.dist) keep file access and XML parsing in reviewed methods. Check paths collected under a root with `LocalPath::contains()` after resolving both names. Use `LocalPath::read()` for ordinary local files. Read mapper XML through `MapperXmlFile` so identity checks, hashing and bounded reads use the opened file. Parse the checked bytes through `XmlLoader`.

Run `composer analyse-strict` to check all of `src/` at level 7 with every strict rule enabled. CI requires both profiles to pass on PHP 8.4. For a focused check, use `composer analyse-strict -- src/Util/LocalPath.php`. Review each finding against the contract. A short ternary can discard a client named `"0"`.

Both profiles [read the installed Memcached API](tests/Support/phpstan-memcached.php) through reflection and cache the generated declarations in `var/phpstan/`. PHPStan's bundled function map accepts only `float` for a CAS token. The [extension signature](https://github.com/php-memcached-dev/php-memcached/blob/v3.3.0/php_memcached.stub.php) also accepts integers and strings. Preserve the token returned by `GET_EXTENDED`. Once PHPStan models this signature, remove the configuration include and check both profiles without the extension.

Run the same [Infection](https://infection.github.io/guide/usage.html) check as CI, or select files for a separate investigation. Enable PCOV or Xdebug in the PHP CLI and its child processes. With Xdebug, export `XDEBUG_MODE=coverage` first. If neither extension is loaded, `test-mutations` also works with `phpdbg` installed next to PHP. The [phpdbg launcher](tests/Mutation/phpdbg.php) disables CLI OPcache for Infection and its PHPUnit subprocesses to avoid a shutdown failure observed on PHP 8.6.0.

```sh
composer test-mutations
composer mutations -- src/Tool/SeedTool.php --with-uncovered --only-covering-test-cases --show-mutations
```

CI uses PHP 8.4 with PCOV. It runs unit tests against changes to identity keys, expression parsing, XML loading and local paths. The [focused check](tests/Mutation/run.php) requires tests to detect every mutation in these six files. A timeout, fatal error or empty report fails the run, even if the score reaches 100%. The second command uses the default PHPUnit suites and has no minimum score. Use PCOV or Xdebug for that command. Always pass paths to `composer mutations` unless you intend to mutate all of `src/`.

Read `var/infection/infection.log` and `var/infection/summary.json` after each run. Check escaped, uncovered, timed-out and error counts separately. A surviving change may be equivalent. For a real behavior difference, add a small test that asserts the observable result. Use a disposable checkout and test services whenever a test writes files or accesses a database.

For an optional complexity review, install [PHPMD 3](https://phpmd.org/rules/codesize.html) in a separate tools directory. Run this from the checkout root to compare branches with identical rules.

```sh
tools_dir=$(mktemp -d)
composer --working-dir="$tools_dir" require --no-plugins --no-scripts 'phpmd/phpmd:^3.0'
"$tools_dir/vendor/bin/phpmd" analyze src --ruleset=codesize --ruleset=design --ruleset=unusedcode --threads=2
```

PHPMD exits with status 2 when it reports findings. Review the most complex methods against behavioral tests. Check call sites before removing a method flagged as unused.

## Test database behavior

Use **dedicated disposable databases**. These tests create, modify and remove tables. Install PDO PostgreSQL and PDO MySQL. Create one empty PostgreSQL database and one empty MySQL or MariaDB database and grant the test users access to them.

Run the [seed tests](tests/Seed) first on fresh databases. They exercise `seed --truncate` on the same tables in both connections and refuse to clear a non-empty schema. Use only `ARCHETYPE_TEST_*` connection settings. The PostgreSQL tests create temporary test schemas and install and remove `hstore` in the disposable database. Have the extension available but not already installed.

Copy [.env.example](.env.example) to a private file and edit the values for your test servers. Export them to the process running PHPUnit. With a trusted, shell-compatible `.env` at the repository root, run

```sh
(
  set -e
  set -a
  . ./.env
  set +a
  composer test -- tests/Seed --fail-on-skipped
  composer test-e2e -- --fail-on-skipped
)
```

To trace statements from the server test registry, set `ARCHETYPE_TEST_SQL_LOG=1`. Add `ARCHETYPE_TEST_SQL_FORMAT=json` for one JSON record per line on standard error. The trace includes bound values and elapsed time in milliseconds. Leave tracing off when sharing logs.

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

[CodeRabbit](.coderabbit.config.ts) automatically reviews pull requests targeting `develop` when they are ready for review. It skips the combined pull request from `develop` to `main`. CI runs on both.

Describe the behavior change, any mapping or generation steps that consumers must repeat, and the checks you ran. Include a regression test for a fix. Keep unrelated formatting, local reports and generated output out of the patch.
