<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlSetNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\StatementIr;

/** @internal */
final class OwnedBatchPlanner
{
    private const int DEFAULT_CHUNK = 1000;

    public static function plan(
        RelationMapIr $relation,
        RelationWriteTarget $target,
        OwnedAction $action,
        StatementIr $statement,
        UpdateFieldPlan $fields,
        string $method,
    ): OwnedBatchWriteStep {
        $keyed = $target->map->getIdProperties() !== [];
        $mask = $keyed && $action === OwnedAction::Update ? self::updateMask($statement, $target->map, $fields) : null;
        $snapshot = match (true) {
            !$keyed => SnapshotAction::NONE,
            $action === OwnedAction::Insert => SnapshotAction::REPLACE,
            $mask !== null => SnapshotAction::MERGE,
            default => SnapshotAction::EVICT,
        };
        return new OwnedBatchWriteStep(
            $relation, $target, $action, $statement->id, $method, $relation->getBatchChunk() ?? self::DEFAULT_CHUNK,
            $keyed && $statement->kind !== StatementIr::KIND_DELETE, $snapshot, $mask,
        );
    }

    /**
     * Only a direct CASE per ID assigns known child values. An arbitrary expression,
     * filter or conditional may change a different set of fields or skip some IDs.
     *
     * @return non-empty-array<string, true>|null Snapshot mask, or null to evict the affected entries.
     */
    private static function updateMask(StatementIr $statement, ResultMapIr $target, UpdateFieldPlan $plan): ?array
    {
        $nodes = array_filter(
            $statement->sqlNodes ?? [],
            static fn($node): bool => !$node instanceof SqlTextNode || trim($node->getSql()) !== ''
        );
        if (count($nodes) !== 4 || count($target->getIdColumns()) !== 1 || $statement->textSubstitution !== null) {
            return null;
        }
        [$head, $set, $where, $keys] = array_values($nodes);
        $column = preg_quote($target->getIdColumns()[0], '/');
        $id = $target->getIdProperties()[0];
        if (!$head instanceof SqlTextNode || preg_match('/^\s*UPDATE\s+[\w.]+\s*$/iD', $head->getSql()) !== 1
            || !$set instanceof SqlSetNode || !$where instanceof SqlTextNode
            || preg_match('/^\s*WHERE\s+' . $column . '\s+IN\s*$/iD', $where->getSql()) !== 1
            || !$keys instanceof SqlForeachNode || trim((string)$keys->getOpen()) !== '('
            || trim((string)$keys->getClose()) !== ')' || trim((string)$keys->getSeparator()) !== ','
            || self::body($keys) !== ':' . $keys->getItem() . '.' . $id) {
            return null;
        }

        $columns = [];
        foreach ($target->getFields() as $field) {
            if ($field->getKind() !== FieldMapIr::KIND_ID) {
                $columns[$field->getColumn()] = $field->getProperty();
            }
        }
        $parts = array_values($set->getChildren());
        $mask = [];
        $prefix = '';
        $i = 0;
        $count = count($parts);
        while ($i + 1 < $count) {
            $text = $parts[$i];
            $loop = $parts[$i + 1];
            if (!$text instanceof SqlTextNode || !$loop instanceof SqlForeachNode
                || $keys->getCollection() !== $loop->getCollection()
                || trim((string)$loop->getOpen() . $loop->getClose() . $loop->getSeparator()) !== ''
                || preg_match('/^\s*' . $prefix . '(\w+)\s*=\s*CASE\s+' . $column . '\s*$/iD', $text->getSql(), $match) !== 1) {
                return null;
            }
            $property = $columns[$match[1]] ?? null;
            $item = preg_quote(':' . $loop->getItem() . '.', '/');
            if ($property === null || preg_match(
                '/^(?i:WHEN)\s+' . $item . preg_quote($id, '/') . '\s+(?i:THEN)\s+' . $item . preg_quote($property, '/') . '$/D',
                self::body($loop)
            ) !== 1) {
                return null;
            }
            $key = array_search($property, $plan->properties, true);
            if ($key === false || isset($mask[$key])) {
                return null;
            }
            $mask[$key] = true;
            $prefix = 'END\s*,\s*';
            $i += 2;
        }
        $tail = $parts[$i] ?? null;
        return $mask !== [] && $tail instanceof SqlTextNode && preg_match('/^\s*END\s*,?\s*$/iD', $tail->getSql()) === 1
            ? $mask : null;
    }

    private static function body(SqlForeachNode $loop): string
    {
        $nodes = $loop->getChildren();
        return count($nodes) === 1 && $nodes[0] instanceof SqlTextNode ? trim($nodes[0]->getSql()) : '';
    }
}
