<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Schema\Ir\ColumnSchemaIr;
use Archetype\Schema\Ir\IndexSchemaIr;
use Archetype\Schema\Ir\TableSchemaIr;
use DOMElement;

/** @internal Schema declarations on a single resultMap, independent of object hydration. */
final class TableSchemaParser
{
    use MapperParserHelpers;

    public function parse(DOMElement $node, string $resultMapId): ?TableSchemaIr
    {
        $tableName = $this->readOptionalNonEmptyAttribute($node, 'table');
        if ($tableName === null) {
            return null;
        }

        $table = new TableSchemaIr($tableName);
        $pkColumns = [];
        $indexes = [];

        foreach ($node->childNodes as $child) {
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            /** @var DOMElement $child */
            $tag = $child->nodeName;

            if ($tag === FieldMapIr::KIND_ID || $tag === FieldMapIr::KIND_RESULT) {
                $column = $this->requireAttribute($child, 'column');
                $dbType = $this->readOptionalNonEmptyAttribute($child, 'dbType');
                if ($dbType === null) {
                    throw new MapperParseException(
                        "Field '{$column}' in resultMap '{$resultMapId}' requires dbType when table is declared"
                    );
                }
                $isId = $tag === FieldMapIr::KIND_ID;

                $rawNullable = $this->readOptionalNonEmptyAttribute($child, 'nullable');
                if ($rawNullable === null && !$isId) {
                    throw new MapperParseException(
                        "Field '{$column}' in resultMap '{$resultMapId}' requires nullable when table is declared"
                    );
                }
                $nullable = $isId && $rawNullable === null ? false : $this->parseBoolAttribute($rawNullable, 'nullable', $column, $resultMapId);

                $default = $this->readOptionalAttribute($child, 'default');
                $generated = ($this->readOptionalBoolAttribute($child, 'generated') ?? false);

                $table->addColumn(new ColumnSchemaIr(
                    $column,
                    $dbType,
                    $nullable,
                    $default !== null && $default !== '' ? $default : null,
                    $generated,
                    $isId,
                ));

                if ($isId) {
                    $pkColumns[] = $column;
                }
                continue;
            }

            if ($tag === 'index') {
                $this->assertAllowedAttributes($child, ['columns', 'unique', 'name']);
                $rawColumns = $this->requireAttribute($child, 'columns');
                $indexColumns = array_map('trim', explode(',', $rawColumns));
                if (in_array('', $indexColumns, true)) {
                    throw new MapperParseException("Empty index column in resultMap '{$resultMapId}'");
                }
                $unique = $this->readOptionalBoolAttribute($child, 'unique') ?? false;
                $indexName = $this->readOptionalNonEmptyAttribute($child, 'name');
                $indexes[] = new IndexSchemaIr($indexColumns, $unique, $indexName);
            }
        }

        // XML allows an index to precede the fields it names.
        foreach ($indexes as $index) {
            try {
                $table->addIndex($index);
            } catch (\RuntimeException $error) {
                throw new MapperParseException("Invalid index in resultMap '{$resultMapId}'. " . $error->getMessage(), 0, $error);
            }
        }

        if ($pkColumns !== []) {
            $table->setPrimaryKey($pkColumns);
        }

        return $table;
    }

    private function parseBoolAttribute(string $value, string $attrName, string $column, string $resultMapId): bool
    {
        if ($value === 'true') {
            return true;
        }
        if ($value === 'false') {
            return false;
        }
        throw new MapperParseException(
            "Invalid {$attrName} value '{$value}' on column '{$column}' in resultMap '{$resultMapId}', expected 'true' or 'false'"
        );
    }
}
