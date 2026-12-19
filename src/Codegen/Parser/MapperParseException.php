<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

final class MapperParseException extends \RuntimeException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?string $statementId = null,
        public readonly ?string $statementProfile = null,
        ?int $xmlLine = null,
        public readonly ?string $fragmentId = null,
    ) {
        $this->description = $message;
        parent::__construct($message . ($xmlLine > 0 ? " (XML line {$xmlLine})" : ''), $code, $previous);
    }

    /** The line in merged XML may differ from the location in the source file. */
    public readonly string $description;

    public function inFile(string $path): self
    {
        return new self(
            $path . ': ' . $this->getMessage(), previous: $this, statementId: $this->statementId,
            statementProfile: $this->statementProfile, fragmentId: $this->fragmentId,
        );
    }

    public function inFragment(string $id): self
    {
        return $this->fragmentId !== null ? $this : new self(
            $this->description . " in <sql id=\"{$id}\">", previous: $this, fragmentId: $id,
        );
    }
}
