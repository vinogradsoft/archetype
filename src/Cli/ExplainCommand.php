<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Tool\ExplainTool;
use Archetype\Tool\MappingOptions;
use Archetype\Tool\ToolException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ExplainCommand extends MappingCommand
{
    protected function configure(): void
    {
        $this->addMappingOptions();
        $this
            ->setName('explain')
            ->setDescription('Explain one compiled mapper statement without writing files or connecting to a database')
            ->addOption('statement', null, InputOption::VALUE_REQUIRED, 'Statement ID')
            ->addOption('namespace', null, InputOption::VALUE_REQUIRED, 'Mapper namespace when the ID is ambiguous')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit the compiled statement report as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $report = (new ExplainTool($this->repoRoot()))->execute(
                new MappingOptions(...$this->mappingArguments($input)),
                (string)$input->getOption('statement'),
                $this->optionOrNull($input, 'namespace'),
            );
        } catch (ToolException $error) {
            $this->writeError($output, $error->getMessage());
            return $error->exitCode();
        }
        if ($input->getOption('json') === true) {
            $this->writeJson($output, $report, true);
        } else {
            $output->writeln($this->formatReport($report), OutputInterface::OUTPUT_RAW);
        }
        return Command::SUCCESS;
    }

    /**
     * @param array<string,mixed> $report
     * @return list<string>
     */
    private function formatReport(array $report): array
    {
        $source = $report['source'];
        $profile = $report['profile'] ?? 'default';
        if ($report['requestedProfile'] !== null && $report['requestedProfile'] !== $report['profile']) {
            $profile .= ' (fallback for ' . $report['requestedProfile'] . ')';
        }
        $lines = array_map(ConsoleText::line(...), [
            strtoupper($report['kind']) . "  {$report['mapper']}::{$report['statement']}(" . implode(', ', $report['parameters']) . ')',
            "Source  {$source['type']}  {$source['file']}",
            "Client  {$report['client']}    Dialect  {$report['dialect']}    Profile  {$profile}"
                . ($report['fetchProfile'] === null ? '' : '    Fetch  ' . $report['fetchProfile']),
            "Result  {$report['result']}    Return type  " . ($report['returnType'] ?? 'implicit')
                . ($report['allowsNull'] === true ? ' (nullable)' : ''),
        ]);
        foreach ($report['warnings'] as $warning) {
            $lines[] = 'Warning  ' . ConsoleText::message($warning);
        }
        if ($report['textSubstitution'] !== null) {
            $lines[] = 'Text substitution  ' . ConsoleText::line($report['textSubstitution']);
        }
        foreach (['variants' => 'SQL', 'selectKey' => 'selectKey'] as $key => $title) {
            $variants = $key === 'variants' ? $report[$key] : ($report[$key]['variants'] ?? []);
            foreach ($variants as $label => $variant) {
                $lines[] = '';
                $lines[] = ConsoleText::line("{$title} [{$label}]" . (isset($variant['runtime']) ? '  ' . $variant['runtime'] : ''));
                if ($variant['sql'] !== null) {
                    $lines[] = '  ' . ConsoleText::sql(trim($variant['sql']), '  ');
                    unset($variant['lock']);
                }
                foreach ($variant['bindings'] as $binding) {
                    $lines[] = ConsoleText::line("  :{$binding['key']} <- {$binding['source']}");
                }
                unset($variant['bindings'], $variant['sql'], $variant['runtime']);
                array_push($lines, ...self::details($variant));
            }
        }
        if (isset($report['selectKey'])) {
            unset($report['selectKey']['variants']);
        }
        foreach (['inputs', 'parameterAliases', 'policies', 'read', 'write', 'selectKey'] as $section) {
            $details = self::details($report[$section] ?? []);
            if ($details !== []) {
                $lines[] = '';
                $lines[] = ucfirst($section);
                array_push($lines, ...$details);
            }
        }
        return $lines;
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function details(array $values, string $indent = '  '): array
    {
        $lines = [];
        foreach ($values as $key => $value) {
            if ($value === null || $value === [] || $value === '' || ($value === false && $key !== 'tracksIdentity')) {
                continue;
            }
            $label = is_int($key) ? '-' : ConsoleText::line($key);
            if (is_array($value)) {
                if (array_is_list($value) && array_all($value, static fn(mixed $item): bool => is_string($item))) {
                    $lines[] = "{$indent}{$label}  " . ConsoleText::line(implode(', ', $value));
                    continue;
                }
                if (is_int($key) && isset($value['kind'])) {
                    if ($value['kind'] === 'text' && trim($value['template']) === '') {
                        continue;
                    }
                    $label .= ' ' . ConsoleText::line($value['kind']);
                    unset($value['kind']);
                }
                $lines[] = $indent . $label;
                array_push($lines, ...self::details($value, $indent . '  '));
            } else {
                $text = is_bool($value) ? ($value ? 'yes' : 'no') : (string)$value;
                $lines[] = "{$indent}{$label}  " . ($key === 'template'
                    ? ConsoleText::sql(trim($text), $indent . '  ')
                    : ConsoleText::line($text));
            }
        }
        return $lines;
    }
}
