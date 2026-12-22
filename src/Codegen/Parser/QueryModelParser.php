<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\CriteriaFieldIr;
use Archetype\Codegen\Ir\CriteriaIr;
use Archetype\Codegen\Ir\CriteriaSortIr;
use Archetype\Codegen\Ir\DuplicateDeclarationException;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationFieldIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\ProjectionAggregateIr;
use Archetype\Codegen\Ir\ProjectionFieldIr;
use Archetype\Codegen\Ir\ProjectionIr;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlIdentifiers;
use Archetype\Util\Identifier;
use DOMElement;

/** @internal */
final class QueryModelParser
{
    use MapperParserHelpers;

    private function queryClassId(DOMElement $node): string
    {
        $id = $this->requireAttribute($node, 'id');
        if (!Identifier::isValid($id) || $this->isReservedPhpIdentifier($id)) {
            throw new MappingException("Invalid {$node->nodeName} id: {$id}");
        }
        return $id;
    }

    public function parseCriteria(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'resultMap']);
        $id = $this->queryClassId($node);
        $resultMapId = $this->requireAttribute($node, 'resultMap');

        $criteria = new CriteriaIr($id, $resultMapId);
        foreach (MapperXmlDocument::elements($node) as $child) {
            if ($child->nodeName === 'field') {
                $this->assertLeaf($child, ['name', 'column', 'ops']);
                $name = $this->requireAttribute($child, 'name');
                if (!Identifier::isValid($name)) {
                    throw new MappingException("Invalid criteria field name: {$name}");
                }
                $column = $this->requireAttribute($child, 'column');
                $this->assertSqlIdentifier($column, "criteria '{$id}' field '{$name}'");
                $opsRaw = $this->requireAttribute($child, 'ops');
                $ops = array_filter(array_map('trim', explode(',', $opsRaw)), static fn(string $op): bool => $op !== '');
                if ($ops === []) {
                    throw new MappingException("criteria field '{$name}' requires ops");
                }
                $allowedOps = [
                    'eq', 'ne', 'gt', 'gte', 'lt', 'lte',
                    'like', 'in', 'between', 'isnull', 'isnotnull',
                ];
                $opsNormalized = [];
                foreach ($ops as $op) {
                    $op = strtolower($op);
                    if (!in_array($op, $allowedOps, true)) {
                        throw new MappingException("Unsupported criteria op '{$op}' for field '{$name}'");
                    }
                    if ($op === 'isnull') {
                        $opsNormalized[] = 'isNull';
                        continue;
                    }
                    if ($op === 'isnotnull') {
                        $opsNormalized[] = 'isNotNull';
                        continue;
                    }
                    $opsNormalized[] = $op;
                }
                $opsNormalized = array_values(array_unique($opsNormalized));
                try {
                    $criteria->addField(new CriteriaFieldIr($name, $column, $opsNormalized));
                } catch (DuplicateDeclarationException $error) {
                    throw $this->duplicateMember($child, $id, $name, $error);
                }
                continue;
            }
            if ($child->nodeName === 'sort') {
                $this->assertLeaf($child, ['name', 'column']);
                $name = $this->requireAttribute($child, 'name');
                if (!Identifier::isValid($name)) {
                    throw new MappingException("Invalid criteria sort name: {$name}");
                }
                $column = $this->requireAttribute($child, 'column');
                $this->assertSqlIdentifier($column, "criteria '{$id}' sort '{$name}'");
                try {
                    $criteria->addSort(new CriteriaSortIr($name, $column));
                } catch (DuplicateDeclarationException $error) {
                    throw $this->duplicateMember($child, $id, $name, $error);
                }
                continue;
            }
            throw new MappingException("Unsupported tag in criteria: <{$child->nodeName}>");
        }

        $mapper->addCriteria($criteria);
    }

    public function parseProjection(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'resultMap']);
        $id = $this->queryClassId($node);
        $resultMapId = $this->readOptionalNonEmptyAttribute($node, 'resultMap');

        $fields = $aggregates = [];
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $tag = $child->nodeName;
            if (!in_array($tag, ['field', 'count', 'sum', 'min', 'max', 'avg'], true)) {
                throw new MappingException("Unsupported tag in projection: <{$tag}>");
            }
            $this->assertLeaf($child, ['name', 'column']);
            $kind = $tag === 'field' ? 'field' : 'aggregate';
            $name = $this->requireAttribute($child, 'name');
            if (!Identifier::isValid($name)) {
                throw new MappingException("Invalid projection {$kind} name: {$name}");
            }
            if (isset($fields[$name]) || isset($aggregates[$name])) {
                throw $this->elementError($child, "Duplicate name '{$name}' in projection '{$id}'", $name);
            }
            $column = trim($this->requireAttribute($child, 'column'));
            if ($column === '') {
                throw new MappingException("projection {$kind} '{$name}' requires column");
            }
            $context = "projection '{$id}' {$kind} '{$name}'";
            if ($column === '*') {
                if ($tag !== 'count') {
                    throw new MappingException("{$context} only supports '*' in COUNT(*)");
                }
            } else {
                $this->assertSqlIdentifier($column, $context);
            }
            if ($tag === 'field') {
                $fields[$name] = new ProjectionFieldIr($name, $column);
            } else {
                $aggregates[$name] = new ProjectionAggregateIr($name, $tag, $column);
            }
        }
        if ($fields === [] && $aggregates === []) {
            throw new MappingException("projection '{$id}' requires at least one field or aggregate");
        }
        $mapper->addProjection(new ProjectionIr($id, $resultMapId, $fields, $aggregates));
    }

    public function parsePagination(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'mode']);
        $id = $this->queryClassId($node);
        $mode = $this->readOptionalNonEmptyAttribute($node, 'mode') ?? PaginationIr::MODE_OFFSET;
        $mode = strtolower($mode);
        if (!in_array($mode, [PaginationIr::MODE_OFFSET, PaginationIr::MODE_KEYSET], true)) {
            throw new MappingException("Unsupported pagination mode '{$mode}'");
        }
        $fields = $columns = [];

        foreach (MapperXmlDocument::elements($node) as $child) {
            if ($child->nodeName !== 'field') {
                throw new MappingException("Unsupported tag in pagination: <{$child->nodeName}>");
            }
            $this->assertLeaf($child, ['name', 'column', 'dir']);
            $name = $this->requireAttribute($child, 'name');
            if (!Identifier::isValid($name)) {
                throw new MappingException("Invalid pagination field name: {$name}");
            }
            if (isset($fields[$name])) {
                throw $this->elementError($child, "pagination '{$id}' has duplicate field name '{$name}'", $name);
            }
            $column = trim($this->requireAttribute($child, 'column'));
            if (isset($columns[$column])) {
                throw $this->elementError($child, "pagination '{$id}' has duplicate column '{$column}' for field '{$name}'", $name);
            }
            $columns[$column] = true;
            $this->assertSqlIdentifier($column, "pagination '{$id}' field '{$name}'");
            $dir = $this->readOptionalNonEmptyAttribute($child, 'dir') ?? PaginationFieldIr::DIR_ASC;
            $dir = strtoupper($dir);
            if (!in_array($dir, [PaginationFieldIr::DIR_ASC, PaginationFieldIr::DIR_DESC], true)) {
                throw new MappingException("Unsupported pagination dir '{$dir}' for field '{$name}'");
            }
            $fields[$name] = new PaginationFieldIr($name, $column, $dir);
        }

        if ($mode === PaginationIr::MODE_OFFSET && $fields !== []) {
            throw new MappingException("pagination '{$id}' with mode=offset must not define fields");
        }
        if ($mode === PaginationIr::MODE_KEYSET && $fields === []) {
            throw new MappingException("pagination '{$id}' with mode=keyset requires at least one <field>");
        }

        $mapper->addPagination(new PaginationIr($id, $mode, array_values($fields)));
    }

    private function assertSqlIdentifier(string $value, string $context, string $name = 'column'): void
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new MappingException("Invalid {$name} '{$value}' in {$context}");
        }

        // SQL fragments in these "safe overlays" must be identifiers (or safe identifier expressions),
        // not arbitrary SQL. Validate with the same allowlist as textSubstitution=identifier.
        try {
            SqlIdentifiers::identifier($trimmed);
        } catch (\RuntimeException $e) {
            throw new MappingException("Invalid {$name} '{$value}' in {$context}");
        }

        // Disallow lists / aliasing / ordering: this is a single column/expression slot.
        $len = strlen($trimmed);
        $depth = 0;
        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];
            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                $depth--;
                if ($depth < 0) {
                    throw new MappingException("Invalid {$name} '{$value}' in {$context}");
                }
                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            if ($ch === ',') {
                throw new MappingException("Invalid {$name} '{$value}' in {$context}");
            }
            if (ctype_space($ch)) {
                $j = $i;
                while ($j < $len && ctype_space($trimmed[$j])) {
                    $j++;
                }
                // Only allow whitespace between function name and '(' (SqlIdentifiers grammar allows this).
                if ($j < $len && $trimmed[$j] === '(') {
                    $i = $j - 1;
                    continue;
                }
                throw new MappingException("Invalid {$name} '{$value}' in {$context}");
            }
        }

        if ($depth !== 0) {
            throw new MappingException("Invalid {$name} '{$value}' in {$context}");
        }
    }
}
