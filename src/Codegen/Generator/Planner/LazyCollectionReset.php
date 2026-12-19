<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

/** @internal Use the base implementation so a reset does not re-enter the loader. */
enum LazyCollectionReset
{
    case ExchangeArray;
    case Clear;
}
