<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

use Archetype\Codegen\Generator\GeneratedFiles;

/** Preview or publish a complete output set, restoring replaced files if publication fails. */
final class GenerationPublisher
{
    /** @param list<string>|null $managedInputs null for additive writes */
    public static function publish(
        GeneratedFiles $output,
        string $baseDir,
        bool $dryRun = false,
        ?array $managedInputs = null,
    ): GenerationPlan {
        $directory = new OutputDirectory($baseDir, $managedInputs);
        $files = $output->all();
        // Validate once per output set, before creating a directory or touching an
        // existing manifest. This also covers custom writers and plain previews.
        foreach ($files as $path => $php) {
            if (!str_ends_with(strtolower($path), '.php')) {
                if ($managedInputs !== null) {
                    throw new OutputException("Unexpected file in managed output: {$path}");
                }
                continue;
            }
            try {
                \PhpToken::tokenize($php, TOKEN_PARSE);
            } catch (\CompileError $error) {
                throw new OutputException("Invalid generated PHP in {$path}:{$error->getLine()}: " . $error->getMessage());
            }
        }
        if ($managedInputs !== null && ($files === [] || $managedInputs === [])) {
            throw new OutputException('Managed codegen requires non-empty inputs and generated files');
        }
        if ($dryRun || $files === []) {
            return GenerationPlan::prepare($directory, $files, preview: true);
        }

        $stage = $directory->stage;
        $created = [];
        $locked = false;
        $complete = false;
        try {
            self::ensureDirectory($directory->root, $created);
            // mkdir is the exclusive lock. A crashed process leaves the staging area for inspection.
            $locked = @mkdir($stage, 0700);
            if (!$locked) {
                throw new OutputException("Cannot start codegen, check permissions or unfinished publication: {$stage}", io: true);
            }
            $plan = GenerationPlan::prepare($directory, $files);
            self::apply($directory, $plan);
            $complete = true;
            return $plan;
        } finally {
            if ($locked && !OutputDirectory::removeIfEmpty($stage) && $complete) {
                throw new OutputException("Published files but could not remove staging directory: {$stage}", io: true);
            }
            if (!$complete) {
                self::removeDirectories($created);
            }
        }
    }

    private static function apply(OutputDirectory $directory, GenerationPlan $plan): void
    {
        $created = $backupDirs = $backups = [];
        try {
            foreach ($plan->writes as $path => $_) {
                self::ensureDirectory(dirname($path), $created);
            }
            foreach ($plan->backups as $path => $hash) {
                // Mirror the original paths so interrupted builds can be inspected without a journal.
                $backup = $directory->stage . DIRECTORY_SEPARATOR . 'old' . substr($path, strlen($directory->root));
                self::ensureDirectory(dirname($backup), $backupDirs);
                $backups[$path] = [$backup, $hash];
            }
            FilePublication::publish($directory->stage, $plan->writes, $backups);
        } catch (\Throwable $failure) {
            self::removeDirectories($created);
            throw $failure;
        } finally {
            self::removeDirectories($backupDirs);
        }

        foreach ($plan->backups as $path => $_) {
            if (!isset($plan->writes[$path])) {
                // Only empty parents of removed, verified files are eligible for pruning.
                $dir = dirname($path);
                while ($dir !== $directory->root && dirname($dir) !== $dir && OutputDirectory::removeIfEmpty($dir)) {
                    $dir = dirname($dir);
                }
            }
        }
    }

    /** @param list<string> $dirs */
    private static function removeDirectories(array $dirs): void
    {
        foreach (array_reverse($dirs) as $dir) {
            OutputDirectory::removeIfEmpty($dir);
        }
    }

    /** @param list<string> $created */
    private static function ensureDirectory(string $dir, array &$created): void
    {
        if (is_link($dir)) {
            throw new OutputException("Linked output directory: {$dir}");
        }
        if (is_dir($dir)) {
            return;
        }
        if (dirname($dir) !== $dir) {
            self::ensureDirectory(dirname($dir), $created);
        }
        if (!@mkdir($dir, 0775)) {
            // Two first builds may both observe an absent root. Only its creator owns cleanup.
            clearstatcache(true, $dir);
            if (!is_link($dir) && is_dir($dir)) {
                return;
            }
            throw new OutputException("Cannot create output directory: {$dir}", io: true);
        }
        $created[] = $dir;
    }
}
