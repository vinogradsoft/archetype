<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Generator\AggregateOrderGenerator;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Mapper;
use Archetype\XmlMerge\XmlMergeException;
use Archetype\XmlMerge\XmlMergeService;

final class CodegenTool
{
    private string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    public function execute(CodegenOptions $options): CodegenResult
    {
        if ($options->inPath === '') {
            $this->fail('inPath must not be empty');
        }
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

        $outDir = $options->outDir ?: ($this->repoRoot . DIRECTORY_SEPARATOR . 'src');

        $this->requireAutoload($options->autoloadPath, $autoloadPolicy);

        $files = $this->collectXmlFiles($options->inPath);
        $phpInterfaces = $this->collectPhpInterfaces($options->inPath);

        if ($files === [] && $phpInterfaces === []) {
            $this->fail('No XML files or PHP mapper interfaces found');
        }

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $context = new GeneratorContext();
        $aggregateGenerator = new AggregateOrderGenerator();
        $attrParser = new AttributeParser();

        $totalWritten = 0;
        $allWritten = [];
        $seen = [];
        $seenNamespaces = [];
        $interfaceOverride = $options->interface !== null;
        $mappers = [];

        // Phase 2: Process hybrid interfaces (XML + attributes on the same interface)
        $hybridXmlPaths = [];
        $hybridFqcns = [];
        if ($phpInterfaces !== []) {
            $inDir = realpath($options->inPath);
            if ($inDir === false) {
                $inDir = $options->inPath;
            }
            $inDir = rtrim($inDir, DIRECTORY_SEPARATOR);

            foreach ($phpInterfaces as $fqcn) {
                $ref = new \ReflectionClass($fqcn);
                $mapperAttrs = $ref->getAttributes(Mapper::class);
                if ($mapperAttrs === []) {
                    continue;
                }
                /** @var Mapper $mapperAttr */
                $mapperAttr = $mapperAttrs[0]->newInstance();

                if ($mapperAttr->xml === null) {
                    continue;
                }

                // Resolve XML path relative to --in directory
                $xmlPath = $inDir . DIRECTORY_SEPARATOR . $mapperAttr->xml;
                $xmlReal = realpath($xmlPath);
                if ($xmlReal === false || !is_file($xmlReal)) {
                    $this->fail("Hybrid XML file not found: {$xmlPath} (referenced by {$fqcn})");
                }

                // Symlink safety: XML must be under inDir
                $inDirPrefix = $inDir . DIRECTORY_SEPARATOR;
                if ($xmlReal !== $inDir && !str_starts_with($xmlReal, $inDirPrefix)) {
                    $this->fail("Hybrid XML file escapes input root via symlink: {$xmlPath}");
                }

                $hybridXmlPaths[$xmlReal] = true;
                $hybridFqcns[] = $fqcn;

                // Parse XML first (provides resultMaps, policies, complex statements)
                $mapper = $parser->parseFile($xmlReal, $fqcn, true, $options->profile, $options->fetchProfile);

                // Overlay attribute-defined statements
                $attrParser->parseInto($mapper, $fqcn, $mapperAttr->client);

                $ns = $mapper->getNamespace();
                if (isset($seenNamespaces[$ns])) {
                    $this->fail("Namespace '{$ns}' already processed from {$seenNamespaces[$ns]}, conflict with hybrid interface {$fqcn}");
                }
                $seenNamespaces[$ns] = 'hybrid:' . $fqcn;

                $mappers[] = $mapper;
                $generated = $generator->generate($mapper);
                $relPaths = array_keys($generated);
                foreach ($relPaths as $rel) {
                    $path = rtrim($outDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rel;
                    if (isset($seen[$path])) {
                        $this->fail("Generation collision: {$path} from {$seen[$path]} and hybrid interface {$fqcn}");
                    }
                    $seen[$path] = 'hybrid:' . $fqcn;
                }
                if ($options->dryRun) {
                    foreach ($relPaths as $rel) {
                        $allWritten[] = rtrim($outDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rel;
                    }
                } else {
                    $written = $generator->writeFiles($generated, $outDir);
                    $allWritten = [...$allWritten, ...$written];
                }
                $totalWritten += count($relPaths);
            }
        }

        // Filter out hybrid XML paths so they are not processed again
        if ($hybridXmlPaths !== []) {
            $files = array_values(array_filter($files, static fn(string $f) => !isset($hybridXmlPaths[$f])));
        }

        $merged = $files !== [] ? $this->prepareMergedInputs($files) : ['inputs' => [], 'tempDir' => ''];
        $inputs = $merged['inputs'];
        $tempDir = $merged['tempDir'];

        try {
            foreach ($inputs as $input) {
                $mapper = $parser->parseFile($input['path'], $options->interface, $interfaceOverride, $options->profile, $options->fetchProfile);
                $mappers[] = $mapper;
                $seenNamespaces[$mapper->getNamespace()] = $input['source'];
                $generated = $generator->generate($mapper);
                $relPaths = array_keys($generated);
                foreach ($relPaths as $rel) {
                    $path = rtrim($outDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rel;
                    if (isset($seen[$path])) {
                        $this->fail("Generation collision: {$path} from {$seen[$path]} and {$input['source']}");
                    }
                    $seen[$path] = $input['source'];
                }
                if ($options->dryRun) {
                    foreach ($relPaths as $rel) {
                        $allWritten[] = rtrim($outDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rel;
                    }
                } else {
                    $written = $generator->writeFiles($generated, $outDir);
                    $allWritten = [...$allWritten, ...$written];
                }
                $totalWritten += count($relPaths);
            }

            // Process pure attribute interfaces (no xml field)
            if ($phpInterfaces !== []) {
                $pureAttrInterfaces = array_diff($phpInterfaces, $hybridFqcns);
                foreach ($pureAttrInterfaces as $fqcn) {
                    $mapper = $attrParser->parse($fqcn);
                    $ns = $mapper->getNamespace();
                    if (isset($seenNamespaces[$ns])) {
                        $this->fail("Namespace '{$ns}' already processed from {$seenNamespaces[$ns]}, conflict with attribute interface {$fqcn}");
                    }
                    $seenNamespaces[$ns] = 'attribute:' . $fqcn;
                    $mappers[] = $mapper;
                    $generated = $generator->generate($mapper);
                    $relPaths = array_keys($generated);
                    foreach ($relPaths as $rel) {
                        $path = rtrim($outDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rel;
                        if (isset($seen[$path])) {
                            $this->fail("Generation collision: {$path} from {$seen[$path]} and attribute interface {$fqcn}");
                        }
                        $seen[$path] = 'attribute:' . $fqcn;
                    }
                    if ($options->dryRun) {
                        foreach ($relPaths as $rel) {
                            $allWritten[] = rtrim($outDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rel;
                        }
                    } else {
                        $written = $generator->writeFiles($generated, $outDir);
                        $allWritten = [...$allWritten, ...$written];
                    }
                    $totalWritten += count($relPaths);
                }
            }

            if ($mappers !== []) {
                $orderMap = $aggregateGenerator->generate($mappers);
                if ($orderMap !== []) {
                    $namespaces = array_map(static fn($m) => $m->getNamespace(), $mappers);
                    $rootNs = $this->commonNamespacePrefix($namespaces);
                    $aggregateNamespace = $rootNs !== '' ? $rootNs . '\\Generated' : 'Generated';
                    $aggregateClass = $aggregateNamespace . '\\AggregateOrder';
                    $aggregateRel = $context->psr0Path($aggregateClass);
                    $aggregatePath = rtrim($outDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $aggregateRel;

                    if (isset($seen[$aggregatePath])) {
                        $this->fail("Generation collision: {$aggregatePath} from {$seen[$aggregatePath]} and aggregate order");
                    }
                    $seen[$aggregatePath] = 'aggregate order';

                    $contents = $this->renderAggregateOrder(
                        $context->namespaceOf($aggregateClass),
                        $context->classNameOf($aggregateClass),
                        $orderMap
                    );

                    if ($options->dryRun) {
                        $allWritten[] = $aggregatePath;
                    } else {
                        $dir = dirname($aggregatePath);
                        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                            throw new \RuntimeException("Failed to create directory: {$dir}");
                        }
                        if (file_put_contents($aggregatePath, $contents) === false) {
                            throw new \RuntimeException("Failed to write file: {$aggregatePath}");
                        }
                        $allWritten[] = $aggregatePath;
                    }
                    $totalWritten += 1;
                }
            }

            $listedPaths = [];
            if ($options->list) {
                $listedPaths = $allWritten;
                sort($listedPaths, SORT_STRING);
            }

            return new CodegenResult(
                $totalWritten,
                $outDir,
                $options->dryRun,
                $allWritten,
                $listedPaths
            );
        } finally {
            $this->removeDirectory($tempDir);
        }
    }

    /**
     * @return list<string>
     */
    private function collectXmlFiles(string $in): array
    {
        $files = [];
        if (is_file($in)) {
            if (strtolower(pathinfo($in, PATHINFO_EXTENSION)) === 'xml') {
                $real = realpath($in);
                if ($real === false || !is_file($real)) {
                    $this->fail('Failed to resolve XML file: ' . $in);
                }
                $files[] = $real;
            }
        } elseif (is_dir($in)) {
            $root = realpath($in);
            if ($root === false || !is_dir($root)) {
                $this->fail("Input directory could not be resolved: {$in}");
            }
            $root = rtrim($root, DIRECTORY_SEPARATOR);
            $prefix = $root . DIRECTORY_SEPARATOR;

            $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iter as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === 'xml') {
                    $path = (string)$file->getPathname();
                    $real = realpath($path);
                    if ($real === false || !is_file($real)) {
                        $this->fail('Failed to resolve XML file: ' . $path);
                    }
                    if ($real !== $root && !str_starts_with($real, $prefix)) {
                        $this->fail('XML file escapes input root via symlink: ' . $path);
                    }
                    $files[] = $real;
                }
            }
            $files = array_values(array_unique($files));
            sort($files, SORT_STRING);
        } else {
            $this->fail("Input path not found: {$in}");
        }

        return $files;
    }

    /**
     * @return list<string> FQCN list of interfaces with #[Mapper] attribute
     */
    private function collectPhpInterfaces(string $in): array
    {
        if (!is_dir($in)) {
            return [];
        }

        $root = realpath($in);
        if ($root === false || !is_dir($root)) {
            return [];
        }
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        $prefix = $root . DIRECTORY_SEPARATOR;

        $phpFiles = [];
        $iter = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iter as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $path = (string)$file->getPathname();
                $real = realpath($path);
                if ($real === false || !is_file($real)) {
                    continue;
                }
                if ($real !== $root && !str_starts_with($real, $prefix)) {
                    continue;
                }
                $phpFiles[] = $real;
            }
        }

        sort($phpFiles, SORT_STRING);

        $interfaces = [];
        foreach ($phpFiles as $phpFile) {
            $fqcn = $this->extractFqcnFromFile($phpFile);
            if ($fqcn === null) {
                continue;
            }

            if (!interface_exists($fqcn)) {
                continue;
            }

            $ref = new \ReflectionClass($fqcn);
            if (!$ref->isInterface()) {
                continue;
            }
            if ($ref->getAttributes(Mapper::class) === []) {
                continue;
            }

            $interfaces[] = $fqcn;
        }

        return $interfaces;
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
     * @param list<string> $files
     * @return array{
     *   inputs:list<array{mapperKey:string,path:string,source:string}>,
     *   tempDir:string
     * }
     */
    private function prepareMergedInputs(array $files): array
    {
        try {
            $merged = (new XmlMergeService())->mergeFiles($files);
        } catch (XmlMergeException $e) {
            $this->fail($e->getMessage());
        }

        $tmpBase = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        $tmpDir = $tmpBase . DIRECTORY_SEPARATOR . 'archetype-codegen-merge-' . bin2hex(random_bytes(8));
        if (!mkdir($tmpDir, 0775, true) && !is_dir($tmpDir)) {
            $this->fail("Failed to create temp directory: {$tmpDir}");
        }

        $inputs = [];
        $i = 0;
        foreach ($merged->mergedXml as $mapperKey => $xml) {
            $safe = preg_replace('/[^A-Za-z0-9_.-]+/', '_', $mapperKey);
            if (!is_string($safe) || $safe === '') {
                $safe = 'mapper';
            }
            $path = $tmpDir . DIRECTORY_SEPARATOR . sprintf('%04d-%s.xml', $i, $safe);
            if (file_put_contents($path, $xml) === false) {
                $this->fail("Failed to write merged XML: {$path}");
            }
            $source = $merged->sourceOfMapper($mapperKey) ?? ('merged:' . $mapperKey);
            $inputs[] = [
                'mapperKey' => $mapperKey,
                'path' => $path,
                'source' => $source,
            ];
            $i++;
        }

        return [
            'inputs' => $inputs,
            'tempDir' => $tmpDir,
        ];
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

    private function removeDirectory(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
                continue;
            }
            @unlink($path);
        }

        @rmdir($dir);
    }

}
