<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Mapping\Mapper;

/** @internal Mapping discovery and compilation for offline tools. */
final readonly class MappingLoader
{
    public function __construct(private string $repoRoot) {}

    public function open(MappingOptions $options, bool $includePhp = false): MappingInput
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
        $this->requireAutoload($options->autoloadPath, $autoloadPolicy);
        return new MappingInput($options->inputPaths, ToolException::EXIT_GENERIC, $includePhp);
    }

    public function load(MappingOptions $options, bool $requireCompleteInputs = false): LoadedMappings
    {
        $dialect = MappingInput::dialect($options->dialect);
        $input = $this->open($options, includePhp: true);
        [$interfaces, $hybridFiles] = $this->collectPhpInterfaces($input, $requireCompleteInputs);
        if (!$input->hasXml() && $interfaces === []) {
            $this->fail('No XML files or PHP mapper interfaces found');
        }

        $compiler = new MappingCompiler();
        $seenNamespaces = [];
        $mappers = $xmlKeys = [];
        $merged = null;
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
                $xmlKeys[$mapping->mapper->getNamespace()] = (string)$key;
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
        return new LoadedMappings($mappers, $merged, $xmlKeys);
    }

    /** @return array{array<string, Mapper>, array<string, string>} */
    private function collectPhpInterfaces(MappingInput $input, bool $requireCompleteInputs): array
    {
        $interfaces = [];
        $hybridFiles = [];
        foreach ($input->phpFiles as $phpFile => $root) {
            foreach (MapperInterfaceScanner::candidates($phpFile, $requireCompleteInputs) as $fqcn) {
                if (!interface_exists($fqcn)) {
                    if ($requireCompleteInputs) {
                        $this->fail("Cannot autoload attributed interface {$fqcn} in {$phpFile}", ToolException::EXIT_INVALID_INPUT);
                    }
                    continue;
                }
                try {
                    $mapper = AttributeParser::mapperAttribute($fqcn);
                } catch (MappingException $error) {
                    $this->fail($error->getMessage());
                }
                if ($mapper === null) {
                    continue;
                }
                $interfaces[$fqcn] = $mapper;
                if ($mapper->xml !== null) {
                    $hybridFiles[$fqcn] = $input->addHybridXml($root, $mapper->xml, $fqcn);
                }
            }
        }
        return [$interfaces, $hybridFiles];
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
