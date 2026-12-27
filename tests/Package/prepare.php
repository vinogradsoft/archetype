<?php
declare(strict_types=1);

// Only write explicitly named tutorial files in a new consumer application.
$root = dirname(__DIR__, 2);
$archive = realpath($argv[1] ?? '');
if (!$archive || !is_file($archive)) {
    throw new InvalidArgumentException('Pass the library ZIP via verify.sh');
}
$appDir = dirname($archive) . '/app';
if (file_exists($appDir) || !mkdir($appDir, 0700) || !chdir($appDir)) {
    throw new RuntimeException("Expected a new directory at $appDir");
}

/** @return list<string> */
function codeBlocks(string $guide, string $language, ?string $file = null): array
{
    $heading = $file === null ? '' : '^#{3,4} `' . preg_quote($file, '~') . '`\n\n';
    $pattern = '~' . $heading . '^```' . $language . '\n(.*?)^```$~ms';
    if (!preg_match_all($pattern, file_get_contents($guide), $matches)) {
        throw new RuntimeException("Missing $language example $file in $guide");
    }
    return $matches[1];
}

function phpSnippet(string $guide, string $marker): string
{
    $blocks = array_filter(codeBlocks($guide, 'php'), static fn(string $php): bool => str_contains($php, $marker));
    if (count($blocks) !== 1) {
        throw new RuntimeException("Expected exactly one PHP example containing {$marker} in {$guide}");
    }
    return reset($blocks);
}

/** @param list<string> $files */
function copyExamples(string $guide, array $files): void
{
    foreach ($files as $file) {
        $source = codeBlocks($guide, pathinfo($file, PATHINFO_EXTENSION), $file)[0];
        if (is_file($file) && file_get_contents($file) !== $source) {
            throw new RuntimeException("Different versions of $file in the guides");
        }
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        file_put_contents($file, $source);
    }
}

$guides = [
    $root . '/docs/en/getting-started.md',
    $root . '/docs/ru/tutorials/getting-started.md',
];
$files = ['composer.json', 'src/Weather/Station.php', 'src/Weather/Observations.php', 'mappers/weather.xml', 'run.php'];
foreach ($guides as $guide) {
    copyExamples($guide, $files);
    if (codeBlocks($guide, 'text')[0] !== "12\n15\n") {
        throw new RuntimeException("Incorrect expected output in $guide");
    }
}

$crud = $root . '/docs/ru/tutorials/first-crud.md';
copyExamples($crud, ['src/User/User.php', 'src/User/Repository.php', 'mappers/user.xml', 'users-db.php', 'crud.php']);
file_put_contents('expected-crud.txt', codeBlocks($crud, 'text')[0]);

foreach ([
    ['reference/identity-map.md', 'identity', 0],
    ['reference/unit-of-work.md', 'pending', 0],
    ['tutorials/using-unit-of-work.md', 'changes', 0],
    ['tutorials/using-unit-of-work.md', 'rollback', 1],
    ['reference/events-dispatcher.md', 'events', 0],
] as [$page, $script, $output]) {
    $guide = $root . '/docs/ru/' . $page;
    copyExamples($guide, [$script . '.php']);
    file_put_contents("expected-{$script}.txt", codeBlocks($guide, 'text')[$output]);
}

$attributes = $root . '/docs/ru/reference/attribute-mapping.md';
copyExamples($attributes, [
    'src/Readings/Repository.php',
    'src/Reports/Repository.php',
    'src/Reports/stations.xml',
    'run-attributes.php',
]);
file_put_contents('expected-attributes.txt', codeBlocks($attributes, 'text')[0]);

$run = file_get_contents('run.php');
$mapping = $root . '/docs/en/mapping.md';
copyExamples($mapping, ['src/Stats/Readings.php']);
file_put_contents('run-with-stats.php', $run . phpSnippet($mapping, '\App\Stats\StatsRegistry::create'));

foreach (['en' => $mapping, 'ru' => $root . '/docs/ru/reference/xml-mapping-reference.md'] as $language => $guide) {
    copyExamples($guide, ['src/Blog/User.php', 'src/Blog/Post.php', 'src/Blog/Posts.php', 'posts.xml']);
    file_put_contents("run-with-posts-{$language}.php", $run . phpSnippet($guide, '\App\Blog\BlogRegistry::create'));
}

foreach (['en' => $mapping, 'ru' => $root . '/docs/ru/reference/architecture.md'] as $language => $guide) {
    $example = phpSnippet($guide, 'GenerationPublisher::publish(');
    file_put_contents("generate-{$language}.php", "<?php\nrequire __DIR__ . '/vendor/autoload.php';\n" . $example);
}

$runtime = $root . '/docs/en/runtime.md';
foreach (['en' => $runtime, 'ru' => $root . '/docs/ru/reference/configuration.md'] as $language => $guide) {
    copyExamples($guide, ['provider.php']);
    $direct = phpSnippet($guide, "->register('http',");
    $factory = phpSnippet($guide, "->registerUsingProvider('sample_sql_adapter',");
    file_put_contents("direct-{$language}.php", "<?php\n" . $direct);
    file_put_contents("factory-{$language}.php", "<?php\n" . $factory);
}

$transaction = phpSnippet($runtime, '$work->transactional(static function () use ($station)');
$write = '$station->temperature = 15;' . "\n" . '$work->flush();' . "\n";
$transactional = str_replace($write, $transaction, $run, $replacements);
if ($replacements !== 1) {
    throw new RuntimeException('Cannot apply the transaction example to the tutorial');
}
file_put_contents('run-transaction.php', $transactional);

// Use the archive as the Composer dist without depending on a published release.
$package = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$package['version'] = 'dev-archive';
$package['dist'] = ['type' => 'zip', 'url' => 'file://' . $archive];
$app = json_decode(file_get_contents('composer.json'), true, flags: JSON_THROW_ON_ERROR);
$app['repositories'][] = ['type' => 'package', 'package' => $package];
$app['require'][$package['name']] = $package['version'];
file_put_contents('composer.json', json_encode($app, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
