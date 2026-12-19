<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\AggregateOrderGenerator;
use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Codegen\Output\OutputException;
use Archetype\Mapping\Mapper;

final class CodegenTool
{
    private string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    public function execute(CodegenOptions $options): CodegenResult
    {
        if ($options->interface !== null && $options->interface === '') {
            $this->fail('interface must not be empty');
        }
        if ($options->profile !== null && $options->profile === '') {
            $this->fail('profile must not be empty');
        }
        if ($options->fetchProfile !== null && $options->fetchProfile === '') {
            $this->fail('fetchProfile must not be empty');
        }
        $autoloadPolicy = $this->normalizeAutoloadPolicy($options->autoloadPolicy);

        if ($options->managed && trim((string)$options->outDir) === '') {
            $this->fail('--managed requires an explicit --out directory', ToolException::EXIT_INVALID_INPUT);
        }
        $outDir = $options->outDir !== null && $options->outDir !== ''
            ? $options->outDir
            : $this->repoRoot . DIRECTORY_SEPARATOR . 'src';

        $this->requireAutoload($options->autoloadPath, $autoloadPolicy);

        $compiled = $this->parseMappers($options);
        $mappers = [];
        $context = new GeneratorContext();
        $generator = new StubGenerator($context);
        $output = new GeneratedFiles();
        foreach ($compiled as $source => $mapping) {
            $output->add($source, $generator->generate($mapping));
            $mappers[$source] = $mapping->mapper;
        }
        $orderMap = (new AggregateOrderGenerator())->generate($mappers);
        if ($orderMap !== []) {
            $namespaces = array_map(static fn($m) => $m->getNamespace(), array_values($mappers));
            $rootNs = $this->commonNamespacePrefix($namespaces);
            $aggregateNamespace = $rootNs !== '' ? $rootNs . '\\Generated' : 'Generated';
            $aggregateClass = $aggregateNamespace . '\\AggregateOrder';
            $output->add('aggregate order', [
                $context->psr0Path($aggregateClass) => $this->renderAggregateOrder(
                    $context->namespaceOf($aggregateClass),
                    $context->classNameOf($aggregateClass),
                    $orderMap
                ),
            ]);
        }

        $output->checkMappedTypes($context, $mappers);
        try {
            $plan = GenerationPublisher::publish(
                $output,
                $outDir,
                $options->dryRun,
                $options->managed ? $options->inputPaths : null
            );
        } catch (OutputException $error) {
            $this->fail($error->getMessage(), $error->io ? ToolException::EXIT_IO : ToolException::EXIT_INVALID_INPUT);
        }
        $allWritten = $plan->paths;
        $listedPaths = [];
        if ($options->list) {
            $listedPaths = $allWritten;
            sort($listedPaths, SORT_STRING);
        }

        return new CodegenResult(
            count($allWritten),
            $outDir,
            $options->dryRun,
            $allWritten,
            $listedPaths,
            $plan->changes
        );
    }

    /** @return array<string, CompiledMapping> Mappers keyed by source for generation diagnostics. */
    private function parseMappers(CodegenOptions $options): array
    {
        $dialect = MappingInput::dialect($options->dialect);
        $input = new MappingInput($options->inputPaths, ToolException::EXIT_GENERIC, includePhp: true);
        [$interfaces, $hybridFiles] = $this->collectPhpInterfaces($input);
        if (!$input->hasXml() && $interfaces === []) {
            $this->fail('No XML files or PHP mapper interfaces found');
        }

        $compiler = new MappingCompiler();
        $seenNamespaces = [];
        $mappers = [];
        if ($input->hasXml()) {
            $merged = $input->merge();
            // Keep hybrid interfaces first, followed by the remaining XML in mapper-key order.
            $bindings = [];
            foreach ($hybridFiles as $fqcn => $file) {
                $key = $merged->mapperKeyByFile[$file];
                if (isset($bindings[$key])) {
                    $this->fail("Namespace '{$key}' already processed from hybrid:{$bindings[$key]}, conflict with hybrid interface {$fqcn}");
                }
                $bindings[$key] = $fqcn;
            }
            foreach ($merged->mergedXml as $key => $_) {
                $bindings[$key] ??= null;
            }

            foreach ($bindings as $key => $hybrid) {
                try {
                    $mapping = $compiler->compileXml(
                        $merged->mergedXml[$key],
                        $hybrid ?? $options->interface,
                        $options->profile,
                        $options->fetchProfile,
                        $hybrid !== null ? $interfaces[$hybrid] : null,
                        $dialect,
                    );
                } catch (\RuntimeException $error) {
                    $this->fail(MappingInput::parseError($merged, $key, $error));
                }
                $source = $hybrid !== null ? 'hybrid:' . $hybrid : $merged->sourceOf($key) . ' (' . $key . ')';
                $seenNamespaces[$mapping->mapper->getNamespace()] = $source;
                $mappers[$source] = $mapping;
            }
        }

        foreach ($interfaces as $fqcn => $attribute) {
            if ($attribute->xml !== null) {
                continue;
            }
            try {
                $mapping = $compiler->compileAttributes($fqcn, $dialect);
            } catch (\RuntimeException $error) {
                $this->fail($error->getMessage());
            }
            $ns = $mapping->mapper->getNamespace();
            if (isset($seenNamespaces[$ns])) {
                $this->fail("Namespace '{$ns}' already processed from {$seenNamespaces[$ns]}, conflict with attribute interface {$fqcn}");
            }
            $seenNamespaces[$ns] = 'attribute:' . $fqcn;
            $mappers['attribute:' . $fqcn] = $mapping;
        }
        return $mappers;
    }

    /** @return array{array<string, Mapper>, array<string, string>} */
    private function collectPhpInterfaces(MappingInput $input): array
    {
        $interfaces = [];
        $hybridFiles = [];
        foreach ($input->phpFiles as $phpFile => $root) {
            $fqcn = $this->extractFqcnFromFile($phpFile);
            if ($fqcn === null || !interface_exists($fqcn)) {
                continue;
            }
            $attributes = (new \ReflectionClass($fqcn))->getAttributes(Mapper::class);
            if ($attributes !== []) {
                $mapper = $attributes[0]->newInstance();
                $interfaces[$fqcn] = $mapper;
                if ($mapper->xml !== null) {
                    $hybridFiles[$fqcn] = $input->addHybridXml($root, $mapper->xml, $fqcn);
                }
            }
        }
        return [$interfaces, $hybridFiles];
    }

    private function extractFqcnFromFile(string $filePath): ?string
    {
        $content = file_get_contents($filePath);
        if ($content === false) {
            return null;
        }

        $namespace = null;
        $interface = null;

        if (preg_match('/^\s*namespace\s+([a-zA-Z_\\\\][a-zA-Z0-9_\\\\]*)\s*;/m', $content, $m)) {
            $namespace = $m[1];
        }

        if (preg_match('/^\s*interface\s+([a-zA-Z_][a-zA-Z0-9_]*)/m', $content, $m)) {
            $interface = $m[1];
        }

        if ($interface === null) {
            return null;
        }

        return $namespace !== null ? $namespace . '\\' . $interface : $interface;
    }

    /**
     * @param list<string> $namespaces
     */
    private function commonNamespacePrefix(array $namespaces): string
    {
        if ($namespaces === []) {
            return '';
        }
        $segments = array_map(
            static fn(string $ns): array => $ns === '' ? [] : explode('\\', trim($ns, '\\')),
            $namespaces
        );
        $prefix = array_shift($segments);
        foreach ($segments as $parts) {
            $limit = min(count($prefix), count($parts));
            $i = 0;
            while ($i < $limit && $prefix[$i] === $parts[$i]) {
                $i++;
            }
            $prefix = array_slice($prefix, 0, $i);
            if ($prefix === []) {
                break;
            }
        }
        return implode('\\', $prefix);
    }

    /**
     * @param array<string, int> $orderMap
     */
    private function renderAggregateOrder(string $namespace, string $class, array $orderMap): string
    {
        $lines = [];
        foreach ($orderMap as $type => $priority) {
            $typeLiteral = addslashes($type);
            $lines[] = "        '{$typeLiteral}' => {$priority},";
        }
        $mapBody = $lines === [] ? '' : ("\n" . implode("\n", $lines) . "\n    ");

        return <<<PHP
<?php
declare(strict_types=1);

namespace {$namespace};

use Archetype\\Mapper\\MapperRegistry;

final class {$class}
{
    public const MAP = [{$mapBody}];

    public static function apply(MapperRegistry \$registry): void
    {
        \$registry->setAggregateOrder(self::MAP);
    }
}
PHP;
    }

    private function fail(string $message, int $code = 1): never
    {
        throw new ToolException($message, $code);
    }

    private function requireAutoload(?string $autoloadPath, string $autoloadPolicy): void
    {
        $path = $autoloadPath ?: ($this->repoRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php');
        if (!is_file($path)) {
            return;
        }

        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            $this->fail('Failed to resolve autoload file: ' . $path);
        }
        if ($autoloadPolicy === 'repo' && !$this->isPathInsideRepoRoot($real)) {
            $this->fail("Autoload file escapes repository root under policy 'repo': " . $path);
        }

        require_once $real;
    }

    private function normalizeAutoloadPolicy(string $raw): string
    {
        $policy = strtolower(trim($raw));
        if ($policy === 'repo' || $policy === 'any') {
            return $policy;
        }
        $this->fail("Invalid --autoload-policy, expected repo|any (got '{$raw}')");
    }

    private function isPathInsideRepoRoot(string $path): bool
    {
        $root = realpath($this->repoRoot);
        if ($root === false || !is_dir($root)) {
            $this->fail('Repository root could not be resolved: ' . $this->repoRoot);
        }
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $prefix = $root . DIRECTORY_SEPARATOR;

        return $path === $root || str_starts_with($path, $prefix);
    }
}
