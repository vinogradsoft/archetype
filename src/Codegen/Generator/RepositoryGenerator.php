<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;

final class RepositoryGenerator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes
    ) {}

    public function render(MapperIr $mapper, string $repositoryClass, string $mapperClass): string
    {
        $interface = $mapper->getInterface();
        if ($interface === null) {
            throw new \RuntimeException('Repository generation requires interface');
        }

        $namespace = GeneratedNames::namespaceOf($repositoryClass);
        $class = GeneratedNames::shortClass($repositoryClass);
        $mapperShort = GeneratedNames::shortClass($mapperClass);
        $interfaceFqcn = '\\' . ltrim($interface->name, '\\');

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($mapper->repositoryStatements() as $statement) {
            $bodyWriter->addBlock($this->renderRepositoryMethod($statement), $hasBody ? 2 : 0);
            $hasBody = true;
        }
        $body = $bodyWriter->toString();

        $body = <<<PHP
    public function __construct(
        private readonly {$mapperShort} \$mapper
    ) {}

{$body}
PHP;
        return $this->classes->render($namespace, $class, $body, interfaces: [$interfaceFqcn]);
    }

    private function renderRepositoryMethod(StatementIr $statement): string
    {
        $methodName = $statement->getId();
        $parameters = $this->context->parameters[$methodName];
        $signature = $parameters->declaration;
        $args = $parameters->arguments;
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
