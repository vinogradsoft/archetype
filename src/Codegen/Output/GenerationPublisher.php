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
            if ($locked && !@rmdir($stage) && $complete) {
                throw new OutputException("Published files but could not remove staging directory: {$stage}", io: true);
            }
            if (!$complete) {
                self::removeDirectories($created);
            }
        }
    }

    private static function apply(OutputDirectory $directory, GenerationPlan $plan): void
    {
        $stage = $directory->stage . DIRECTORY_SEPARATOR;
        $staged = $backups = $installed = $created = $backupDirs = [];
        try {
            foreach ($plan->writes as $path => $contents) {
                $tmp = $stage . 'new-' . count($staged);
                $staged[$path] = $tmp;
                self::stage($tmp, $contents, $path);
                self::ensureDirectory(dirname($path), $created);
            }
            foreach ($plan->backups as $path => $hash) {
                // Mirror the original paths so interrupted builds can be inspected without a journal.
                $backup = $stage . 'old' . substr($path, strlen($directory->root));
                self::ensureDirectory(dirname($backup), $backupDirs);
                self::move($path, $backup);
                $backups[$path] = $backup;
                if (OutputDirectory::hash($backup) !== $hash) {
                    throw new OutputException("Generated file changed during publication: {$path}");
                }
            }
            foreach ($staged as $path => $tmp) {
                if (OutputDirectory::exists($path)) {
                    throw new OutputException("Unexpected file during codegen: {$path}");
                }
                self::move($tmp, $path);
                $installed[] = $path;
                unset($staged[$path]);
            }
        } catch (\Throwable $failure) {
            $failed = [];
            foreach (array_reverse($installed) as $path) {
                if (!@unlink($path)) {
                    $failed[] = $path;
                }
            }
            foreach ($backups as $path => $backup) {
                if (OutputDirectory::exists($path) || !@rename($backup, $path)) {
                    $failed[] = "{$backup} -> {$path}";
                }
            }
            self::removeDirectories($created);
            self::removeDirectories($backupDirs);
            if ($failed !== []) {
                throw new OutputException($failure->getMessage() . '. Incomplete rollback: ' . implode(', ', $failed), io: true);
            }
            throw $failure;
        } finally {
            foreach ($staged as $tmp) {
                @unlink($tmp);
            }
        }

        foreach ($backups as $path => $backup) {
            if (!@unlink($backup)) {
                throw new OutputException("Published files but could not remove backup: {$backup}", io: true);
            }
            if (!isset($plan->writes[$path])) {
                // Only empty parents of removed, verified files are eligible for pruning.
                $dir = dirname($path);
                while ($dir !== $directory->root && dirname($dir) !== $dir && @rmdir($dir)) {
                    $dir = dirname($dir);
                }
            }
        }
        self::removeDirectories($backupDirs);
    }

    /** @param list<string> $dirs */
    private static function removeDirectories(array $dirs): void
    {
        foreach (array_reverse($dirs) as $dir) {
            @rmdir($dir);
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

    private static function stage(string $tmp, string $contents, string $path): void
    {
        $stream = @fopen($tmp, 'xb');
        if ($stream === false) {
            throw new OutputException("Cannot stage generated file: {$path}", io: true);
        }
        $written = @fwrite($stream, $contents);
        if (!@fclose($stream) || $written !== strlen($contents)) {
            throw new OutputException("Incomplete staged file: {$path}", io: true);
        }
        if (is_file($path)) {
            $mode = @fileperms($path);
            if ($mode === false || !@chmod($tmp, $mode & 0777)) {
                throw new OutputException("Cannot preserve permissions for: {$path}", io: true);
            }
        }
    }

    private static function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new OutputException("Cannot move generated file from {$from} to {$to}", io: true);
        }
    }
}
