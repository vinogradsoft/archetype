<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Preconditions between groups of child or link writes. */
enum CascadeGuard
{
    case RequireFullUpdateFields;
    case ReadOwnerKey;
    case CheckOwnerKey;
}
