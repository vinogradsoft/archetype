<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

/** @internal Publish verified local files under the caller's directory lock. */
final class FilePublication
{
    /**
     * The caller owns the manifest, directory layout and any final, standalone replacement.
     * A last replacement can be on a different filesystem. Nothing fallible follows its rename
     * until the set is committed, so the old file need never be moved out of the way.
     *
     * @param array<string,string> $writes Destination => contents, in installation order.
     * @param array<string,array{string,string}> $backups Destination => [backup path, previous SHA-256].
     * @param array{path:string,tmp:string,contents:string}|null $last
     */
    public static function publish(string $stage, array $writes, array $backups, ?array $last = null): void
    {
        $staged = $saved = $installed = [];
        try {
            foreach ($writes as $path => $contents) {
                $tmp = $stage . DIRECTORY_SEPARATOR . 'new-' . count($staged);
                self::stage($path, $tmp, $contents, $staged);
            }
            if ($last !== null) {
                self::stage($last['path'], $last['tmp'], $last['contents'], $staged);
            }

            foreach ($backups as $path => [$backup, $hash]) {
                if (OutputDirectory::exists($backup)) {
                    throw new OutputException("Unexpected backup during publication: {$backup}");
                }
                self::move($path, $backup);
                $saved[$path] = $backup;
                if (OutputDirectory::hash($backup) !== $hash) {
                    throw new OutputException("File changed during publication: {$path}");
                }
            }

            foreach ($writes as $path => $contents) {
                if (OutputDirectory::exists($path)) {
                    throw new OutputException("Unexpected file during publication: {$path}");
                }
                self::move($staged[$path], $path);
                unset($staged[$path]);
                $installed[$path] = $contents;
            }
            if ($last !== null) {
                $path = $last['path'];
                if (OutputDirectory::exists($path) && !OutputDirectory::isRegularFile($path)) {
                    throw new OutputException("Expected a regular, unlinked output file: {$path}");
                }
                self::move($last['tmp'], $path);
            }
        } catch (\Throwable $failure) {
            $failed = self::rollback($installed, $saved, $staged);
            if ($failed !== []) {
                throw new OutputException(
                    'Incomplete rollback: ' . $failure->getMessage(),
                    io: true,
                    previous: $failure,
                    details: $failed,
                );
            }
            if ($failure instanceof OutputException) {
                throw $failure;
            }
            throw new OutputException($failure->getMessage(), io: true, previous: $failure);
        }

        // Once committed, never roll back a subset just because cleanup failed.
        $retained = [];
        foreach ($saved as $backup) {
            if (!self::remove($backup)) {
                $retained[] = $backup;
            }
        }
        if ($retained !== []) {
            throw new OutputException('Published files but could not remove backups:', io: true, details: $retained);
        }
    }

    /** @param array<string,string> $staged Destination => temporary path. */
    private static function stage(string $path, string $tmp, string $contents, array &$staged): void
    {
        $stream = @fopen($tmp, 'xb');
        if ($stream === false) {
            throw new OutputException("Cannot stage file: {$path}", io: true);
        }
        // Only files we created belong to this publication. Apply permissions before writing
        // any bytes, including for a temporary file alongside a private report.
        $staged[$path] = $tmp;
        try {
            if (is_file($path)) {
                $mode = @fileperms($path);
                if ($mode === false || !@chmod($tmp, $mode & 0777)) {
                    throw new OutputException("Cannot preserve permissions for: {$path}", io: true);
                }
            }
            $written = @fwrite($stream, $contents);
        } finally {
            $closed = @fclose($stream);
        }
        if (!$closed || $written !== strlen($contents)) {
            throw new OutputException("Incomplete staged file: {$path}", io: true);
        }
    }

    private static function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new OutputException("Cannot move file from {$from} to {$to}", io: true);
        }
    }

    /**
     * @param array<string,string> $installed Destination => new contents.
     * @param array<string,string> $saved Destination => backup path.
     * @param array<string,string> $staged Destination => temporary path.
     * @return list<string> All outstanding recovery steps, one path per message.
     */
    private static function rollback(array $installed, array $saved, array $staged): array
    {
        $failed = [];
        foreach (array_reverse($installed, true) as $path => $contents) {
            if (!self::remove($path, $contents)) {
                $failed[] = "Cannot remove installed file: {$path}";
            }
        }
        foreach ($saved as $path => $backup) {
            if (!self::restore($backup, $path)) {
                $failed[] = "Cannot restore: {$path}";
                $failed[] = "Backup: {$backup}";
            }
        }
        foreach ($staged as $tmp) {
            if (!self::remove($tmp)) {
                $failed[] = "Cannot remove staged file: {$tmp}";
            }
        }
        return $failed;
    }

    private static function restore(string $backup, string $path): bool
    {
        try {
            return !OutputDirectory::exists($path) && @rename($backup, $path);
        } catch (\Throwable) {
            // A throwing error handler must not prevent other restorations.
            return false;
        }
    }

    private static function remove(string $path, ?string $installed = null): bool
    {
        try {
            // Only a failed publication pays for rechecking what it installed.
            if ($installed !== null) {
                if (!OutputDirectory::exists($path)) {
                    return true;
                }
                if (OutputDirectory::hash($path) !== hash('sha256', $installed)) {
                    return false;
                }
            }
            return @unlink($path);
        } catch (\Throwable) {
            return false;
        }
    }
}
