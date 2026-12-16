<?php
declare(strict_types=1);

namespace Archetype\Cli;

use Composer\InstalledVersions;
use Symfony\Component\Console\Command\Command;

abstract class ScriptCommand extends Command
{
    protected function repoRoot(): string
    {
        $path = InstalledVersions::getRootPackage()['install_path'];
        $root = $path !== '' ? realpath($path) : false;
        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException('Cannot resolve the Composer project root.');
        }
        return $root;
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
}
