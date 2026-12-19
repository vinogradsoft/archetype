<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Generator\AggregateOrderGenerator;
use Archetype\Codegen\Generator\GeneratedFiles;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\PhpClassWriter;
use Archetype\Codegen\Generator\Planner\AggregateOrderPlan;
use Archetype\Codegen\Generator\Renderer\CollectionCacheRenderer;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Codegen\Output\OutputException;

final class CodegenTool
{
    private string $repoRoot;

    public function __construct(
        ?string $repoRoot = null,
        private readonly PhpClassWriter $classes = new PhpClassWriter(),
        private readonly CollectionCacheRenderer $collections = new CollectionCacheRenderer(),
    ) {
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
        $generator = new StubGenerator($context, $this->classes, $this->collections);
        $output = new GeneratedFiles();
        foreach ($compiled as $source => $mapping) {
            $output->add($source, $generator->generate($mapping));
            $mappers[$source] = $mapping->mapper;
        }
        $aggregate = new AggregateOrderGenerator($context, $this->classes);
        $output->add('aggregate order', $aggregate->render(new AggregateOrderPlan($compiled)));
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
}
