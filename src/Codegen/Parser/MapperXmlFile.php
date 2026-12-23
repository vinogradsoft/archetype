<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\MappingException;
use Archetype\Util\LocalPath;

/** @internal Bind bounded reads to a regular file. Retain only its signature between merge passes. */
final readonly class MapperXmlFile
{
    private int $device;
    private int $inode;
    private int $size;
    private ?string $digest;

    private function __construct(private string $path, private int $limit, bool $capture)
    {
        if (!LocalPath::isLocal($path)) {
            throw new MappingException('Expected a local XML file');
        }
        $stat = $this->metadata();
        $this->device = $stat['dev'];
        $this->inode = $stat['ino'];
        $this->size = $stat['size'];
        $this->digest = $capture ? $this->consume(hashOnly: true) : null;
    }

    /** Direct compiler input selects one file and needs no separate merge pass. */
    public static function readFile(string $path): string
    {
        $file = LocalPath::resolve($path);
        if ($file === false) {
            throw new MappingException("Failed to read XML file: {$path}");
        }
        return (new self($file, MapperXmlDocument::maxBytes(), capture: false))->read();
    }

    /** Merge input must already be canonical, including any resolved links within the selected root. */
    public static function capture(string $path, int $limit): self
    {
        return new self($path, $limit, capture: true);
    }

    public function read(): string
    {
        if ($this->digest !== null) {
            $this->checkIdentity();
        }
        $xml = $this->consume(hashOnly: false);
        if ($this->digest !== null && hash('sha256', $xml) !== $this->digest) {
            throw new MappingException("XML file changed after validation: {$this->path}");
        }
        return $xml;
    }

    private function consume(bool $hashOnly): string
    {
        $stream = @fopen($this->path, 'rb');
        if ($stream === false) {
            throw new MappingException("Failed to read XML file: {$this->path}");
        }
        try {
            $this->checkIdentity($stream);
            // One extra byte detects growth without allocating or reading the whole configured limit.
            $length = min($this->size, PHP_INT_MAX - 1) + 1;
            if ($hashOnly) {
                $hash = hash_init('sha256');
                $bytes = @hash_update_stream($hash, $stream, $length);
                $result = hash_final($hash);
            } else {
                $result = @stream_get_contents($stream, $length);
                if ($result === false) {
                    throw new MappingException("Failed to read XML file: {$this->path}");
                }
                $bytes = strlen($result);
            }
            $this->checkSize($bytes);
            if ($bytes !== $this->size) {
                throw new MappingException("Failed to read complete XML file: {$this->path}");
            }
            $this->checkIdentity();
            return $result;
        } finally {
            fclose($stream);
        }
    }

    /** @param resource|null $stream */
    private function checkIdentity($stream = null): void
    {
        $stat = $this->metadata($stream);
        if ($stat['dev'] !== $this->device || $stat['ino'] !== $this->inode || $stat['size'] !== $this->size) {
            throw new MappingException("XML file changed after validation: {$this->path}");
        }
    }

    /**
     * @param resource|null $stream
     * @return array{dev:int, ino:int, size:int}
     */
    private function metadata($stream = null): array
    {
        if ($stream === null) {
            clearstatcache(true, $this->path);
            if (LocalPath::resolve($this->path) !== $this->path) {
                throw new MappingException("XML file changed after validation: {$this->path}");
            }
            $stat = @stat($this->path);
        } else {
            $stat = @fstat($stream);
        }
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] < 0) {
            throw new MappingException("Failed to read XML file: {$this->path}");
        }
        $this->checkSize($stat['size']);
        return $stat;
    }

    private function checkSize(int $size): void
    {
        if ($size > $this->limit) {
            throw new MappingException("Mapper XML exceeds max size ({$size} bytes > {$this->limit} bytes): {$this->path}");
        }
    }
}
