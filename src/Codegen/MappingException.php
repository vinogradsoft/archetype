<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Ir\StatementIr;

final class MappingException extends \RuntimeException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?string $statementId = null,
        public readonly ?string $statementProfile = null,
        public readonly ?int $xmlLine = null,
        public readonly ?string $fragmentId = null,
        public readonly ?string $definitionKind = null,
        public readonly ?string $definitionId = null,
        public readonly int $lineOffset = 0,
        public readonly ?string $definitionProperty = null,
    ) {
        $this->description = $message;
        parent::__construct($message . ($xmlLine > 0 ? " (XML line {$xmlLine})" : ''), $code, $previous);
    }

    /** The line in merged XML may differ from the location in the source file. */
    public readonly string $description;

    public function inFile(string $path): self
    {
        return new self(
            $path . ': ' . $this->description, previous: $this, statementId: $this->statementId, xmlLine: $this->xmlLine,
            statementProfile: $this->statementProfile, fragmentId: $this->fragmentId,
            definitionKind: $this->definitionKind, definitionId: $this->definitionId, lineOffset: $this->lineOffset,
            definitionProperty: $this->definitionProperty,
        );
    }

    public function inStatement(StatementIr $statement): self
    {
        return new self(
            $this->description, previous: $this, statementId: $statement->getId(),
            statementProfile: $statement->getProfile(), xmlLine: $this->xmlLine,
        );
    }

    public function inDefinition(string $kind, string $id, ?int $line = null, ?string $property = null): self
    {
        return new self(
            $this->description, previous: $this, xmlLine: $this->xmlLine ?? $line,
            definitionKind: $kind, definitionId: $id, definitionProperty: $property ?? $this->definitionProperty,
            lineOffset: $line !== null && $this->xmlLine !== null ? max(0, $this->xmlLine - $line) : 0,
        );
    }

    public function inFragment(string $id, ?int $line = null): self
    {
        return $this->fragmentId !== null ? $this : new self(
            $this->description . " in <sql id=\"{$id}\">", previous: $this, xmlLine: $this->xmlLine ?? $line,
            fragmentId: $id, lineOffset: $line !== null && $this->xmlLine !== null ? max(0, $this->xmlLine - $line) : 0,
        );
    }
}
