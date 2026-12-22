<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Which raw row values produce a null embedded object before conversion. */
enum EmbeddedNullPolicy
{
    case Never;
    case All;
    case Any;
}
