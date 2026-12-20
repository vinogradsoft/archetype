<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\Sql\SqlNode;

/** @internal SQL and the values it actually consumes, before rendering PHP expressions. */
final readonly class SqlVariant
{
    /**
     * @param array<string, string> $bindings SQL key => mapper input path. For a dynamic query these
     *     are the policy bindings. Conditional inputs stay on the corresponding text nodes.
     * @param string[] $textParams
     * @param SqlNode[]|null $nodes
     * @param list<string> $filters Filters that require the assembled SQL.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $lexerMode Rules still needed after specialization.
     */
    public function __construct(
        public string $sql,
        public array $bindings,
        public array $textParams = [],
        public ?array $nodes = null,
        public ?SqlPolicyPlan $deferred = null,
        public array $filters = [],
        public string $lexerMode = 'portable',
        public ?FieldSetPlan $fields = null,
        public bool $checkRawBoundaries = false,
    ) {}

    public function isLiteral(): bool
    {
        return $this->nodes === null && $this->textParams === [] && $this->deferred === null && $this->filters === [];
    }
}
