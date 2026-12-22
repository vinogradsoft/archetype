<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\MethodScope;
use Archetype\Codegen\Planning\MappedPath;

/** @internal Keep temporaries in the caller's scope and evaluate each getter once. */
final class MappedPathRenderer
{
    private int $next = 0;

    public function __construct(private readonly MappedStateRenderer $access, private readonly MethodScope $scope) {}

    public function render(MappedPath $path, string $object, bool $typeKnown = true): string
    {
        $value = $this->access->renderSegment($path, $object, $typeKnown);
        if ($path->leaf === null) {
            return $value;
        }
        $temp = $this->scope->fresh('__emb' . $this->next++);
        $child = $this->access->renderSegment($path->leaf, $temp, $typeKnown);
        return "(($temp = {$value}) === null ? null : {$child})";
    }
}
