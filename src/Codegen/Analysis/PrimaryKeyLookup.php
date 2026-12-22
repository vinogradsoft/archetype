<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

/** @internal One verified row source. Only primaryKey also permits a public identity hit. */
final readonly class PrimaryKeyLookup
{
    /**
     * @param array<string, string> $bindings Parameter to property in canonical identity order.
     * @param list<array{paramName:string, property:string, column:string, type:string}> $arguments In call order.
     * @param array<string, string>|null $columns Row key to physical column, null for SELECT *.
     * @param list<string> $required Row keys needed for hydration, including secondary reads.
     */
    public function __construct(
        public string $statementId,
        public string $mapId,
        public string $client,
        public ?string $profile,
        public bool $reuseIdentity,
        public array $bindings,
        public array $arguments,
        public string $table,
        public ?array $columns,
        public array $required,
    ) {}

    /** Resolve the output spelling at compile time. A star still requires a runtime presence check. */
    public function outputFor(string $physical, ?string $alias): ?string
    {
        if ($this->columns === null) {
            return $physical;
        }
        if ($alias !== null && ($this->columns[$alias] ?? null) === $physical) {
            return $alias;
        }
        $output = array_search($physical, $this->columns, true);
        return $output === false ? null : $output;
    }
}
