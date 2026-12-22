<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** The values exposed to the caller, independent of how the client fetches rows. */
enum SelectResult: string
{
    case Value = 'value';
    case Values = 'values';
    case Rows = 'rows';
    case Entity = 'entity';
    case Entities = 'entities';

    public function isCollection(): bool
    {
        return match ($this) {
            self::Values, self::Rows, self::Entities => true,
            self::Value, self::Entity => false,
        };
    }
}
