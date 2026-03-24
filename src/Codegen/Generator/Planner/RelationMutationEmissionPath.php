<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

enum RelationMutationEmissionPath: string
{
    case OWNER_CURRENT = 'owner_current';
    case TARGET_CURRENT = 'target_current';
    case TARGET_LOOKUP = 'target_lookup';
}
