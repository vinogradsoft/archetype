<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

/** @internal Extra arguments of the generated registry and the constructors it calls. */
final class CacheDependencies
{
    public static function parameters(bool $enabled, bool $promote): string
    {
        if (!$enabled) {
            return '';
        }
        $prefix = $promote ? 'private readonly ' : '';
        return <<<PHP
,
        {$prefix}?\\Archetype\\Cache\\L2CacheFactory \$l2CacheFactory = null,
        {$prefix}?\\Archetype\\Cache\\L2CacheLogger \$l2CacheLogger = null
PHP;
    }

    public static function arguments(bool $enabled): string
    {
        return $enabled ? ', $l2CacheFactory, $l2CacheLogger' : '';
    }
}
