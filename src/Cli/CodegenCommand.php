<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class CodegenCommand extends ScriptCommand
{
    protected function configure(): void
    {
        $this
            ->setName('codegen')
            ->setDescription('Generate mappers from XML and PHP attributes')
            ->addOption('in', null, InputOption::VALUE_REQUIRED, 'XML file or directory containing XML mappings or PHP mapper interfaces')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Output directory for generated files (default: src)')
            ->addOption('autoload', null, InputOption::VALUE_REQUIRED, 'Path to composer autoload.php')
            ->addOption('autoload-policy', null, InputOption::VALUE_REQUIRED, 'Autoload policy: repo|any', 'repo')
            ->addOption('interface', null, InputOption::VALUE_REQUIRED, 'Override interface FQCN from XML')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Select SQL profile (compile-time)')
            ->addOption('fetch-profile', null, InputOption::VALUE_REQUIRED, 'Select fetch profile for relations (compile-time)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print generated file paths')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do not write files, only simulate generation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $in = (string)$input->getOption('in');
        if ($in === '') {
            $this->writeError($output, 'Missing required option --in');
            return Command::FAILURE;
        }

        $options = new CodegenOptions(
            inPath: $in,
            outDir: $this->optionOrNull($input, 'out'),
            autoloadPath: $this->optionOrNull($input, 'autoload'),
            interface: $this->optionOrNull($input, 'interface'),
            profile: $this->optionOrNull($input, 'profile'),
            fetchProfile: $this->optionOrNull($input, 'fetch-profile'),
            list: (bool)$input->getOption('list'),
            dryRun: (bool)$input->getOption('dry-run'),
            autoloadPolicy: (string)$input->getOption('autoload-policy'),
        );

        try {
            $result = (new CodegenTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        foreach ($result->listedPaths as $path) {
            $output->writeln($path);
        }

        if ($result->dryRun) {
            $output->writeln(sprintf('Would generate %d files into %s', $result->totalFiles, $result->outDir));
        } else {
            $output->writeln(sprintf('Generated %d files into %s', $result->totalFiles, $result->outDir));
        }

        return Command::SUCCESS;
    }

    private function optionOrNull(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);
        if ($value === null) {
            return null;
        }
        $value = (string)$value;
        return $value === '' ? null : $value;
    }

    private function writeError(OutputInterface $output, string $message): void
    {
        $message = $this->sanitizeConsoleMessage($message);
        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->writeln('<error>' . $message . '</error>');
            return;
        }
        $output->writeln('<error>' . $message . '</error>');
    }
}
