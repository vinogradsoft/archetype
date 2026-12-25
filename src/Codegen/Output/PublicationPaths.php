<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

use Archetype\Util\LocalPath;

/**
 * @internal One publication in a trusted build tree. Detect observable changes
 * to directories and files. PHP path operations cannot lock out a process
 * that can replace an ancestor between a check and the operation.
 */
final class PublicationPaths
{
    public const string CODEGEN_MANIFEST = '.archetype-codegen.json';
    public const string CODEGEN_STAGE = '.archetype-codegen.tmp';
    public const string XML_MANIFEST = '.archetype-xml-merge.json';
    public const string XML_STAGE = '.archetype-xml-merge.tmp';
    private const string REPORT_PREFIX = '.archetype-report-';

    /** @var array<string,array{real:string,dev:int,ino:int}> */
    private array $directories = [];
    /** @var array<array-key,bool> Directories we created, true for staging and its children. */
    private array $created = [];
    /** @var array<string,array{dev:int,ino:int,mode:int}> */
    private array $files = [];

    public static function exists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    public static function reportTemporary(string $path): string
    {
        $parent = rtrim(dirname($path), DIRECTORY_SEPARATOR);
        return $parent . DIRECTORY_SEPARATOR . self::REPORT_PREFIX . hash('sha256', strtolower(basename($path)));
    }

    /** User destinations, including custom writers, must leave both publishers' work areas alone. */
    public static function checkDestination(string $path): void
    {
        $reserved = [self::CODEGEN_MANIFEST, self::CODEGEN_STAGE, self::XML_MANIFEST, self::XML_STAGE];
        foreach (explode('/', strtolower(str_replace(DIRECTORY_SEPARATOR, '/', $path))) as $part) {
            if (in_array($part, $reserved, true) || (str_starts_with($part, self::REPORT_PREFIX)
                && preg_match('/^[0-9a-f]{64}\z/', substr($part, strlen(self::REPORT_PREFIX))) === 1)) {
                throw new OutputException("Reserved publication path: {$path}");
            }
        }
    }

    /** Select an existing prefix without creating anything, including on a dry run. */
    public function select(string $directory, bool $xml = false): string
    {
        clearstatcache(true);
        $dir = LocalPath::directoryEntry($directory);
        if ($xml && LocalPath::isAbsolute($directory) && dirname($directory) === $directory) {
            $dir = $directory;
        }
        if (!LocalPath::isLocal($directory) || !LocalPath::isLocal($dir) || str_contains($directory, '://')) {
            throw new OutputException("Unsafe output directory: {$directory}");
        }
        self::checkDestination($directory);
        $suffix = '';
        while (!self::exists($dir)) {
            $part = basename($dir);
            if ($part === '..' || $part === '.' || $part === '' || dirname($dir) === $dir) {
                throw new OutputException("Ambiguous output directory: {$dir}");
            }
            $suffix = DIRECTORY_SEPARATOR . $part . $suffix;
            $dir = dirname($dir);
        }
        // Codegen keeps the caller's spelling. XML writes through the canonical
        // prefix, so an alias above a missing XML root is resolved only once.
        if (is_link($dir) && (!$xml || $suffix === '')) {
            $kind = $xml ? 'XML export' : 'codegen output';
            throw new OutputException("Refusing a linked {$kind} directory: {$dir}");
        }
        $resolved = LocalPath::resolve($dir);
        if ($resolved === false || !is_dir($dir)) {
            throw new OutputException("Expected an output directory: {$dir}", io: $xml);
        }
        self::checkDestination($resolved);
        $this->remember($xml ? $resolved : $dir, $resolved);
        return $suffix === '' ? $resolved : rtrim($resolved, DIRECTORY_SEPARATOR) . $suffix;
    }

    /** Remember existing subdirectories as the plan examines them, including obsolete branches. */
    public function observe(string $dir): void
    {
        if (!isset($this->directories[$dir])) {
            $this->remember($dir, $this->child($dir));
        }
    }

    /** Make one component at a time. Concurrent first builds can share the root, never the lock. */
    public function ensure(string $dir, bool $temporary = false, bool $lock = false): void
    {
        if (!$lock && isset($this->directories[$dir])) {
            return;
        }
        $parent = dirname($dir);
        if ($parent === $dir) {
            throw new OutputException("Unselected publication directory: {$dir}");
        }
        $this->ensure($parent, $temporary);
        $this->checkDirectory($parent);
        try {
            $created = @mkdir($dir, $lock ? 0700 : 0775);
        } catch (\ErrorException $error) {
            // An error handler can throw even when another first build simply won mkdir.
            $created = false;
        }
        if (!$created) {
            clearstatcache(true);
            if ($lock || $temporary || !is_dir($dir) || is_link($dir)) {
                throw new OutputException(
                    "Cannot create output directory, check permissions or unfinished publication: {$dir}",
                    io: true,
                    previous: $error ?? null,
                );
            }
        }
        $this->checkDirectory($parent);
        $this->remember($dir, $this->child($dir));
        if ($created) {
            $this->created[$dir] = $temporary;
        }
    }

    public function checkDirectory(string $dir): void
    {
        $known = $this->directories[$dir] ?? null;
        if ($known === null || $this->directoryIdentity($dir, $known['real']) !== $known) {
            throw new OutputException("Publication directory changed: {$dir}", io: true);
        }
    }

    private function child(string $path): string
    {
        $parent = $this->directories[dirname($path)] ?? null;
        if ($parent === null) {
            throw new OutputException("Unselected publication parent: {$path}", io: true);
        }
        return rtrim($parent['real'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path);
    }

    private function remember(string $dir, string $resolved): void
    {
        $identity = $this->directoryIdentity($dir, $resolved);
        if (($this->directories[$dir] ?? $identity) !== $identity) {
            throw new OutputException("Publication directory changed: {$dir}", io: true);
        }
        $this->directories[$dir] = $identity;
    }

    /** @return array{real:string,dev:int,ino:int} */
    private function directoryIdentity(string $dir, string $resolved): array
    {
        // Clearing just the leaf leaves cached resolutions of its parents intact.
        clearstatcache(true);
        $stat = @lstat($dir);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || is_link($dir)
            || LocalPath::resolve($dir) !== $resolved) {
            throw new OutputException("Publication directory changed: {$dir}", io: true);
        }
        return ['real' => $resolved, 'dev' => $stat['dev'], 'ino' => $stat['ino']];
    }

    public function abort(\Throwable $failure): never
    {
        $retained = $this->release(false);
        if ($retained === [] && $failure instanceof OutputException) {
            throw $failure;
        }
        $messages = $failure instanceof OutputException ? $failure->messages : [$failure->getMessage()];
        foreach ($retained as $dir) {
            $messages[] = "Cannot remove directory: {$dir}";
        }
        throw new OutputException(
            $messages[0],
            io: $failure instanceof OutputException ? $failure->io : true,
            previous: $failure,
            details: array_slice($messages, 1),
        );
    }

    /**
     * @param list<string> $retained
     * @param array<string,true> $obsolete Parents of removed files, eligible only if empty.
     */
    public function finish(array $retained, array $obsolete = []): void
    {
        krsort($obsolete, SORT_STRING); // Children before parents, while we still hold the lock.
        $retained = array_values(array_unique([...$retained, ...$this->release(true, $obsolete)]));
        if ($retained !== []) {
            throw new OutputException('Published files but could not remove:', io: true, details: $retained);
        }
    }

    /**
     * @param array<string,true> $obsolete
     * @return list<string>
     */
    private function release(bool $published, array $obsolete = []): array
    {
        $retained = [];
        foreach ($obsolete + array_reverse($this->created, true) as $name => $removeAfterCommit) {
            if ($published && !$removeAfterCommit) {
                continue;
            }
            $dir = (string)$name; // A relative directory named "123" becomes an integer array key.
            try {
                $this->checkDirectory($dir);
                // Another writer can use a new parent, and surviving classes can share
                // an obsolete branch. A new empty directory may allow rmdir but no listing.
                $inspect = isset($obsolete[$dir]) || (!$removeAfterCommit && is_readable($dir));
                if ($inspect && (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS))->valid()) {
                    continue;
                }
                if (@rmdir($dir)) {
                    continue;
                }
            } catch (\Throwable) {
                // A throwing error handler must not hide the primary failure or prevent other cleanup.
            }
            $retained[] = $dir;
        }
        return $retained;
    }

    /** Check the named file and retain the identity observed when planning the replacement. */
    public function file(string $path): void
    {
        $identity = self::fileIdentity(@lstat($path), $path);
        if (($this->files[$path] ?? $identity) !== $identity) {
            throw new OutputException("File changed during publication: {$path}");
        }
        $this->files[$path] = $identity;
    }

    /**
     * @param array{dev:int,ino:int,mode:int,nlink:int}|false $stat
     * @return array{dev:int,ino:int,mode:int}
     */
    private static function fileIdentity(array|false $stat, string $path, bool $opened = false): array
    {
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
            || (!$opened && is_link($path))) {
            throw new OutputException("Expected a regular, unlinked output file: {$path}", io: $opened);
        }
        return ['dev' => $stat['dev'], 'ino' => $stat['ino'], 'mode' => $stat['mode'] & 0777];
    }

    public function hash(string $path): string
    {
        $this->file($path);
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new OutputException("Cannot read output file: {$path}", io: true);
        }
        return $hash;
    }

    /** @param resource $stream */
    public function opened(string $tmp, $stream, string $target): void
    {
        $this->files[$tmp] = self::fileIdentity(fstat($stream), $tmp, opened: true);
        $this->checkDirectory(dirname($tmp));
        $this->file($tmp);
        $mode = $this->files[$target]['mode'] ?? null;
        if ($mode !== null && $mode !== $this->files[$tmp]['mode']) {
            if (!@chmod($tmp, $mode)) {
                throw new OutputException("Cannot preserve permissions for: {$tmp}", io: true);
            }
            $this->files[$tmp]['mode'] = $mode;
            clearstatcache(true);
            $this->file($tmp);
        }
    }

    public function move(string $from, string $to, string $digest, ?string $replace = null): void
    {
        $this->verify($from, $digest);
        if ($replace !== null) {
            $this->verify($to, $replace);
        } else {
            $this->checkDirectory(dirname($to));
            if (self::exists($to)) {
                throw new OutputException("Unexpected file during publication: {$to}");
            }
        }
        if ($this->files[$from]['dev'] !== $this->directories[dirname($to)]['dev']) {
            throw new OutputException("Cannot move file across filesystems: {$from} to {$to}", io: true);
        }
        if (!@rename($from, $to)) {
            throw new OutputException("Cannot move file from {$from} to {$to}", io: true);
        }
        $this->files[$to] = $this->files[$from];
        unset($this->files[$from]);
    }

    public function remove(string $path, string $digest): bool
    {
        try {
            $this->verify($path, $digest);
            return @unlink($path);
        } catch (\Throwable) {
            return false;
        }
    }

    private function verify(string $path, string $digest): void
    {
        $this->checkDirectory(dirname($path));
        if (!isset($this->files[$path])) {
            throw new OutputException("Unverified publication file: {$path}");
        }
        if ($this->hash($path) !== $digest) {
            throw new OutputException("File changed during publication: {$path}");
        }
    }
}
