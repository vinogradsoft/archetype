<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\Tree;

interface TreeQueries
{
    public function item(int $id): ?Node;

    /** @return list<Node> */
    public function leaves(): array;
}
