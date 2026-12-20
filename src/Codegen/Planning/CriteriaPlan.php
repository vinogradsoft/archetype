<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\CriteriaIr;
use Archetype\Codegen\Linking\LinkedMapping;

/** @internal Row bounds and offset page types supported by one criteria declaration. */
final readonly class CriteriaPlan
{
    /** @param list<string> $pageTypes Unique types in selected statement order. */
    private function __construct(
        public CriteriaIr $criteria,
        public bool $canPage,
        public array $pageTypes,
    ) {}

    /**
     * @param array<string, CompiledSelect|CompiledDml> $statements
     * @return array<string, self> All declarations, including criteria with no selected statement.
     */
    public static function forMapper(LinkedMapping $linked, array $statements): array
    {
        $criteria = $linked->mapper->getCriteriaList();
        if ($criteria === []) {
            return [];
        }
        $pages = [];
        foreach ($statements as $statement) {
            if ($statement instanceof CompiledSelect && $statement->pageWithCriteria) {
                $pages[$statement->options->criteriaId][$statement->options->paginationId] = true;
            }
        }
        $plans = [];
        foreach ($criteria as $id => $definition) {
            $plans[$id] = new self(
                $definition, $linked->features->canPage($definition->getResultMapId()), array_keys($pages[$id] ?? []),
            );
        }
        return $plans;
    }
}
