<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\WriteEmbeddableIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\MappingException;
use DOMElement;

/** @internal */
final class WriteMapParser
{
    use MapperParserHelpers;

    public function parse(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'type', 'propertyMap']);
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id)) {
            throw new MappingException("Invalid writeMap id: {$id}");
        }
        $type = $this->requireAttribute($node, 'type');
        $this->assertValidPhpClassName($type, "writeMap '{$id}'", 'writeMap type');
        $propertyMapId = $this->readOptionalNonEmptyAttribute($node, 'propertyMap');

        $map = new WriteMapIr($id, $type, $propertyMapId);

        $seenProperties = [];
        $seenColumns = [];
        foreach (MapperXmlDocument::elements($node) as $child) {
            if ($child->nodeName === 'field') {
                $this->assertLeaf($child, ['property', 'column', 'write']);
                $property = $this->requireAttribute($child, 'property');
                $column = $this->requireAttribute($child, 'column');
                if (!$this->isValidIdentifier($property) || $this->isNestedProperty($property)) {
                    throw new MappingException("Invalid writeMap property '{$property}'");
                }
                if (!$this->isValidIdentifier($column)) {
                    throw new MappingException("Invalid writeMap column '{$column}'");
                }
                if (isset($seenProperties[$property])) {
                    throw $this->elementError($child, "Duplicate writeMap property '{$property}' in '{$id}'", $property);
                }
                if (isset($seenColumns[$column])) {
                    throw $this->elementError($child, "Duplicate writeMap column '{$column}' ({$id}.{$property})", $property);
                }
                $seenProperties[$property] = true;
                $seenColumns[$column] = true;

                $write = $this->readOptionalNonEmptyAttribute($child, 'write') ?? WriteFieldIr::WRITE_BOTH;
                if (!$this->isSupportedWriteMode($write)) {
                    throw new MappingException("Unsupported writeMap mode '{$write}'");
                }

                $map->addField(new WriteFieldIr($property, $column, $write));
                continue;
            }

            if ($child->nodeName === 'embeddable') {
                $this->assertLeaf($child, ['property', 'map', 'columnPrefix', 'write']);
                $property = $this->requireAttribute($child, 'property');
                if (!$this->isValidIdentifier($property) || $this->isNestedProperty($property)) {
                    throw new MappingException("Invalid writeMap property '{$property}'");
                }
                if (isset($seenProperties[$property])) {
                    throw $this->elementError($child, "Duplicate writeMap property '{$property}' in '{$id}'", $property);
                }
                $seenProperties[$property] = true;
                $mapId = $this->requireAttribute($child, 'map');
                $columnPrefix = $this->readOptionalAttribute($child, 'columnPrefix');
                $write = $this->readOptionalNonEmptyAttribute($child, 'write') ?? WriteFieldIr::WRITE_BOTH;
                if (!$this->isSupportedWriteMode($write)) {
                    throw new MappingException("Unsupported writeMap mode '{$write}'");
                }
                $map->addEmbeddable(new WriteEmbeddableIr($property, $mapId, $columnPrefix, $write));
                continue;
            }

            throw new MappingException("Unsupported tag in writeMap: <{$child->nodeName}>");
        }

        $mapper->addWriteMap($map);
    }

    private function isSupportedWriteMode(string $mode): bool
    {
        return in_array($mode, [
            WriteFieldIr::WRITE_INSERT,
            WriteFieldIr::WRITE_UPDATE,
            WriteFieldIr::WRITE_BOTH,
            WriteFieldIr::WRITE_NEVER,
        ], true);
    }
}
