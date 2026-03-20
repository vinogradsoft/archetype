#!/usr/bin/env php
<?php
declare(strict_types=1);

main();

function main(): void
{
    $php = PHP_BINARY;
    $phpOpts = trim((string)getenv('BENCH_PHP_OPTS'));
    if ($phpOpts === '') {
        $phpOpts = '-d xdebug.mode=off';
    }

    foreach ([
        'Archetype L2' => __DIR__ . '/bench-l2.php',
        'Doctrine L2' => __DIR__ . '/bench-l2-doctrine.php',
    ] as $label => $script) {
        echo "\n=== {$label} ===\n";
        echo str_repeat('-', 72) . "\n";
        $command = trim(escapeshellarg($php) . ' ' . $phpOpts . ' ' . escapeshellarg($script));
        passthru($command, $exitCode);
        if ($exitCode !== 0) {
            exit($exitCode);
        }
    }

    echo "\nNote: Cycle ORM is intentionally excluded from this compare run because the installed version in archetype-examples does not expose a comparable entity/query second-level cache surface.\n";
}
