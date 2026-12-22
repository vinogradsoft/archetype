<?php
declare(strict_types=1);

namespace Test\Support;

use PhpParser\Error;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/** Inspect a generated class without loading it or reformatting its PHP. */
final class GeneratedClassSource
{
    private ?Class_ $declaration = null;

    public function __construct(
        private readonly string $source,
        private readonly string $class,
    ) {}

    public function hasMethod(string $name): bool
    {
        return $this->findMethod($name) !== null;
    }

    public function publicMethod(string $name): string
    {
        return $this->method($name, 'public');
    }

    public function privateMethod(string $name): string
    {
        return $this->method($name, 'private');
    }

    /** @param 'public'|'private' $visibility */
    private function method(string $name, string $visibility): string
    {
        $method = $this->findMethod($name);
        if ($method === null) {
            throw new \RuntimeException("Missing method {$this->class}::{$name}()");
        }
        if ($visibility === 'public' ? !$method->isPublic() : !$method->isPrivate()) {
            throw new \RuntimeException("Expected {$visibility} method {$this->class}::{$name}()");
        }
        $start = $method->getStartFilePos();
        return substr($this->source, $start, $method->getEndFilePos() - $start + 1);
    }

    private function findMethod(string $name): ?ClassMethod
    {
        $target = "{$this->class}::{$name}()";
        $this->declaration ??= $this->findClass($target);
        $methods = array_values(array_filter(
            $this->declaration->getMethods(),
            static fn(ClassMethod $method): bool => $method->name->toString() === $name,
        ));
        if (count($methods) > 1) {
            throw new \RuntimeException("Expected one declaration of {$target}, found " . count($methods));
        }
        return $methods[0] ?? null;
    }

    private function findClass(string $target): Class_
    {
        try {
            $parser = (new ParserFactory())->createForNewestSupportedVersion();
            $nodes = (new NodeTraverser(new NameResolver()))->traverse($parser->parse($this->source) ?? []);
        } catch (Error $error) {
            throw new \RuntimeException("Cannot parse {$target}: {$error->getMessage()}", previous: $error);
        }

        $class = ltrim($this->class, '\\');
        $classes = array_values(array_filter(
            (new NodeFinder())->findInstanceOf($nodes, Class_::class),
            static fn(Class_ $node): bool => $node->namespacedName?->toString() === $class,
        ));
        if (count($classes) !== 1) {
            throw new \RuntimeException("Expected one class for {$target}, found " . count($classes));
        }
        return $classes[0];
    }
}
