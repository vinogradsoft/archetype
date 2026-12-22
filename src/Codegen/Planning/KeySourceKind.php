<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

enum KeySourceKind: string
{
    /** Raw scalar param: $sourceParam */
    case SCALAR_PARAM = 'scalar_param';

    /** Read the linked path under the result map's access policy. */
    case RESULT_MAP_OBJECT_READ = 'result_map_read';

    /** Read raw state using the path stored in this key source. */
    case WRITE_MAP_OBJECT_READ = 'write_map_read';
}
