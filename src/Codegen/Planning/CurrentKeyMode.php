<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

enum CurrentKeyMode: string
{
    case STABLE = 'stable';
    case GUARDED = 'guarded';
    case REQUIRES_RECOVERY = 'requires_recovery';
}
