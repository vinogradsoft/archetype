<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal */
enum LinkAction
{
    case ReadAndValidate;
    case UnlinkByOwner;
    case Link;
}
