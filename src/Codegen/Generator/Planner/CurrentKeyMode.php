<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

enum CurrentKeyMode: string
{
    case STABLE = 'stable';
    case GUARDED = 'guarded';
    case UNAVAILABLE = 'unavailable';
}
