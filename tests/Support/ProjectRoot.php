<?php
declare(strict_types=1);

namespace Test\Support;

/** Empty paths return the checkout root. Relative paths retain their trailing separator. */
final class ProjectRoot
{
    public static function path(string $relative = ''): string
    {
        $root = dirname(__DIR__, 2);
        return $relative === '' ? $root : $root . DIRECTORY_SEPARATOR . $relative;
    }
}
