<?php
declare(strict_types=1);

namespace Test\Support;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/** Resolved PHP type references, including aliases, traits, attributes and type declarations. */
final class PhpTypeGraph extends NodeVisitorAbstract
{
    private readonly Parser $parser;
    private string $file;
    /** @var list<string> */
    private array $owners = [];
    /** @var array<string,array<string,string>> Declaring type => referenced type => first location. */
    private array $edges = [];
    /** @var array<string,array<string,string>> Class => literal static method => first location. */
    private array $calls = [];
    /** @var array<string,array<string,string>> Caller => literal instance method => first location. */
    private array $methods = [];

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
    }

    /** Add a project-relative directory recursively and return the number of PHP files read. */
    public function addDirectory(string $directory): int
    {
        $root = dirname(__DIR__, 2) . '/';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . $directory, \FilesystemIterator::SKIP_DOTS)
        );
        $count = 0;
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $path = $file->getPathname();
                $this->add(substr($path, strlen($root)), file_get_contents($path));
                ++$count;
            }
        }
        return $count;
    }

    public function add(string $file, string $source): void
    {
        $this->file = $file;
        $this->owners = [''];
        (new NodeTraverser(new NameResolver(), $this))->traverse($this->parser->parse($source) ?? []);
    }

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\Stmt\ClassLike && $node->namespacedName !== null) {
            $owner = $node->namespacedName->toString();
            $this->owners[] = $owner;
            $this->edges[$owner] ??= [];
        } elseif (($node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\ConstFetch)
            && $node->name instanceof Node\Name
        ) {
            $node->name->setAttribute('nonType', true);
        } elseif ($node instanceof Node\Name\FullyQualified && !$node->getAttribute('nonType', false)) {
            $owner = $this->owners[array_key_last($this->owners)];
            $target = $node->toString();
            if (strcasecmp($owner, $target) !== 0) {
                $this->edges[$owner][$target] ??= $this->file . ':' . $node->getStartLine();
            }
        }
        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node instanceof Node\Stmt\ClassLike && $node->namespacedName !== null) {
            array_pop($this->owners);
        } elseif ($node instanceof Node\Expr\StaticCall && $node->class instanceof Node\Name\FullyQualified
            && $node->name instanceof Node\Identifier
        ) {
            $this->calls[$node->class->toString()][$node->name->toString()] ??= $this->file . ':' . $node->getStartLine();
        } elseif (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
            && $node->name instanceof Node\Identifier
        ) {
            $owner = $this->owners[array_key_last($this->owners)];
            $this->methods[$owner][$node->name->toLowerString()] ??= $this->file . ':' . $node->getStartLine();
        }
        return null;
    }

    /** @return array<string,array<string,string>> */
    public function staticCalls(): array
    {
        return $this->calls;
    }

    /** @return array<string,array<string,string>> */
    public function methodCalls(): array
    {
        return $this->methods;
    }

    /** @return array<string,array<string,string>> */
    public function edges(): array
    {
        return $this->edges;
    }

    /**
     * @return list<string> Cycles entirely inside the given namespace, with one location per edge.
     */
    public function cycles(string $prefix): array
    {
        $names = [];
        foreach (array_keys($this->edges) as $type) {
            if (str_starts_with(strtolower($type), strtolower($prefix))) {
                $names[strtolower($type)] = $type;
            }
        }
        ksort($names);
        $active = $done = $path = $cycles = [];
        $visit = function (string $type) use (&$visit, &$active, &$done, &$path, &$cycles, $names): void {
            $active[$type] = count($path);
            foreach ($this->edges[$type] as $target => $location) {
                $next = $names[strtolower($target)] ?? null;
                if ($next === null || isset($done[$next])) {
                    continue;
                }
                $path[] = "{$type} ({$location})";
                if (isset($active[$next])) {
                    $cycles[] = implode(' -> ', [...array_slice($path, $active[$next]), $next]);
                } else {
                    $visit($next);
                }
                array_pop($path);
            }
            unset($active[$type]);
            $done[$type] = true;
        };
        foreach ($names as $type) {
            if (!isset($done[$type])) {
                $visit($type);
            }
        }
        return $cycles;
    }
}
