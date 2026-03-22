<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

enum EvictionStrategy: string
{
    case CURRENT_ONLY = 'current_only';
    case DUAL_KEY = 'dual_key';
    case GUARDED_FALLBACK = 'guarded_fallback';
    case FAIL = 'fail';
}
