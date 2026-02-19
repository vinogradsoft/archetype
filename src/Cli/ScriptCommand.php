<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

abstract class ScriptCommand extends Command
{
    protected function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    protected function sanitizeConsoleMessage(string $message, int $maxLen = 4096): string
    {
        $message = trim($message);
        if ($message === '') {
            return $message;
        }

        // Prevent log injection and keep console output single-line-ish.
        $message = str_replace(["\r", "\n", "\0"], ['\\r', '\\n', '\\0'], $message);
        $message = preg_replace('/[\\x01-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', '', $message) ?? $message;

        if (strlen($message) > $maxLen) {
            return substr($message, 0, $maxLen) . '...';
        }
        return $message;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return Command::SUCCESS;
    }
}
