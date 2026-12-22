<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** @internal Execute once per distinct owner key within each path, including null results. */
final readonly class DirectSelectPlan extends RelationLoad
{
    public const string MODE = 'select';
}
