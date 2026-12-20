<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

/** What to do with a successful client result, including the source of a generated key. */
enum DmlResult: string
{
    case Void = 'void';
    case Raw = 'raw';
    case RowCount = 'rowCount';
    case Changed = 'changed';
    case LastInsertId = 'lastInsertId';
    case ParameterKey = 'parameterKey';
    case SelectKey = 'selectKey';
    case ReturningKey = 'returningKey';
    case Row = 'row';
    case Rows = 'rows';
    case Entity = 'entity';
    case Entities = 'entities';
    case Assign = 'assign';
}
