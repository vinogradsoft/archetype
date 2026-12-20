<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Planning\CompiledStatement;

final class RepositoryGenerator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly PhpClassWriter $classes
    ) {}

    public function render(string $repositoryClass, string $mapperClass): string
    {
        $mapping = $this->context->mapping;
        $interface = $mapping->mapper->getInterface();
        if ($interface === null) {
            throw new \RuntimeException('Repository generation requires interface');
        }

        $namespace = GeneratedNames::namespaceOf($repositoryClass);
        $class = GeneratedNames::shortClass($repositoryClass);
        $mapperShort = GeneratedNames::shortClass($mapperClass);
        $interfaceFqcn = '\\' . ltrim($interface->name, '\\');

        $bodyWriter = new CodeWriter();
        $hasBody = false;
        foreach ($interface->methods as $id => $_) {
            $statement = $mapping->statement($id);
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

    private function renderRepositoryMethod(CompiledStatement $statement): string
    {
        $methodName = $statement->id;
        $parameters = $this->context->parameters($statement);
        $signature = $parameters->declaration;
        $args = $parameters->arguments;
        $returnDecl = $statement->returnType === null ? '' : $this->context->renderReturnDecl($statement);

        if ($statement->returnType === 'void') {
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
