<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal Read policy for one step of a SQL input path. */
enum PropertyReadKind: string
{
    case Property = 'property';
    case Getter = 'getter';
    case Reflection = 'reflection';
    case ArrayKey = 'array-key';
    case Dynamic = 'dynamic';
}
