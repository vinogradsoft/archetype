<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\MappingInput;
use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeTool;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class XmlMergeCommand extends ScriptCommand
{
    protected function configure(): void
    {
        $this
            ->setName('xml:merge')
            ->setDescription('Merge XML mappers with override semantics')
            ->addOption('in', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'XML file or directory with XML mappings. Repeat in merge order.')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Refresh a dedicated XML export directory outside the input tree')
            ->addOption('report-out', null, InputOption::VALUE_REQUIRED, 'Write a JSON report, including on strict merge conflicts')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Print all current XML export paths')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Fail on merge conflicts and leave the previous XML export intact')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON report to stdout')
            ->addOption('pretty', null, InputOption::VALUE_NONE, 'Pretty-print JSON output');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $paths = (array)$input->getOption('in');
        if ($paths === []) {
            $this->writeError($output, 'Missing required option --in');
            return Command::FAILURE;
        }

        $json = (bool)$input->getOption('json');
        $pretty = (bool)$input->getOption('pretty');
        try {
            MappingInput::assertPathList($paths);
            $options = new XmlMergeOptions(
                inputPaths: $paths,
                outDir: $this->optionOrNull($input, 'out'),
                reportOut: $this->optionOrNull($input, 'report-out'),
                pretty: $pretty,
                strict: (bool)$input->getOption('strict'),
            );
            $result = (new XmlMergeTool($this->repoRoot()))->execute($options);
        } catch (ToolException $e) {
            if ($json) {
                $this->writeJson($output, [
                    'ok' => false,
                    'error' => [
                        'message' => $e->getMessage(),
                        'code' => $e->exitCode(),
                    ],
                ], $pretty);
            } else {
                $this->writeError($output, ...$e->messages());
            }
            return $e->exitCode();
        }

        if ($json) {
            $this->writeJson($output, $result->toReportArray(), $pretty);
            return Command::SUCCESS;
        }

        if ($input->getOption('list') === true) {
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
}
