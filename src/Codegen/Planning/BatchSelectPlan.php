<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;

/** @internal Group the returned rows by the same ordered columns used to collect owner keys. */
final readonly class BatchSelectPlan extends RelationLoad
{
    public const string MODE = 'batch';

    public string $batchSelectId;
    public ?int $batchChunk;
    public bool $composite;

    public function __construct(RelationQuery $query, ?PropertyAssignment $backref)
    {
        parent::__construct($query, $backref);
        $this->batchSelectId = $query->batchSelect->id ?? throw new \LogicException('Missing batch select');
        $this->batchChunk = $query->relation->getBatchChunk();
        $this->composite = count($this->columns) > 1;
    }
}
