<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Php\PhpMethodSignature;

/** @internal Both the proxy and its mapper method consume this checked contract. */
final readonly class LazyRelationPlan extends RelationLoad
{
    public const string MODE = 'lazy';

    /** @param list<PhpMethodSignature> $methods */
    public function __construct(
        RelationQuery $query,
        ?PropertyAssignment $backref,
        public ResultMapIr $target,
        public string $baseClass,
        public string $proxyClass,
        public string $loaderMethod,
        public ?LazyCollectionReset $reset,
        public array $methods,
    ) {
        parent::__construct($query, $backref);
    }
}
