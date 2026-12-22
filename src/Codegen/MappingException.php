<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Ir\StatementIr;

final class MappingException extends \RuntimeException
{
    /**
     * @param int $definitionOccurrence One-based occurrence of the definition kind and ID.
     * @param ?int $memberIndex Zero-based position among the definition's descendant elements.
     */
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
        public readonly int $definitionOccurrence = 1,
        public readonly ?int $memberIndex = null,
        private readonly ?string $methodDescription = null,
    ) {
        $this->description = $message;
        parent::__construct($message . ($xmlLine > 0 ? " (XML line {$xmlLine})" : ''), $code, $previous);
    }

    /** The line in merged XML may differ from the location in the source file. */
    public readonly string $description;

    public static function unknownReference(StatementIr $statement, string $kind, string $id): self
    {
        $reason = "Unknown {$kind} id: {$id}";
        // An attribute gets the same reason qualified by Interface::method() at the input boundary.
        return new self("{$statement->kind} '{$statement->id}': {$reason}", methodDescription: $reason);
    }

    public function inFile(string $path): self
    {
        return new self(
            $path . ': ' . $this->description, previous: $this, statementId: $this->statementId, xmlLine: $this->xmlLine,
            statementProfile: $this->statementProfile, fragmentId: $this->fragmentId,
            definitionKind: $this->definitionKind, definitionId: $this->definitionId, lineOffset: $this->lineOffset,
            definitionProperty: $this->definitionProperty, definitionOccurrence: $this->definitionOccurrence,
            memberIndex: $this->memberIndex,
        );
    }

    public function inStatement(StatementIr $statement): self
    {
        return new self(
            $this->description, previous: $this, statementId: $statement->id,
            statementProfile: $statement->profile, xmlLine: $this->xmlLine,
            methodDescription: $this->methodDescription,
        );
    }

    /** A PHP method is the source even when its SQL was parsed through a temporary DOM. */
    public function inMethod(string $interface, string $method): self
    {
        return new self(
            "{$interface}::{$method}() " . ($this->methodDescription ?? $this->description), previous: $this,
            statementId: $method, statementProfile: $this->statementProfile,
        );
    }

    public function inDefinition(
        string $kind,
        string $id,
        ?int $line = null,
        ?string $property = null,
        int $occurrence = 1,
    ): self {
        return new self(
            $this->description, previous: $this, xmlLine: $this->xmlLine ?? $line,
            definitionKind: $kind, definitionId: $id, definitionProperty: $property ?? $this->definitionProperty,
            definitionOccurrence: $occurrence, memberIndex: $this->memberIndex,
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
