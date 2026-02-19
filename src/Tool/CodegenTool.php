<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Generator\AggregateOrderGenerator;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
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
        $merged = $this->prepareMergedInputs($files);
        $inputs = $merged['inputs'];
        $tempDir = $merged['tempDir'];

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $context = new GeneratorContext();
        $aggregateGenerator = new AggregateOrderGenerator();

        $totalWritten = 0;
        $allWritten = [];
        $seen = [];
        $interfaceOverride = $options->interface !== null;
        $mappers = [];
        try {
            foreach ($inputs as $input) {
                $mapper = $parser->parseFile($input['path'], $options->interface, $interfaceOverride, $options->profile, $options->fetchProfile);
                $mappers[] = $mapper;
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
            $real = realpath($in);
            if ($real === false || !is_file($real)) {
                $this->fail('Failed to resolve XML file: ' . $in);
            }
            $files[] = $real;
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

        if ($files === []) {
            $this->fail('No XML files found');
        }

        return $files;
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
