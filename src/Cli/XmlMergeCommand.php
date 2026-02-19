<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeTool;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class XmlMergeCommand extends ScriptCommand
{
    protected static $defaultName = 'xml:merge';

    protected function configure(): void
    {
        $this
            ->setName('xml:merge')
            ->setDescription('Merge XML mappers with override semantics')
            ->addOption('in', null, InputOption::VALUE_REQUIRED, 'Path to XML file or directory with XML files')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Output directory for merged XML files')
            ->addOption('report-out', null, InputOption::VALUE_REQUIRED, 'Write JSON report artifact to file')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print written merged XML file paths')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Fail when merge conflicts are detected')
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
                $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
                if ($pretty) {
                    $flags |= JSON_PRETTY_PRINT;
                }
                $output->writeln((string)json_encode([
                    'ok' => false,
                    'error' => [
                        'message' => $e->getMessage(),
                        'code' => $e->exitCode(),
                    ],
                ], $flags));
            } else {
                $this->writeError($output, $e->getMessage());
            }
            return $e->exitCode();
        }

        $list = (bool)$input->getOption('list');
        if ($list && !$json) {
            foreach ($result->writtenFiles as $path) {
                $output->writeln($path);
            }
        }

        if ($json) {
            $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
            if ($pretty) {
                $flags |= JSON_PRETTY_PRINT;
            }
            $output->writeln((string)json_encode($result->toReportArray(), $flags));
            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            'Merged %d mapper(s) from %d file(s), conflicts: %d',
            count($result->mapperKeys),
            count($result->files),
            count($result->conflicts)
        ));
        if ($result->outDir !== null && $result->outDir !== '') {
            $output->writeln('Merged XML written to ' . $result->outDir);
        }
        if ($result->reportOut !== null && $result->reportOut !== '') {
            $output->writeln('Merge report written to ' . $result->reportOut);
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
