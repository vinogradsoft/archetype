<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Renderer\CacheDependencies;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\MapperCachePlan;
use Archetype\Database\ClientRegistryInterface;
use Archetype\Mapper\SessionContext;

final class RegistryGenerator
{
    public function __construct(
        private readonly PhpClassWriter $classes
    ) {}

    public function render(
        string $registryClass,
        string $dataAccessClass,
        string $objectConstructorClass,
        string $mapperClass,
        MapperCachePlan $cache,
    ): string {
        $namespace = GeneratedNames::namespaceOf($registryClass);
        $class = GeneratedNames::shortClass($registryClass);
        $dataAccessShort = GeneratedNames::shortClass($dataAccessClass);
        $objectConstructorShort = GeneratedNames::shortClass($objectConstructorClass);
        $mapperShort = GeneratedNames::shortClass($mapperClass);

        $cacheParameters = CacheDependencies::parameters($cache->enabled(), promote: false);
        $dataAccessArgs = CacheDependencies::arguments($cache->needsQueryCache());
        $mapperArgs = CacheDependencies::arguments($cache->needsMapperCache());
        $body = <<<PHP
    public static function create(
        ClientRegistryInterface \$clientRegistry,
        SessionContext \$context{$cacheParameters},
    ): {$mapperShort}
    {
        \$dataAccess = new {$dataAccessShort}(\$clientRegistry{$dataAccessArgs});
        \$objectConstructor = new {$objectConstructorShort}();
        return new {$mapperShort}(\$dataAccess, \$objectConstructor, \$context{$mapperArgs});
    }
PHP;
        return $this->classes->render(
            $namespace, $class, $body, imports: [ClientRegistryInterface::class, SessionContext::class],
        );
    }
}
