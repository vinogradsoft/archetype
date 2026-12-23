<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

use Archetype\Codegen\Ir\Sql\InputSource;

/** @internal Unique SQL inputs in encounter order, before resolving method arguments. */
final readonly class SqlInputsIr
{
    /**
     * @param list<string> $params
     * @param list<string> $textParams
     * @param list<string> $testParams
     * @param array<string, array<string, ?string>> $foreachCollections Collection => item path => member, or null for a whole item.
     * @param array<int, array<string, InputSource>> $localInputs Foreach scope => referenced local paths.
     * @param list<string> $bindNames
     * @param list<string> $bindParams
     * @param array<int, array<string, true>> $repeated Paths used more than once per argument (0) or foreach item.
     */
    public function __construct(
        public array $params = [],
        public array $textParams = [],
        public array $testParams = [],
        public array $foreachCollections = [],
        public array $localInputs = [],
        public array $bindNames = [],
        public array $bindParams = [],
        public bool $hasText = false,
        public array $repeated = [],
    ) {}
}
