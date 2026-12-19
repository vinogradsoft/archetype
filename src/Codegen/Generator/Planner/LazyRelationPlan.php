<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\PhpMethodSignature;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Both the proxy and its mapper method consume this checked contract. */
final readonly class LazyRelationPlan
{
    /** @param list<PhpMethodSignature> $methods */
    public function __construct(
        public RelationQuery $query,
        public ResultMapIr $target,
        public string $baseClass,
        public string $proxyClass,
        public string $loaderMethod,
        public ?LazyCollectionReset $reset,
        public array $methods,
    ) {}
}
