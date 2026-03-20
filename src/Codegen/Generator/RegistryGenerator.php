<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

final class RegistryGenerator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates
    ) {}

    public function render(
        string $registryClass,
        string $dataAccessClass,
        string $objectConstructorClass,
        string $mapperClass,
        bool $mapperNeedsL2 = false
    ): string {
        $namespace = $this->context->namespaceOf($registryClass);
        $class = $this->context->classNameOf($registryClass);
        $dataAccessShort = $this->context->classNameOf($dataAccessClass);
        $objectConstructorShort = $this->context->classNameOf($objectConstructorClass);
        $mapperShort = $this->context->classNameOf($mapperClass);

        return $this->templates->render('registry.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'dataAccessShort' => $dataAccessShort,
            'objectConstructorShort' => $objectConstructorShort,
            'mapperShort' => $mapperShort,
            'mapperCtorArgPass' => $mapperNeedsL2 ? ', $l2CacheFactory, $l2CacheLogger' : '',
        ]);
    }
}
