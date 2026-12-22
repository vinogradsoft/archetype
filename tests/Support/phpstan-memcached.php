<?php
declare(strict_types=1);

use PHPStan\BetterReflection\BetterReflection;
use PHPStan\BetterReflection\SourceLocator\SourceStubber\ReflectionSourceStubber;

// PHPStan's function map still narrows the CAS token to float. Read the actual
// extension, including its constants, without loading any code in the application.
if (!extension_loaded('memcached')) {
    throw new RuntimeException('Static analysis requires ext-memcached. Enable it in the CLI PHP configuration.');
}
$reflector = new ReflectionSourceStubber((new BetterReflection())->printer());
$source = $reflector->generateClassStub(Memcached::class)->getStub();
$dir = dirname(__DIR__, 2) . '/var/phpstan';
if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
    throw new RuntimeException("Cannot create {$dir} for static analysis.");
}
// Parallel PHPStan workers must see a complete file for this exact extension build.
$path = $dir . '/memcached-' . hash('xxh128', $source) . '.stub';
if (!is_file($path)) {
    $temp = tempnam($dir, 'api-');
    if ($temp === false || file_put_contents($temp, $source) !== strlen($source) || !rename($temp, $path)) {
        throw new RuntimeException("Cannot publish {$path} for static analysis.");
    }
}

return ['parameters' => ['scanFiles' => [$path]]];
