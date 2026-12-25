<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

use Archetype\Codegen\Generator\GeneratedFiles;

/** Preview or publish a complete output set, attempting to restore replaced files on failure. */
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

        $paths = $directory->paths;
        $stage = $directory->stage;
        try {
            $paths->ensure($directory->root);
            $paths->ensure($stage, temporary: true, lock: true);
            $plan = GenerationPlan::prepare($directory, $files);
            foreach ($plan->writes as $path => $_) {
                $paths->ensure(dirname($path));
            }
            $backups = [];
            foreach ($plan->backups as $path => $hash) {
                // Mirror the original paths so interrupted builds can be inspected without a journal.
                $backup = $stage . DIRECTORY_SEPARATOR . 'old' . substr($path, strlen($directory->root));
                $paths->ensure(dirname($backup), temporary: true);
                $backups[$path] = [$backup, $hash];
            }
            $retained = (new FilePublication($paths))->publish($stage, $plan->writes, $backups);
        } catch (\Throwable $failure) {
            $paths->abort($failure);
        }

        // Only parents of removed, verified files qualify. Visit each at most once.
        $obsolete = [];
        foreach (array_diff_key($plan->backups, $plan->writes) as $path => $_) {
            $dir = dirname($path);
            while ($dir !== $directory->root && dirname($dir) !== $dir && !isset($obsolete[$dir])) {
                $obsolete[$dir] = true;
                $dir = dirname($dir);
            }
        }
        $paths->finish($retained, $obsolete);
        return $plan;
    }
}
