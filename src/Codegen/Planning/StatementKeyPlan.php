<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/**
 * @internal Ordered sources for a collection key, identity or primary-key lookup.
 * @phpstan-type Source array{sourceKind: KeySourceKind, sourceParam: string|GraphArgument::ENTITY, property: ?string, writePath?: MappedPath}
 */
final readonly class StatementKeyPlan
{
    /** @param list<array{paramName: string, sourceKind: KeySourceKind, sourceParam: string|GraphArgument::ENTITY, property: ?string, writePath?: MappedPath}> $paramSources */
    public function __construct(public array $paramSources, public ?LookupOldKeyPlan $lookup = null) {}

    /** Bind an existing identity in the lookup method's parameter order. */
    public function forLookup(LookupOldKeyPlan $lookup): self
    {
        $byColumn = array_column($this->paramSources, null, 'paramName');
        $arguments = [];
        foreach ($lookup->source->arguments as $argument) {
            $arguments[] = ['paramName' => $argument['paramName']] + $byColumn[$argument['column']];
        }
        return new self($arguments, $lookup);
    }

    /**
     * @param array<string, string> $properties In call order, keyed by parameter name.
     * @param string|GraphArgument::ENTITY $parameter An item parameter or the graph entity.
     */
    public static function forEntity(
        array $properties,
        ?LookupOldKeyPlan $lookup = null,
        string|GraphArgument $parameter = GraphArgument::ENTITY,
    ): self {
        $sources = [];
        foreach ($properties as $name => $property) {
            $sources[] = [
                'paramName' => $name, 'sourceKind' => KeySourceKind::RESULT_MAP_OBJECT_READ,
                'sourceParam' => $parameter, 'property' => $property,
            ];
        }
        return new self($sources, $lookup);
    }
}
