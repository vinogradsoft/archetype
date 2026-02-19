<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\CiE2eOptions;
use Archetype\Tool\CiE2eTool;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class CiE2eCommand extends ScriptCommand
{
    protected static $defaultName = 'ci-e2e';

    protected function configure(): void
    {
        $this
            ->setName('ci-e2e')
            ->setDescription('Run E2E test matrix')
            ->addOption(
                'allow-single-db',
                null,
                InputOption::VALUE_NONE,
                'Allow running when only one DB env is configured'
            )
            ->addOption(
                'tests',
                null,
                InputOption::VALUE_REQUIRED,
                'Comma-separated test files (overrides default matrix list)'
            )
            ->addOption(
                'tests-path',
                null,
                InputOption::VALUE_REQUIRED,
                'Path passed to phpunit when --tests is not set and matrix list is disabled'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $testsOption = $input->getOption('tests');
        $testsPathOption = $input->getOption('tests-path');
        $requiredTests = null;
        if (is_string($testsOption) && trim($testsOption) !== '') {
            $requiredTests = $this->parseTests($testsOption);
        }

        $testsPath = is_string($testsPathOption) && trim($testsPathOption) !== ''
            ? trim($testsPathOption)
            : 'tests/E2E';

        if ($requiredTests === null && $testsPath !== 'tests/E2E') {
            $requiredTests = [];
        }

        $tool = new CiE2eTool($this->repoRoot());
        try {
            $plan = $tool->buildPlan(new CiE2eOptions(
                testsPath: $testsPath,
                requireBothDbs: !$input->getOption('allow-single-db'),
                requiredTests: $requiredTests ?? (new CiE2eOptions())->requiredTests,
            ));
        } catch (ToolException $e) {
            $this->writeError($output, $e->getMessage());
            return $e->exitCode();
        }

        if ($plan->skip) {
            $output->writeln('E2E skipped (' . $plan->skipReason . ')');
            return 0;
        }

        if ($plan->commands === null || $plan->commands === []) {
            $this->writeError($output, 'Internal error: E2E plan has no commands');
            return 1;
        }

        foreach ($plan->commands as $idx => $argv) {
            try {
                $tool->revalidatePlannedCommand($argv, $plan->commandSignatures[$idx] ?? null);
            } catch (ToolException $e) {
                $this->writeError($output, $e->getMessage());
                return $e->exitCode();
            }
            $code = $this->runProcess($argv, $this->repoRoot());
            if ($code !== 0) {
                return $code;
            }
        }

        return 0;
    }

    /**
     * @param list<string> $argv
     */
    private function runProcess(array $argv, string $cwd): int
    {
        $descriptors = [
            0 => ['file', 'php://stdin', 'r'],
            1 => ['file', 'php://stdout', 'w'],
            2 => ['file', 'php://stderr', 'w'],
        ];

        $process = proc_open($argv, $descriptors, $pipes, $cwd, null, [
            'bypass_shell' => true,
        ]);
        if (!is_resource($process)) {
            return 1;
        }

        return (int)proc_close($process);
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

    /**
     * @return list<string>
     */
    private function parseTests(string $value): array
    {
        $parts = array_map(static fn (string $item): string => trim($item), explode(',', $value));
        $parts = array_values(array_filter($parts, static fn (string $item): bool => $item !== ''));
        if ($parts === []) {
            throw new ToolException('Option --tests is empty');
        }
        return $parts;
    }
}
