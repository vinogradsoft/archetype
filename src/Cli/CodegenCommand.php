<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class CodegenCommand extends MappingCommand
{
    protected function configure(): void
    {
        $this->addMappingOptions();
        $this
            ->setName('codegen')
            ->setDescription('Generate mappers from XML and PHP attributes')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Output directory for generated files (default: src)')
            ->addOption('managed', null, InputOption::VALUE_NONE, 'Synchronize a dedicated --out directory with the complete set of inputs')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print generated file paths')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do not write files, only simulate generation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $arguments = $this->mappingArguments($input) + [
                'outDir' => $this->optionOrNull($input, 'out'),
                'list' => (bool)$input->getOption('list'),
                'dryRun' => (bool)$input->getOption('dry-run'),
                'managed' => (bool)$input->getOption('managed'),
            ];
            $options = new CodegenOptions(...$arguments);
            $result = (new CodegenTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            $this->writeError($output, ...$e->messages());
            return $e->exitCode();
        }

        if ($result->changes !== null) {
            if ($options->list) {
                foreach ($result->changes as $path => $action) {
                    $output->writeln("{$action} {$path}", OutputInterface::OUTPUT_RAW);
                }
            }
            $counts = array_count_values($result->changes);
            $output->writeln(sprintf(
                'Managed: %d create, %d update, %d keep, %d remove',
                $counts['create'] ?? 0, $counts['update'] ?? 0, $counts['keep'] ?? 0, $counts['remove'] ?? 0
            ));
        } else {
            foreach ($result->listedPaths as $path) {
                $output->writeln($path, OutputInterface::OUTPUT_RAW);
            }
        }

        $verb = $result->dryRun ? 'Would generate' : 'Generated';
        $output->writeln("{$verb} {$result->totalFiles} files into {$result->outDir}", OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
