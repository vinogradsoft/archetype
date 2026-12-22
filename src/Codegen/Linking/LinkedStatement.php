<?php
declare(strict_types=1);

namespace Archetype\Codegen\Linking;

use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Ir\CriteriaIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\ProjectionIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

/** @internal References for one selected statement. A null target means the option was omitted. */
final readonly class LinkedStatement
{
    /**
     * @param array<string, array{string, ?string}> $paths Original path => argument and member.
     * @param array{criteria?:string, projection?:string, pagination?:string} $modifiers
     * @param MapColumns<WriteMapIr>|null $writeMap
     */
    public function __construct(
        public StatementIr $statement,
        public array $paths,
        public array $modifiers,
        public ?ResultMapIr $resultMap = null,
        public ?MapColumns $writeMap = null,
        public ?CriteriaIr $criteria = null,
        public ?ProjectionIr $projection = null,
        public ?PaginationIr $pagination = null,
    ) {}
}
