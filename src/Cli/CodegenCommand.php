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

final class CodegenCommand extends ScriptCommand
{
    protected function configure(): void
    {
        $this
            ->setName('codegen')
            ->setDescription('Generate mappers from XML and PHP attributes')
            ->addOption('in', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'XML file or directory with mappings or PHP mapper interfaces. Repeat in merge order.')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Output directory for generated files (default: src)')
            ->addOption('managed', null, InputOption::VALUE_NONE, 'Synchronize a dedicated --out directory with the complete set of inputs')
            ->addOption('autoload', null, InputOption::VALUE_REQUIRED, 'Path to composer autoload.php')
            ->addOption('autoload-policy', null, InputOption::VALUE_REQUIRED, 'Autoload policy: repo|any', 'repo')
            ->addOption('interface', null, InputOption::VALUE_REQUIRED, 'Override interface FQCN from XML')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Select SQL profile (compile-time)')
            ->addOption('dialect', null, InputOption::VALUE_REQUIRED, 'Target database for all inputs: auto|pg|mysql|mariadb|sqlite', 'auto')
            ->addOption('fetch-profile', null, InputOption::VALUE_REQUIRED, 'Select fetch profile for relations (compile-time)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print generated file paths')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do not write files, only simulate generation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $paths = (array)$input->getOption('in');
        if ($paths === []) {
            $this->writeError($output, 'Missing required option --in');
            return Command::FAILURE;
        }

        $options = new CodegenOptions(
            inputPaths: $paths,
            outDir: $this->optionOrNull($input, 'out'),
            autoloadPath: $this->optionOrNull($input, 'autoload'),
            interface: $this->optionOrNull($input, 'interface'),
            profile: $this->optionOrNull($input, 'profile'),
            fetchProfile: $this->optionOrNull($input, 'fetch-profile'),
            list: (bool)$input->getOption('list'),
            dryRun: (bool)$input->getOption('dry-run'),
            autoloadPolicy: (string)$input->getOption('autoload-policy'),
            managed: (bool)$input->getOption('managed'),
            dialect: (string)$input->getOption('dialect'),
        );

        try {
            $result = (new CodegenTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            $this->writeError($output, $e->getMessage());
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
