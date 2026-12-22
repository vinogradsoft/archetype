<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Util\LocalPath;

/** @internal Which local PHP files a command may load. */
enum PhpFilePolicy: string
{
    case Repo = 'repo';
    case Any = 'any';

    public static function parse(string $raw, string $option, int $exitCode): self
    {
        return self::tryFrom(strtolower(trim($raw)))
            ?? throw new ToolException("Invalid {$option}, expected repo|any (got '{$raw}')", $exitCode);
    }

    /** The caller resolves the file with LocalPath before testing and loading the same path. */
    public function allows(string $resolvedFile, string $repoRoot, int $rootError): bool
    {
        if ($this === self::Any) {
            return true;
        }
        $root = LocalPath::resolve($repoRoot);
        if ($root === false || !is_dir($root)) {
            throw new ToolException("Repository root could not be resolved: {$repoRoot}", $rootError);
        }
        return LocalPath::contains($root, $resolvedFile);
    }
}
