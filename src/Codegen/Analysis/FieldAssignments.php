<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Sql\SqlFragments;

/**
 * @internal The same direct fields tests drive SQL emission, graph policy and collection-key checks.
 * @phpstan-type FieldPart array{field: string, sql: string, params: string[]}
 */
final readonly class FieldAssignments
{
    /**
     * @param non-empty-list<FieldPart> $parts
     * @param list<SqlNode> $tail
     */
    private function __construct(public SqlTextNode $head, public array $parts, public array $tail) {}

    /** @param SqlNode[] $nodes */
    public static function update(array $nodes): ?self
    {
        $nodes = array_values($nodes);
        $head = $nodes[0] ?? null;
        $set = $nodes[1] ?? null;
        if (!$head instanceof SqlTextNode || $head->getTextParams() !== [] || !$set instanceof SqlSetNode) {
            return null;
        }
        $parts = self::parts($set);
        return $parts === null ? null : new self($head, $parts, array_slice($nodes, 2));
    }

    /** Only a literal tail can be folded into the UPDATE or used as a fixed predicate. */
    public function literalTail(): ?SqlTextNode
    {
        $tail = count($this->tail) === 1 ? $this->tail[0] : null;
        return $tail instanceof SqlTextNode && $tail->getTextParams() === [] ? $tail : null;
    }

    /** @return non-empty-list<FieldPart>|null */
    public static function parts(SqlSetNode $set): ?array
    {
        $parts = [];
        foreach ($set->getChildren() as $child) {
            if ($child instanceof SqlTextNode && trim($child->getSql()) === '') {
                continue;
            }
            if (!$child instanceof SqlIfNode) {
                return null;
            }
            $param = $child->getTest()->getDirectParam();
            if ($param === null || !str_starts_with($param, 'fields.')) {
                return null;
            }
            $field = substr($param, 7);
            if (str_contains($field, '.')) {
                return null;
            }

            $sql = '';
            $params = [];
            foreach ($child->getChildren() as $node) {
                if (!$node instanceof SqlTextNode || $node->getTextParams() !== []) {
                    return null;
                }
                $sql .= $node->getSql();
                array_push($params, ...$node->getParams());
            }
            $parts[] = ['field' => $field, 'sql' => $sql, 'params' => array_values(array_unique($params))];
        }
        foreach ($parts as $part) {
            if (SqlFragments::applySet($part['sql']) === '') {
                throw new \RuntimeException("Empty SET assignment for fields.{$part['field']}");
            }
        }
        return $parts !== [] ? $parts : null;
    }
}
