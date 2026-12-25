<?php
declare(strict_types=1);

namespace Archetype\Cache;

use Archetype\Util\LocalPath;

/**
 * @internal Shared query revisions live outside the cache that can lose an invalidation.
 *
 * Each record is a tag and a random version. Writers append an intent before SQL and
 * hold a shared lock through commit. Readers may reuse a revision only if it is
 * the last record. Only an exclusive owner may append a new revision.
 */
final readonly class FileQueryRevisions implements QueryRevisions
{
    private const int RECORD_BYTES = 1 + 2 * RegionKeySpace::VERSION_BYTES;
    private const int COMPACT_AT = 64 * self::RECORD_BYTES;
    private string $prefix;
    private string $directory;

    public function __construct(string $directory, string $namespace)
    {
        $this->directory = LocalPath::directoryEntry($directory);
        if (!LocalPath::isAbsolute($directory) || !LocalPath::isAbsolute($this->directory)) {
            throw new \InvalidArgumentException('Expected an absolute local path for queryRevisionDirectory.');
        }
        $this->prefix = serialize(RegionKeySpace::requireNamespace($namespace));
    }

    #[\Override]
    public function current(string $region): ?string
    {
        $file = $this->open($region);
        try {
            if (!flock($file, LOCK_SH | LOCK_NB)) {
                return null;
            }
            $revision = $this->read($file, $this->size($file));
            if ($revision !== null) {
                return $revision;
            }
            // Do not wait for an open transaction. A reader may need its database locks.
            if (!flock($file, LOCK_EX | LOCK_NB)) {
                return null;
            }
            // Another reader may have published a revision during the lock upgrade.
            $size = $this->size($file);
            $revision = $this->read($file, $size);
            if ($revision !== null) {
                return $revision;
            }

            $compact = $size >= self::COMPACT_AT || $size % self::RECORD_BYTES !== 0;
            $revision = RegionKeySpace::newVersion();
            // A lost append exposes the durable intent again. Only replacing the log
            // requires a second sync before publishing a revision to cache readers.
            if (($compact && !ftruncate($file, 0))
                || fwrite($file, 'R' . $revision) !== self::RECORD_BYTES
                || !fflush($file) || ($compact && !fsync($file))) {
                throw new \RuntimeException('Cannot publish a shared query revision.');
            }
            return $revision;
        } finally {
            fclose($file);
        }
    }

    #[\Override]
    public function beginInvalidation(string $region): \Closure
    {
        $file = $this->open($region);
        if (!flock($file, LOCK_SH)) {
            throw new \RuntimeException('Cannot lock a shared query revision.');
        }
        $size = $this->size($file);
        // No reader can create the first revision while this lock is held.
        // A region that has never been cached needs no durable write.
        if ($size === 0) {
            return static function (bool $committed) use ($file): void {
                fclose($file);
            };
        }
        $intent = '!' . RegionKeySpace::newVersion();
        // Beyond the last possible revision and two intents, even a rollback
        // cannot restore a clean tail. Bound the file for write-only regions.
        if (($size <= self::COMPACT_AT + self::RECORD_BYTES && fwrite($file, $intent) !== self::RECORD_BYTES)
            || !fdatasync($file)) {
            throw new \RuntimeException('Cannot record shared query invalidation before executing SQL.');
        }

        return function (bool $committed) use ($file, $intent, $size): void {
            try {
                if (!$committed) {
                    $this->rollback($file, $intent, $size);
                }
            } finally {
                fclose($file);
            }
        };
    }

    /**
     * @param resource $file
     * @param int<0, max> $offset
     */
    private function rollback($file, string $intent, int $offset): void
    {
        if ($offset > self::COMPACT_AT || !flock($file, LOCK_EX | LOCK_NB)) {
            return;
        }
        // An upgrade may have let another writer in. Only remove our own tail.
        // Leaving a dirty region behind costs a miss, never a stale hit.
        if ($this->size($file) === $offset + self::RECORD_BYTES
            && fseek($file, $offset) === 0 && fread($file, self::RECORD_BYTES) === $intent) {
            ftruncate($file, $offset);
        }
    }

    /** @param resource $file */
    private function read($file, int $size): ?string
    {
        if ($size === 0 || $size > self::COMPACT_AT || $size % self::RECORD_BYTES !== 0
            || fseek($file, $size - self::RECORD_BYTES) !== 0) {
            return null;
        }
        $data = fread($file, self::RECORD_BYTES);
        if ($data === false || strlen($data) !== self::RECORD_BYTES || $data[0] !== 'R'
            || strspn($data, '0123456789abcdef', 1) !== self::RECORD_BYTES - 1) {
            return null;
        }
        return substr($data, 1);
    }

    /**
     * @param resource $file
     * @return int<0, max>
     */
    private function size($file): int
    {
        $stat = fstat($file);
        if ($stat === false || $stat['size'] < 0) {
            throw new \RuntimeException('Cannot inspect a shared query revision.');
        }
        return $stat['size'];
    }

    /** @return resource */
    private function open(string $key)
    {
        clearstatcache(true, $this->directory);
        $directory = @lstat($this->directory);
        if ($directory === false || ($directory['mode'] & 0170000) !== 0040000) {
            throw new \RuntimeException('Shared query revision directory is unavailable.');
        }
        if (!function_exists('posix_geteuid') || $directory['uid'] !== posix_geteuid()
            || ($directory['mode'] & 0022) !== 0) {
            throw new \RuntimeException('Expected a private query revision directory owned by the current user.');
        }
        $path = $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $this->prefix . RegionKeySpace::requireName($key)) . '.revision';
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Expected a regular, unlinked query revision file.');
        }
        $file = @fopen($path, 'a+be');
        if ($file === false) {
            throw new \RuntimeException('Cannot open the shared query revision file.');
        }
        // Opening for append preserves concurrent writers. Verify the name again before any I/O.
        $stat = fstat($file);
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if ($stat === false || $entry === false
            || ($stat['mode'] & 0170000) !== 0100000 || ($entry['mode'] & 0170000) !== 0100000
            || $stat['nlink'] !== 1 || $entry['nlink'] !== 1
            || $stat['uid'] !== $directory['uid'] || $entry['uid'] !== $directory['uid']
            || $stat['dev'] !== $entry['dev'] || $stat['ino'] !== $entry['ino']) {
            fclose($file);
            throw new \RuntimeException('Expected a private regular query revision file.');
        }
        // a+ may have created the file. Use the actual permissions in both
        // views without changing the process umask or repairing files in place.
        if ((($stat['mode'] | $entry['mode']) & 0022) !== 0) {
            fclose($file);
            throw new \RuntimeException('Query revision file allows group or other writes. Check permissions and the service umask.');
        }
        return $file;
    }
}
