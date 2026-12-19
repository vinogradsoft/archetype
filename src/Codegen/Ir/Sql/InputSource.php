<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir\Sql;

/** @internal A name may refer to a different input inside a foreach body. */
enum InputSource: string
{
    case Argument = 'argument';
    case Bind = 'bind';
    case Item = 'foreach-item';
    case Index = 'foreach-index';
    case BulkItem = 'bulk-item';
}
