<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\Sql\SqlIfNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Sql\SqlFragments;

/**
 * @internal The same direct fields tests drive emitted SQL and collection-key checks.
 * @phpstan-type FieldPart array{field: string, sql: string, params: string[]}
 */
final class FieldAssignments
{
    /**
     * @param SqlNode[] $nodes
     * @return array{SqlTextNode, non-empty-list<FieldPart>, SqlTextNode}|null
     */
    public static function update(array $nodes): ?array
    {
        if (count($nodes) !== 3) {
            return null;
        }
        [$head, $set, $tail] = array_values($nodes);
        if (!$head instanceof SqlTextNode || !$set instanceof SqlSetNode || !$tail instanceof SqlTextNode
            || $head->getTextParams() !== [] || $tail->getTextParams() !== []) {
            return null;
        }
        $parts = self::parts($set);
        return $parts === null ? null : [$head, $parts, $tail];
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
