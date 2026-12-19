<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Generator\AggregateOrderGenerator;
use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Codegen\Output\OutputException;

final class CodegenTool
{
    private string $repoRoot;

    public function __construct(?string $repoRoot = null)
    {
        $this->repoRoot = $repoRoot ?? dirname(__DIR__, 2);
    }

    public function execute(CodegenOptions $options): CodegenResult
    {
        if ($options->managed && trim((string)$options->outDir) === '') {
            throw new ToolException('--managed requires an explicit --out directory', ToolException::EXIT_INVALID_INPUT);
        }
        $outDir = $options->outDir !== null && $options->outDir !== ''
            ? $options->outDir
            : $this->repoRoot . DIRECTORY_SEPARATOR . 'src';

        $loader = new MappingLoader($this->repoRoot);
        $compiled = $loader->load($options, requireCompleteInputs: $options->managed)->mappings;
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
            throw new ToolException($error->getMessage(), $error->io ? ToolException::EXIT_IO : ToolException::EXIT_INVALID_INPUT);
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
}
