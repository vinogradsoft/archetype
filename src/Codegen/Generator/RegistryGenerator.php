<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\MapperCachePlan;
use Archetype\Codegen\Generator\Renderer\CacheDependencies;
use Archetype\Database\ClientRegistryInterface;

final class RegistryGenerator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes
    ) {}

    public function render(
        string $registryClass,
        string $dataAccessClass,
        string $objectConstructorClass,
        string $mapperClass,
        MapperCachePlan $cache,
    ): string {
        $namespace = $this->context->namespaceOf($registryClass);
        $class = $this->context->classNameOf($registryClass);
        $dataAccessShort = $this->context->classNameOf($dataAccessClass);
        $objectConstructorShort = $this->context->classNameOf($objectConstructorClass);
        $mapperShort = $this->context->classNameOf($mapperClass);

        $cacheParameters = CacheDependencies::parameters($cache->enabled(), promote: false);
        $dataAccessArgs = CacheDependencies::arguments($cache->needsQueryCache());
        $mapperArgs = CacheDependencies::arguments($cache->needsMapperCache());
        $body = <<<PHP
    public static function create(
        ClientRegistryInterface \$clientRegistry{$cacheParameters},
    ): {$mapperShort}
    {
        \$dataAccess = new {$dataAccessShort}(\$clientRegistry{$dataAccessArgs});
        \$objectConstructor = new {$objectConstructorShort}();
        return new {$mapperShort}(\$dataAccess, \$objectConstructor{$mapperArgs});
    }
PHP;
        return $this->classes->render($namespace, $class, $body, imports: [ClientRegistryInterface::class]);
    }
}
