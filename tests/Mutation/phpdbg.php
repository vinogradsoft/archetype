<?php
declare(strict_types=1);

// PHP 8.6.0's phpdbg can abort on shutdown with CLI OPcache enabled. The -d option
// on the parent does not reach PHPUnit. Append the override here, after phpdbg
// startup, so each child sees both the normal extension directory and our ini.
$scanDir = getenv('PHP_INI_SCAN_DIR');
$scanDir = $scanDir === false ? PHP_CONFIG_FILE_SCAN_DIR : $scanDir;
putenv('PHP_INI_SCAN_DIR=' . $scanDir . PATH_SEPARATOR . __DIR__);

require dirname(__DIR__, 2) . '/vendor/bin/infection';
