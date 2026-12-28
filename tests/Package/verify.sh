#!/usr/bin/env bash
# Run from the repository root. Pass a release ZIP or test the current commit.
set -euo pipefail

root=$PWD
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT

if [[ $# -eq 0 ]]; then
    git archive --format=zip --output="$work/library.zip" HEAD
else
    cp "$1" "$work/library.zip"
fi

php "$root/tests/Package/prepare.php" "$work/library.zip"
cd "$work/app"
composer install --no-dev --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts
composer validate --strict
composer check-platform-reqs --no-dev

package=vendor/vinogradsoft/archetype
diff -r "$root/src" "$package/src"
cmp "$root/bin/archetype" "$package/bin/archetype"
cmp "$root/resources/xsd/mapper-v1.xsd" "$package/resources/xsd/mapper-v1.xsd"
cmp "$root/composer.json" "$package/composer.json"
for file in LICENSE README.md CHANGELOG.md SECURITY.md; do
    cmp "$root/$file" "$package/$file"
done

unexpected=$(cd "$package" && find . -type f \
    ! -path './src/*' ! -path './bin/archetype' ! -path './resources/xsd/mapper-v1.xsd' \
    ! -path './composer.json' ! -path './LICENSE' ! -path './README.md' \
    ! -path './CHANGELOG.md' ! -path './SECURITY.md')
if [[ -n "$unexpected" ]]; then
    printf 'Unexpected files in the package\n%s\n' "$unexpected" >&2
    exit 1
fi

php vendor/bin/archetype diagnostics --in mappers --no-sql --strict --json
php vendor/bin/archetype diagnostics --in mappers --dialect sqlite --no-sql --strict --json > sqlite.json
php -r 'if (json_decode(file_get_contents("sqlite.json"), true, flags: JSON_THROW_ON_ERROR)["dialect"] !== "sqlite") exit(1);'
php vendor/bin/archetype explain --in mappers --statement readStation --dialect sqlite --json > statement.json
php -r '
    $plan = json_decode(file_get_contents("statement.json"), true, flags: JSON_THROW_ON_ERROR);
    if ($plan["read"]["resultMap"] !== "StationMap" || $plan["variants"]["sqlite"]["bindings"] !== [["key" => "code", "source" => "code"]]) {
        throw new RuntimeException("Unexpected readStation plan.");
    }
'
test ! -d var/generated

# The installed CLI must keep both inputs and the caller's order.
php vendor/bin/archetype xml:merge --in mappers/weather.xml --in mappers/user.xml --out var/merged --strict --json > ordered.json
php -r '
    $input = json_decode(file_get_contents("ordered.json"), true, flags: JSON_THROW_ON_ERROR)["input"];
    $paths = ["mappers/weather.xml", "mappers/user.xml"];
    if ($input["paths"] !== $paths || $input["files"] !== array_map("realpath", $paths)) {
        throw new RuntimeException("Mapping input order was lost.");
    }
'

# Reuse the export directory after removing the user mapper from the input.
php vendor/bin/archetype xml:merge --in mappers/weather.xml --out var/merged --report-out var/merged/report.json --strict
php vendor/bin/archetype codegen --in var/merged --out var/from-export
php vendor/bin/archetype codegen --in mappers/weather.xml --out var/from-source
diff -r var/from-source var/from-export

# Removal is opt-in, and a managed rebuild must equal a clean build including the manifest.
php vendor/bin/archetype codegen --in mappers --out var/managed --managed
php vendor/bin/archetype codegen --in mappers/weather.xml --out var/managed --managed --dry-run --list > preview.txt
grep -Fxq 'remove var/managed/App/Generated/AggregateOrder.php' preview.txt
grep -Fxq 'create var/managed/App/Weather/Generated/AggregateOrder.php' preview.txt
php vendor/bin/archetype codegen --in mappers/weather.xml --out var/managed --managed
php vendor/bin/archetype codegen --in mappers/weather.xml --out var/clean --managed
diff -r var/clean var/managed

# A change in PHP formatting must preserve attributed classes in a mixed build.
php vendor/bin/archetype codegen --in mappers --in src/Stats --out var/mixed --managed
php -r '
    $file = "src/Stats/Readings.php";
    $source = str_replace("]\ninterface ", "] interface ", file_get_contents($file), $changes);
    if ($changes !== 1) exit(1);
    file_put_contents($file, $source);
'
php vendor/bin/archetype codegen --in mappers --in src/Stats --out var/mixed --managed --dry-run --list > mixed.txt
grep -q '^keep var/mixed/App/Stats/StatsMapper.php' mixed.txt
if grep -Eq '^(remove|update|create) ' mixed.txt; then exit 1; fi
php vendor/bin/archetype explain --in mappers --in src/Stats --statement temperature --json > mixed.json
php -r 'if (json_decode(file_get_contents("mixed.json"), true, flags: JSON_THROW_ON_ERROR)["source"]["type"] !== "attribute") exit(1);'

php vendor/bin/archetype codegen --in mappers --out var/generated --dialect sqlite
printf '12\n15\n' > expected.txt
php run.php > actual.txt
diff -u expected.txt actual.txt
php -r '
    require "run.php";
    $updates = 0;
    $db->setLogger(static function (string $kind) use (&$updates): void {
        if ($kind === "update") {
            ++$updates;
        }
    });
    $station = $weather->readStation("MSK-01");
    $station->temperature = 18;
    $weather->changeTemperature($station);
    $work->flush();
    if ($updates !== 1 || $weather->readStation("MSK-01") !== $station) {
        throw new RuntimeException("The managed station should be written exactly once.");
    }
    $work->clearManagedState();
    if ($weather->readStation("MSK-01")->temperature !== 18 || class_exists(Archetype\Codegen\MappingCompiler::class, false)) {
        throw new RuntimeException("Expected the stored temperature without loading the compiler.");
    }
' > actual.txt
diff -u expected.txt actual.txt
php run-transaction.php > actual.txt
diff -u expected.txt actual.txt

for script in crud identity pending changes rollback events; do
    php "$script.php" > actual.txt
    diff -u "expected-$script.txt" actual.txt
done

for language in en ru; do
    php -r '
        require $argv[1];
        if (!$phpByPath || $preview->paths !== $written || count($written) !== count($phpByPath)) {
            throw new RuntimeException("Programmatic preview and publication disagree");
        }
        foreach ($phpByPath as $relative => $php) {
            if (file_get_contents($baseDir . "/" . $relative) !== $php) {
                throw new RuntimeException("Different published PHP for " . $relative);
            }
        }
    ' "generate-$language.php"
done

php vendor/bin/archetype codegen --in posts.xml --out var/generated --dialect sqlite
printf '12\n15\n11,12\n21\n' > expected-posts.txt
for language in en ru; do
    php "run-with-posts-$language.php" > actual.txt
    diff -u expected-posts.txt actual.txt
done

php vendor/bin/archetype codegen --in src/Stats --out var/generated
printf '15\n' >> expected.txt
php run-with-stats.php > actual.txt
diff -u expected.txt actual.txt

php vendor/bin/archetype codegen --in src/Readings --out var/generated
php vendor/bin/archetype codegen --in src/Reports --out var/generated
composer dump-autoload --no-dev --classmap-authoritative --strict-psr
vendor/bin/archetype list --raw > /dev/null
php run-attributes.php > actual.txt
diff -u expected-attributes.txt actual.txt
# Reuse the tutorial connection in both migration examples.
for language in en ru; do
    php -r '
        require "provider.php";
        $catalog = $clients->get("reports");
        require "direct-{$argv[1]}.php";
        if ($clients->get("http") !== $catalog) {
            throw new RuntimeException("Direct registration lost the original connection name.");
        }

        $calls = [];
        $openClient = static function (string $name, array $params) use ($catalog, &$calls) {
            $calls[] = [$name, $params];
            return $catalog;
        };
        require "factory-{$argv[1]}.php";
        if ($calls !== []) {
            throw new RuntimeException("Registration must leave the connection unopened.");
        }
        if ($clients->get("http") !== $catalog || $calls !== [["http", ["source" => "catalog"]]]) {
            throw new RuntimeException("The factory must receive the original connection name and settings.");
        }
    ' "$language" > actual.txt
    printf '42\n' | diff -u - actual.txt
done
echo 'Distribution, SQLite guides, CRUD, managed state, transactions, PHP attributes, hybrid mappings and client providers verified.'
