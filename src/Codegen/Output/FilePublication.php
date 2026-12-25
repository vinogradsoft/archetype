<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

/** @internal Stage and install a checked set, with an optional final report on its own filesystem. */
final readonly class FilePublication
{
    public function __construct(private PublicationPaths $paths)
    {
    }

    /**
     * @param array<string,string> $writes Destination => contents, in installation order.
     * @param array<string,array{string,string}> $backups Destination => [backup path, previous SHA-256].
     * @param array{path:string,contents:string,previous:?string}|null $last
     * @return list<string> Backups retained after commit.
     */
    public function publish(?string $stage, array $writes, array $backups, ?array $last = null): array
    {
        $staged = $saved = $installed = [];
        try {
            foreach ($writes as $path => $contents) {
                $tmp = $stage . DIRECTORY_SEPARATOR . 'new-' . count($staged);
                $this->stage($path, $tmp, $contents, $staged);
            }
            if ($last !== null) {
                // Exclusive creation also coordinates report-only writers. The final
                // rename consumes the temporary file and releases the reservation.
                $path = $last['path'];
                $tmp = PublicationPaths::reportTemporary($path);
                $this->stage($path, $tmp, $last['contents'], $staged);
            }

            foreach ($backups as $path => [$backup, $hash]) {
                $this->paths->move($path, $backup, $hash);
                $saved[$path] = [$backup, $hash];
                $this->paths->checkDirectory(dirname($backup));
                $actual = $this->paths->hash($backup);
                if ($actual !== $hash) {
                    // An edit during rename belongs back at the original path, provided
                    // that the moved file is still the one we just inspected.
                    $saved[$path] = [$backup, $actual];
                    throw new OutputException("File changed during publication: {$path}");
                }
            }

            foreach ($writes as $path => $_) {
                [$tmp, $digest] = $staged[$path];
                $this->paths->move($tmp, $path, $digest);
                unset($staged[$path]);
                $installed[$path] = $digest;
            }
            if ($last !== null) {
                $path = $last['path'];
                [$tmp, $digest] = $staged[$path];
                $this->paths->move($tmp, $path, $digest, $last['previous']);
            }
        } catch (\Throwable $failure) {
            $failed = $this->rollback($installed, $saved, $staged);
            if ($failed !== []) {
                throw new OutputException(
                    'Incomplete rollback: ' . $failure->getMessage(),
                    io: true,
                    previous: $failure,
                    details: $failed,
                );
            }
            throw $failure;
        }

        // Committed. Nothing after the last rename can trigger a partial rollback.
        $retained = [];
        foreach ($saved as [$backup, $digest]) {
            if (!$this->paths->remove($backup, $digest)) {
                $retained[] = $backup;
            }
        }
        return $retained;
    }

    /** @param array<string,array{string,string}> $staged Destination => temporary path and digest. */
    private function stage(string $path, string $tmp, string $contents, array &$staged): void
    {
        $this->paths->checkDirectory(dirname($tmp));
        $stream = @fopen($tmp, 'xb');
        if ($stream === false) {
            throw new OutputException("Cannot stage file: {$path} (temporary file: {$tmp})", io: true);
        }
        $staged[$path] = [$tmp, hash('sha256', '')];
        try {
            $this->paths->opened($tmp, $stream, $path);
            $written = @fwrite($stream, $contents);
            if ($written !== false) {
                // Rollback may only remove the bytes we actually wrote, even on a short write.
                $staged[$path][1] = hash('sha256', $written === strlen($contents) ? $contents : substr($contents, 0, $written));
            }
        } finally {
            $closed = @fclose($stream);
        }
        if (!$closed || $written !== strlen($contents)) {
            throw new OutputException("Incomplete staged file: {$path}", io: true);
        }
    }

    /**
     * @param array<string,string> $installed Destination => installed SHA-256.
     * @param array<string,array{string,string}> $saved Destination => backup path and digest.
     * @param array<string,array{string,string}> $staged Destination => temporary path and digest.
     * @return list<string> All outstanding recovery steps, one path per message.
     */
    private function rollback(array $installed, array $saved, array $staged): array
    {
        $failed = [];
        foreach (array_reverse($installed, true) as $path => $digest) {
            if (!$this->paths->remove($path, $digest)) {
                $failed[] = "Cannot remove installed file: {$path}";
            }
        }
        foreach ($saved as $path => [$backup, $digest]) {
            try {
                $this->paths->move($backup, $path, $digest);
            } catch (\Throwable) {
                $failed[] = "Cannot restore: {$path}";
                $failed[] = "Backup: {$backup}";
            }
        }
        foreach ($staged as [$tmp, $digest]) {
            if (!$this->paths->remove($tmp, $digest)) {
                $failed[] = "Cannot remove staged file: {$tmp}";
            }
        }
        return $failed;
    }
}
