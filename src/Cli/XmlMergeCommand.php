<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeTool;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class XmlMergeCommand extends ScriptCommand
{
    protected function configure(): void
    {
        $this
            ->setName('xml:merge')
            ->setDescription('Merge XML mappers with override semantics')
            ->addOption('in', null, InputOption::VALUE_REQUIRED, 'Path to XML file or directory with XML files')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Refresh a dedicated XML export directory outside the input tree')
            ->addOption('report-out', null, InputOption::VALUE_REQUIRED, 'Write a JSON report, including on strict merge conflicts')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print all current XML export paths')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Fail on merge conflicts and leave the previous XML export intact')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON report to stdout')
            ->addOption('pretty', null, InputOption::VALUE_NONE, 'Pretty-print JSON output');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $in = (string)$input->getOption('in');
        if ($in === '') {
            $this->writeError($output, 'Missing required option --in');
            return Command::FAILURE;
        }

        $json = (bool)$input->getOption('json');
        $pretty = (bool)$input->getOption('pretty');
        $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0);
        $options = new XmlMergeOptions(
            inPath: $in,
            outDir: $this->optionOrNull($input, 'out'),
            reportOut: $this->optionOrNull($input, 'report-out'),
            pretty: $pretty,
            strict: (bool)$input->getOption('strict'),
        );

        try {
            $result = (new XmlMergeTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            if ($json) {
                $output->writeln((string)json_encode([
                    'ok' => false,
                    'error' => [
                        'message' => $e->getMessage(),
                        'code' => $e->exitCode(),
                    ],
                ], $flags), OutputInterface::OUTPUT_RAW);
            } else {
                $this->writeError($output, $e->getMessage());
            }
            return $e->exitCode();
        }

        if ($json) {
            $output->writeln((string)json_encode($result->toReportArray(), $flags), OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        }

        if ($input->getOption('list')) {
            $output->writeln($result->writtenFiles, OutputInterface::OUTPUT_RAW);
        }

        $output->writeln(sprintf(
            'Merged %d mapper(s) from %d file(s), conflicts: %d',
            count($result->mapperKeys),
            count($result->files),
            count($result->conflicts)
        ));
        if ($result->outDir !== null && $result->outDir !== '') {
            $output->writeln('Merged XML written to ' . $result->outDir, OutputInterface::OUTPUT_RAW);
        }
        if ($result->reportOut !== null && $result->reportOut !== '') {
            $output->writeln('Merge report written to ' . $result->reportOut, OutputInterface::OUTPUT_RAW);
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
        $message = OutputFormatter::escape($this->sanitizeConsoleMessage($message));
        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->writeln('<error>' . $message . '</error>');
            return;
        }
        $output->writeln('<error>' . $message . '</error>');
    }
}
