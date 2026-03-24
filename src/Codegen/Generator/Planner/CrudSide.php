<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

enum CrudSide: string
{
    case OWNER = 'owner';
    case TARGET = 'target';
}
