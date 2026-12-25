<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Non-property arguments of a graph statement. */
enum GraphArgument
{
    case ENTITY;
    case FIELDS;
    case TENANT;
    case ACTOR;
}
