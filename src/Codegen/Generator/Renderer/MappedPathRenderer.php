<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Null-safe reads for snapshots and direct DML. Evaluate every getter once. */
final class MappedPathRenderer
{
    private int $next = 0;

    public function __construct(
        private readonly GeneratorContext $context,
        private readonly MappedStateRenderer $access,
        private readonly MethodScope $scope,
    ) {}

    public function render(
        MapperIr $mapper,
        ResultMapIr|EmbeddableMapIr|null $map,
        string $object,
        string $path,
        bool $typeKnown = true,
    ): string {
        $parts = explode('.', $path, 2);
        $property = $parts[0];
        $value = $map === null
            ? $this->context->renderReflectionReadExpr($object, $property)
            : $this->access->renderMappedRead($map, $object, $property, $typeKnown);
        if (!isset($parts[1])) {
            return $value;
        }
        if ($map instanceof ResultMapIr) {
            $embedded = $map->findEmbeddable($property)
                ?? throw new \LogicException("Missing planned embeddable '{$property}'");
            $map = $mapper->getEmbeddableMap($embedded->getMapId())
                ?? throw new \LogicException("Missing planned embeddable map '{$embedded->getMapId()}'");
        }

        $temp = $this->scope->fresh('__emb' . $this->next++);
        $child = $this->render($mapper, $map, $temp, $parts[1], $typeKnown);
        return "(($temp = {$value}) === null ? null : {$child})";
    }
}
