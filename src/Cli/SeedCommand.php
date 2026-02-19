<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\SeedOptions;
use Archetype\Tool\SeedResult;
use Archetype\Tool\SeedTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class SeedCommand extends ScriptCommand
{
    protected static $defaultName = 'seed';

    protected function configure(): void
    {
        $this
            ->setName('seed')
            ->setDescription('Seed database from SQL files')
            ->addOption('in', null, InputOption::VALUE_REQUIRED, 'SQL file or directory with SQL files')
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'Select DB driver (pg|mysql)')
            ->addOption('schema', null, InputOption::VALUE_REQUIRED, 'Override schema/database name')
            ->addOption('pattern', null, InputOption::VALUE_REQUIRED, 'Mask for directory scan (default: *.sql)')
            ->addOption('truncate', null, InputOption::VALUE_NONE, 'Truncate tables before loading')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show files and exit without executing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $in = (string)$input->getOption('in');
        if ($in === '') {
            $this->writeError($output, 'Missing required option --in');
            return Command::FAILURE;
        }

        $options = new SeedOptions(
            inputPath: $in,
            db: $this->optionOrNull($input, 'db'),
            schema: $this->optionOrNull($input, 'schema'),
            pattern: (string)($input->getOption('pattern') ?: '*.sql'),
            truncate: (bool)$input->getOption('truncate'),
            dryRun: (bool)$input->getOption('dry-run'),
        );

        try {
            $result = (new SeedTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        $this->renderResult($output, $result);
        return Command::SUCCESS;
    }

    private function renderResult(OutputInterface $output, SeedResult $result): void
    {
        if ($result->dryRun) {
            $output->writeln('Found ' . count($result->files) . ' file(s):');
            foreach ($result->files as $file) {
                $output->writeln('  - ' . $file);
            }
            return;
        }

        foreach ($result->appliedFiles as $fileResult) {
            $output->writeln('Seeding ' . $fileResult->path . ' (' . $fileResult->statements . ' statements)');
        }
        $output->writeln('Done. Statements executed: ' . $result->totalStatements);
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
