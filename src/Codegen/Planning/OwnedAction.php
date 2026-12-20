<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Detaching children may use either UPDATE or DELETE. */
enum OwnedAction
{
    case Insert;
    case Update;
    case Delete;
    case Detach;
}
