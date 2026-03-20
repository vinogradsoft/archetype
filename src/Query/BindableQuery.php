<?php
declare(strict_types=1);

namespace Archetype\Query;

interface BindableQuery extends \Stringable
{
    public function __toString(): string;

    /** @return array<string, mixed> */
    public function getBindParams(): array;
}
