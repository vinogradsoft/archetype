<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Renderer\MapperMethodRenderer;
use Archetype\Codegen\Generator\Renderer\LazyLoaderRenderer;
use Archetype\Codegen\Generator\Renderer\RelationCodeRenderer;
use Archetype\Codegen\Generator\Renderer\IdentityMapRenderer;
use Archetype\Codegen\Generator\Renderer\WriteGraphRenderer;
use Archetype\Codegen\Ir\MapperIr;

final class MapperGenerator
{
    private RelationCodeRenderer $relationRenderer;
    private MapperMethodRenderer $methodRenderer;
    private LazyLoaderRenderer $lazyLoaderRenderer;
    private WriteGraphRenderer $writeGraphRenderer;
    private IdentityMapRenderer $identityMapRenderer;
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates
    ) {
        $this->relationRenderer = new RelationCodeRenderer($this->context);
        $this->methodRenderer = new MapperMethodRenderer($this->context, $this->relationRenderer);
        $this->lazyLoaderRenderer = new LazyLoaderRenderer($this->context);
        $this->writeGraphRenderer = new WriteGraphRenderer($this->context);
        $this->identityMapRenderer = new IdentityMapRenderer($this->context);
    }

    public function render(
        MapperIr $mapper,
        string $mapperClass,
        string $dataAccessClass,
        string $objectConstructorClass
    ): string {
        $namespace = $this->context->namespaceOf($mapperClass);
        $class = $this->context->classNameOf($mapperClass);
        $dataAccessShort = $this->context->classNameOf($dataAccessClass);
        $objectConstructorShort = $this->context->classNameOf($objectConstructorClass);

        $methods = [];
        foreach ($mapper->getStatements() as $statement) {
            $methods[] = $this->methodRenderer->render($statement, $mapper);
        }
        $lazyMethods = $this->lazyLoaderRenderer->render($mapper, $mapperClass);
        foreach ($lazyMethods as $method) {
            $methods[] = $method;
        }
        $identityMethods = $this->identityMapRenderer->render($mapper);
        foreach ($identityMethods as $method) {
            $methods[] = $method;
        }
        $identityInterfaceMethods = $this->identityMapRenderer->renderInterfaceMethods($mapper);
        foreach ($identityInterfaceMethods as $method) {
            $methods[] = $method;
        }
        $writeMethods = $this->writeGraphRenderer->render($mapper);
        foreach ($writeMethods as $method) {
            $methods[] = $method;
        }
        $interfaceMethods = $this->writeGraphRenderer->renderInterfaceMethods($mapper);
        foreach ($interfaceMethods as $method) {
            $methods[] = $method;
        }

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }

        $interfaces = ['\\Archetype\\Mapper\\IdentityMapAware', '\\Archetype\\Mapper\\SnapshotAware'];
        if ($this->identityMapRenderer->shouldImplementInterface($mapper)) {
            $interfaces[] = '\\Archetype\\Mapper\\AttachMergeMapper';
        }
        if ($this->writeGraphRenderer->shouldImplementInterface($mapper)) {
            $interfaces[] = '\\Archetype\\Mapper\\WriteGraphMapper';
        }
        $implements = ' implements ' . implode(', ', $interfaces);

        return $this->templates->render('mapper.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'implements' => $implements,
            'dataAccessShort' => $dataAccessShort,
            'objectConstructorShort' => $objectConstructorShort,
            'body' => $bodyWriter->toString(),
        ]);
    }
}
