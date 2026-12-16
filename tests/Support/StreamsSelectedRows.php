<?php
declare(strict_types=1);

namespace Test\Support;

trait StreamsSelectedRows
{
    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null, bool $firstColumn = false): iterable
    {
        foreach ($this->select($query, $bindValues) as $row) {
            yield $firstColumn ? $row[array_key_first($row)] : $row;
        }
    }
}
