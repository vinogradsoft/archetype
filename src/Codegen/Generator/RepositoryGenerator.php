<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;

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

        $namespace = $this->context->namespaceOf($repositoryClass);
        $class = $this->context->classNameOf($repositoryClass);
        $mapperShort = $this->context->classNameOf($mapperClass);
        $interfaceFqcn = '\\' . ltrim($interface->name, '\\');

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($interface->methods as $name => $_) {
            $statement = $mapper->getStatement($name);
            if ($statement === null) {
                throw new \RuntimeException("Interface method has no statement: {$interface->name}::{$name}()");
            }
            $bodyWriter->addBlock($this->renderRepositoryMethod($mapper, $statement), $hasBody ? 2 : 0);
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

    private function renderRepositoryMethod(MapperIr $mapper, StatementIr $statement): string
    {
        $methodName = $statement->getId();
        [$signature, $args] = $this->context->renderStatementParameters($mapper, $statement);
        $returnDecl = $statement->getReturnType() === null ? '' : $this->context->renderReturnDecl($statement);

        if ($statement->getReturnType() === 'void') {
            return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        \$this->mapper->{$methodName}({$args});
        return;
    }
PHP;
        }

        return <<<PHP
    public function {$methodName}({$signature}){$returnDecl}
    {
        return \$this->mapper->{$methodName}({$args});
    }
PHP;
    }
}
