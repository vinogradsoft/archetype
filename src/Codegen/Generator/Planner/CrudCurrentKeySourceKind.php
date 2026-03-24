<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

enum CrudCurrentKeySourceKind: string
{
    /** Raw scalar param: $sourceParam */
    case SCALAR_PARAM = 'scalar_param';

    /** ResultMap object read: renderResultMapObjectReadExpr($sourceParam, property) */
    case RESULT_MAP_OBJECT_READ = 'result_map_read';

    /** WriteMap object read: renderWriteMapObjectReadExpr($sourceParam, property) */
    case WRITE_MAP_OBJECT_READ = 'write_map_read';
}
