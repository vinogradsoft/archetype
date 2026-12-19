<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\FieldAssignments;
use Archetype\Codegen\Analysis\SqlTree;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlFragments;
use Archetype\Database\SqlDialect;

/**
 * @internal
 * @phpstan-import-type FieldPart from FieldAssignments
 * @phpstan-import-type FieldUpdate from FieldSetPlan
 */
final class FieldSetPlanner
{
    /** @param SqlNode[] $nodes */
    public static function plan(
        StatementIr $statement,
        ParameterBindingPlan $bindings,
        array $nodes,
        SqlDialect $dialect,
    ): ?FieldSetPlan {
        if ($statement->getTextSubstitution() !== null || ($bindings->inputs['fields']->type->name ?? null) !== 'array') {
            return null;
        }
        if ($statement->getKind() === StatementIr::KIND_UPDATE && count($nodes) === 3) {
            $update = self::update($nodes, $dialect);
            if ($update !== null) {
                return new FieldSetPlan($update, []);
            }
        }
        // A foreach may shadow fields or one of the values bound by the assignment.
        $clauses = [];
        foreach (SqlTree::nodes($nodes, enterLoops: false) as $node) {
            if ($node instanceof SqlSetNode && ($parts = FieldAssignments::parts($node)) !== null) {
                $clauses[] = [$node, $parts];
            }
        }
        return $clauses === [] ? null : new FieldSetPlan(null, $clauses);
    }

    /** @return array<string, true>|null Fixed field keys of a single, unconditional SET. */
    public static function assignmentKeys(StatementIr $statement): ?array
    {
        if ($statement->getTextSubstitution() !== null) {
            return null;
        }
        $keys = null;
        foreach ($statement->getSqlNodes() ?? [] as $node) {
            if ($node instanceof SqlTextNode || $node instanceof SqlWhereNode) {
                continue;
            }
            if (!$node instanceof SqlSetNode || $keys !== null) {
                return null;
            }
            $parts = FieldAssignments::parts($node);
            if ($parts === null) {
                return null;
            }
            $keys = array_fill_keys(array_column($parts, 'field'), true);
        }
        return $keys;
    }

    /**
     * Fold a static UPDATE around one conditional SET. Every selection of fields must
     * produce the same bytes and binding order as concatenating the original fragments.
     *
     * @param SqlNode[] $nodes
     * @return FieldUpdate|null
     */
    private static function update(array $nodes, SqlDialect $dialect): ?array
    {
        [$head, $set, $tail] = array_values($nodes);
        if (!$head instanceof SqlTextNode || !$set instanceof SqlSetNode || !$tail instanceof SqlTextNode
            || $head->getTextParams() !== [] || $tail->getTextParams() !== []) {
            return null;
        }
        // A quoted span may cross a dynamic boundary. Only fold independent fragments.
        if (strpbrk($head->getSql(), "'\"`\0") !== false || rtrim($head->getSql()) === $head->getSql()
            || ltrim($tail->getSql()) === $tail->getSql()) {
            return null;
        }
        $parts = FieldAssignments::parts($set);
        if ($parts === null) {
            return null;
        }

        $padding = null;
        foreach ($parts as $i => $part) {
            $raw = $part['sql'];
            $edges = [ltrim($raw) !== $raw, rtrim($raw) !== $raw];
            $padding ??= $edges;
            if ($padding !== $edges || str_contains($raw, '/*') || strpbrk($raw, "'\"`\0") !== false) {
                return null;
            }
            $sql = SqlFragments::normalizeSql($raw, $dialect->lexerMode());
            if (str_ends_with($sql, ',')) {
                $sql = substr($sql, 0, -1);
            } elseif ($i !== array_key_last($parts)) {
                return null;
            }
            if ($sql === '' || trim($sql, ', ') !== $sql) {
                return null;
            }
            $parts[$i]['sql'] = $sql;
        }
        $separator = in_array(true, $padding, true) ? ', ' : ',';
        $head = new SqlTextNode(SqlFragments::normalizeSql($head->getSql(), $dialect->lexerMode()), $head->getParams());
        $tail = new SqlTextNode(SqlFragments::normalizeSql($tail->getSql(), $dialect->lexerMode()), $tail->getParams());
        if ($head->getSql() === '' || $tail->getSql() === '') {
            return null;
        }
        return compact('head', 'parts', 'separator', 'tail');
    }
}
