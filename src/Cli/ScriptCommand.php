<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Archetype\Util\LocalPath;
use Archetype\Util\SingleLine;
use Composer\InstalledVersions;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

abstract class ScriptCommand extends Command
{
    protected function repoRoot(): string
    {
        $path = InstalledVersions::getRootPackage()['install_path'];
        $root = LocalPath::resolve($path);
        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException('Cannot resolve the Composer project root.');
        }
        return $root;
    }

    protected function optionOrNull(InputInterface $input, string $name): ?string
    {
        $value = (string)$input->getOption($name);
        return $value === '' ? null : $value;
    }

    /** @param array<mixed>|null $payload */
    protected function writeJson(OutputInterface $output, ?array $payload, bool $pretty): void
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0);
        $output->writeln(json_encode($payload, $flags | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }

    protected function writeError(OutputInterface $output, string ...$messages): void
    {
        $stream = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        foreach ($messages as $message) {
            $stream->writeln('<error>' . OutputFormatter::escape($this->sanitizeConsoleMessage($message)) . '</error>');
        }
    }

    protected function sanitizeConsoleMessage(string $message, int $maxLen = 4096): string
    {
        return SingleLine::format(trim($message), $maxLen);
    }
}
