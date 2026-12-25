<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\Tree;

final class Node
{
    public int $id;
    public ?self $parent;
}
