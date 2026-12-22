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
     * @param list<SqlTextFragment> $fragments Dynamic text nodes with local keys or substitutions.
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
        public bool $requireWhere = false,
        public array $fragments = [],
        public ?SqlTextFragment $template = null,
    ) {}

    public function sameAs(self $other): bool
    {
        return self::sameParts((array)$this, (array)$other);
    }

    /**
     * The plans are acyclic. Compare independent nodes by class and fields, including private SQL text.
     * @param array<mixed> $left
     * @param array<mixed> $right
     */
    private static function sameParts(array $left, array $right): bool
    {
        if (array_keys($left) !== array_keys($right)) {
            return false;
        }
        foreach ($left as $key => $a) {
            $b = $right[$key];
            if ($a === $b) {
                continue;
            }
            if (is_object($a) && is_object($b) && $a::class === $b::class) {
                $a = (array)$a;
                $b = (array)$b;
                if ($a === $b) {
                    continue;
                }
            }
            if (!is_array($a) || !is_array($b) || !self::sameParts($a, $b)) {
                return false;
            }
        }
        return true;
    }

    public function isLiteral(): bool
    {
        return $this->nodes === null && $this->textParams === [] && $this->deferred === null && $this->filters === [];
    }
}
