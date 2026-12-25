<?php
declare(strict_types=1);

namespace Archetype\Query;

use Archetype\Sql\SqlDialect;

interface BindableQuery extends \Stringable
{
    /** The dialect used to build this SQL, or null if the query has no fixed dialect. */
    public ?SqlDialect $dialect { get; }

    public function __toString(): string;

    /** @return array<string, mixed> */
    public function getBindParams(): array;
}
