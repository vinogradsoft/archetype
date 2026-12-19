<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Analysis\FieldAssignments;
use Archetype\Codegen\Generator\ParamContext;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;

/**
 * @internal
 * @phpstan-import-type FieldPart from FieldAssignments
 * @phpstan-type FieldUpdate array{head: SqlTextNode, parts: non-empty-list<FieldPart>, separator: string, tail: SqlTextNode}
 */
final class FieldSetPlanner
{
    /**
     * A fields mask tests key presence. Ignore indentation between the conditional entries.
     *
     * @return non-empty-list<FieldPart>|null
     */
    public static function parts(SqlSetNode $set, ParamContext $context): ?array
    {
        if (!isset($context->paramNameSet['fields']) || !$context->isArrayParam('fields')) {
            return null;
        }

        return FieldAssignments::parts($set);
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
     * @param \Archetype\Codegen\Ir\Sql\SqlNode[]|null $nodes
     * @return FieldUpdate|null
     */
    public static function update(StatementIr $statement, ParamContext $context, ?array $nodes = null): ?array
    {
        if ($statement->getKind() !== StatementIr::KIND_UPDATE || $statement->getTextSubstitution() !== null) {
            return null;
        }
        $nodes ??= $statement->getSqlNodes();
        if ($nodes === null || count($nodes) !== 3) {
            return null;
        }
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
        $parts = self::parts($set, $context);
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
            $sql = SqlHelper::normalizeSql($raw);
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
        $head = new SqlTextNode(SqlHelper::normalizeSql($head->getSql()), $head->getParams());
        $tail = new SqlTextNode(SqlHelper::normalizeSql($tail->getSql()), $tail->getParams());
        if ($head->getSql() === '' || $tail->getSql() === '') {
            return null;
        }
        return compact('head', 'parts', 'separator', 'tail');
    }
}
