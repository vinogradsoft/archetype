<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;

final class RepositoryGenerator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly TemplateRenderer $templates
    ) {}

    public function render(MapperIr $mapper, string $repositoryClass, string $mapperClass): string
    {
        $interface = $mapper->getInterface();
        if ($interface === null) {
            throw new \RuntimeException('Repository generation requires interface');
        }

        $ref = new \ReflectionClass($interface);
        if (!$ref->isInterface()) {
            throw new \RuntimeException("Not an interface: {$interface}");
        }

        $namespace = $this->context->namespaceOf($repositoryClass);
        $class = $this->context->classNameOf($repositoryClass);
        $mapperShort = $this->context->classNameOf($mapperClass);
        $interfaceFqcn = '\\' . ltrim($interface, '\\');

        $methods = [];
        foreach ($ref->getMethods() as $method) {
            $statement = $mapper->getStatement($method->getName());
            if ($statement === null) {
                throw new \RuntimeException("Interface method has no statement: {$method->getName()}");
            }
            $methods[] = $this->renderRepositoryMethod($method, $mapperShort);
        }
        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($methods as $method) {
            $bodyWriter->addBlock($method, $hasBody ? 2 : 0);
            $hasBody = true;
        }
        $body = $bodyWriter->toString();

        return $this->templates->render('repository.php.tpl', [
            'namespace' => $namespace,
            'class' => $class,
            'interfaceFqcn' => $interfaceFqcn,
            'mapperShort' => $mapperShort,
            'body' => $body,
        ]);
    }

    private function renderRepositoryMethod(\ReflectionMethod $method, string $mapperShort): string
    {
        $methodName = $method->getName();
        $params = [];
        $args = [];
        foreach ($method->getParameters() as $param) {
            $params[] = $this->context->renderReflectionParam($param);
            $args[] = $param->isVariadic() ? '...' . '$' . $param->getName() : '$' . $param->getName();
        }
        $signature = implode(', ', $params);
        $returnDecl = $this->context->renderReflectionReturnDecl($method);

        if ($this->context->isVoidReturn($method)) {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$this->mapper->{$methodName}({$this->context->renderArgsListFromStrings($args)});
        return;
    }
PHP;
        }

        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        return \$this->mapper->{$methodName}({$this->context->renderArgsListFromStrings($args)});
    }
PHP;
    }
}
