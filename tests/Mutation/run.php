<?php
declare(strict_types=1);

// Keep the same coverage scope locally and in CI. Composer runs this script from the checkout root.
$phpdbg = PHP_BINDIR . DIRECTORY_SEPARATOR . 'phpdbg' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
$infection = !extension_loaded('pcov') && !extension_loaded('xdebug') && is_executable($phpdbg)
    ? [$phpdbg, '-d', 'opcache.enable_cli=0', '-qrr', __DIR__ . '/phpdbg.php']
    : [PHP_BINARY, 'vendor/bin/infection'];

$command = [
    ...$infection,
    '--configuration=infection.json5.dist',
    '--no-interaction',
    '--with-uncovered',
    '--only-covering-test-cases',
    '--test-framework-extra-args=--testsuite=unit',
    '--min-msi=100',
    'src/Mapper/IdentityKey.php',
    'src/Codegen/Parser/TestExpressionParser.php',
    'src/Codegen/Parser/BindExpressionParser.php',
    'src/Codegen/Parser/ExpressionLexer.php',
    'src/Codegen/Parser/XmlLoader.php',
    'src/Util/LocalPath.php',
    ...array_slice($argv, 1),
];

$summary = 'var/infection/summary.json';
if (is_file($summary) && !unlink($summary)) {
    throw new RuntimeException("Cannot replace {$summary}");
}
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);
if (!is_resource($process)) {
    throw new RuntimeException('Cannot start Infection');
}
$status = proc_close($process);
if ($status !== 0) {
    exit($status);
}

// Infection counts fatal errors towards MSI. Require an actual test failure for every mutant.
if (!is_file($summary)) {
    throw new RuntimeException("Infection did not write {$summary}");
}
$stats = json_decode(file_get_contents($summary), true, flags: JSON_THROW_ON_ERROR)['stats'];
if ($stats['totalMutantsCount'] < 1 || $stats['killedCount'] !== $stats['totalMutantsCount']) {
    fwrite(STDERR, "Every focused mutation must be detected by the tests. Check {$summary}.\n");
    exit(1);
}
