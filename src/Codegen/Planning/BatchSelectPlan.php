<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Analysis\SqlTree;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlScan;

/** @internal Group the returned rows by the same ordered columns used to collect owner keys. */
final readonly class BatchSelectPlan extends RelationLoad
{
    public const string MODE = 'batch';

    private const int BIND_LIMIT = 32766;
    private const int POSITION_CHUNK = 40;
    private const int COMPOUND_LIMIT = 500;

    public string $batchSelectId;
    public ?int $batchChunk;
    public bool $composite;
    public ?string $positionColumn;
    public string $description;

    public function __construct(RelationQuery $query, ?PropertyAssignment $backref)
    {
        parent::__construct($query, $backref);
        $this->batchSelectId = $query->batchSelect->id ?? throw new \LogicException('Missing batch select');
        $this->description = RelationQuery::key($query->parent, $query->relation) . " via {$this->batchSelectId}";
        $this->positionColumn = $query->relation->batchPositionColumn;
        $requested = $query->relation->getBatchChunk();
        $this->composite = count($this->columns) > 1;
        $this->batchChunk = match (true) {
            $this->positionColumn !== null => min($requested ?? self::POSITION_CHUNK, self::COMPOUND_LIMIT, self::parameterLimit($query)),
            $this->exactInteger => min($requested ?? PHP_INT_MAX, self::parameterLimit($query)),
            default => $requested,
        };
    }

    /**
     * Count occurrences, including repeated index markers in parallel loops.
     * Use the modern SQLite default as a portable ceiling below the server limits.
     */
    private static function parameterLimit(RelationQuery $query): int
    {
        $fixed = $perKey = 0;
        foreach (SqlTree::nodes($query->source->sqlNodes ?? [], enterLoops: false) as $node) {
            if ($node instanceof SqlTextNode) {
                $fixed += iterator_count(SqlLexer::scan($node->getSql(), SqlScan::Parameters));
            } elseif ($node instanceof SqlForeachNode) {
                foreach (SqlTree::textNodes($node->getChildren()) as $text) {
                    $perKey += iterator_count(SqlLexer::scan($text->getSql(), SqlScan::Parameters));
                }
            }
        }
        if ($fixed + $perKey > self::BIND_LIMIT) {
            throw new MappingException("Batch select '{$query->source->id}' exceeds the binding limit for one key");
        }
        return intdiv(self::BIND_LIMIT - $fixed, max(1, $perKey));
    }
}
