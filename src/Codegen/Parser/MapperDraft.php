<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\MappingException;
use Archetype\Schema\Ir\MapperSchemaIr;
use Archetype\Sql\SqlDialect;

/** @internal A partial mapping can refer to statements in a source that has not been read yet. */
final readonly class MapperDraft
{
    /**
     * @param array<string, array<string, int>> $definitions Map kind and ID in the source document.
     * @param array<string, array<string, MapMemberLocations>> $propertyLines Indexed by kind and map ID.
     * @param array<string, array<string, int>> $lines Statement and profile in the source document.
     */
    public function __construct(
        public MapperIr $mapper,
        public MapperSchemaIr $schema = new MapperSchemaIr(),
        private array $lines = [],
        public ?SqlDialect $dialect = null,
        private array $definitions = [],
        private array $propertyLines = [],
    ) {}

    public function assertOpen(): void
    {
        if ($this->mapper->isSealed()) {
            throw new \LogicException('This mapping draft has been consumed. Parse a new draft to compile again.');
        }
    }

    /** Attach coordinates only at the input boundary, including for a separately linked snapshot. */
    public function locate(MappingException $error): MappingException
    {
        $id = $error->statementId;
        $member = $error->memberIndex;
        $kind = $error->definitionKind;
        $definition = $error->definitionId;
        if ($id !== null) {
            $profile = $error->statementProfile;
            $line = $this->lines[$id][$profile ?? ''] ?? null;
            $interface = $this->mapper->getInterface();
            if ($line === null && $error->xmlLine === null && isset($interface->methods[$id])
                && $this->mapper->getStatement($id) !== null) {
                return $error->inMethod($interface->name, $id);
            }
            $offset = $error->lineOffset;
        } elseif ($kind !== null && $definition !== null) {
            $profile = $this->mapper->getProfile();
            $start = $this->definitions[$kind][$definition] ?? null;
            $locations = $this->propertyLines[$kind][$definition] ?? null;
            $member ??= $locations->indexes[$error->definitionProperty ?? ''] ?? null;
            $line = $member === null ? $start : ($locations->lines[$member] ?? $start);
            $offset = $start === null ? 0 : max(0, ($error->xmlLine ?? $line) - $start);
        } else {
            return $error;
        }
        return new MappingException(
            $error->description . ($profile === null ? '' : " (profile '{$profile}')"), previous: $error,
            statementId: $id, statementProfile: $profile, xmlLine: $error->xmlLine ?? $line,
            definitionKind: $kind, definitionId: $definition, lineOffset: $offset, definitionProperty: $error->definitionProperty,
            definitionOccurrence: $error->definitionOccurrence, memberIndex: $member,
        );
    }
}
