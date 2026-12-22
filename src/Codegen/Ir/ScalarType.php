<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

/** @internal Scalar targets shared by field casts and SELECT results. */
enum ScalarType: string
{
    case Int = 'int';
    case Float = 'float';
    case String = 'string';
    case Bool = 'bool';
}
