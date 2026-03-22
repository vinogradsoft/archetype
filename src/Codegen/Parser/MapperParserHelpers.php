<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use DOMElement;

trait MapperParserHelpers
{
    private function isNestedProperty(string $property): bool
    {
        return str_contains($property, '.') || str_contains($property, '[') || str_contains($property, ']');
    }

    private function isValidIdentifier(string $value): bool
    {
        return (bool)preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value);
    }

    private function isValidClassName(string $class): bool
    {
        $class = ltrim($class, '\\');
        $parts = explode('\\', $class);
        foreach ($parts as $part) {
            if ($part === '' || !$this->isValidIdentifier($part)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return string[]
     */
    private function resultMapIdColumns(ResultMapIr $map): array
    {
        $columns = [];
        foreach ($map->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                $columns[] = $field->getColumn();
            }
        }
        return $columns;
    }

    private function isBuiltinType(string $type): bool
    {
        return in_array($type, [
            'int',
            'float',
            'string',
            'bool',
            'array',
            'iterable',
            'mixed',
            'void',
            'object',
            'callable',
            'null',
        ], true);
    }

    private function isLocalParam(string $param, array $locals): bool
    {
        if (isset($locals[$param])) {
            return true;
        }
        $dotPos = strpos($param, '.');
        if ($dotPos === false) {
            return false;
        }
        $root = substr($param, 0, $dotPos);
        $kind = $locals[$root] ?? null;
        if ($kind === null) {
            return false;
        }
        if ($kind !== 'item') {
            throw new MapperParseException("Property paths are only allowed for foreach item: {$param}");
        }
        return true;
    }

    /**
     * @param string[] $allowed
     */
    private function assertAllowedAttributes(DOMElement $node, array $allowed): void
    {
        $set = array_fill_keys($allowed, true);
        foreach ($node->attributes ?? [] as $attr) {
            if ($this->isIgnorableXmlAttribute($attr->nodeName, $attr->prefix ?? '', $attr->namespaceURI ?? '', $attr->localName ?? '')) {
                continue;
            }
            if (!isset($set[$attr->nodeName])) {
                throw new MapperParseException("Unsupported attribute '{$attr->nodeName}' in <{$node->nodeName}>");
            }
        }
    }

    private function isIgnorableXmlAttribute(
        string $nodeName,
        string $prefix,
        string $namespaceUri,
        string $localName
    ): bool {
        if ($nodeName === 'xmlns' || $prefix === 'xmlns' || $namespaceUri === 'http://www.w3.org/2000/xmlns/') {
            return true;
        }
        if ($namespaceUri !== 'http://www.w3.org/2001/XMLSchema-instance') {
            return false;
        }

        return $localName === 'noNamespaceSchemaLocation' || $localName === 'schemaLocation';
    }

    private function requireAttribute(DOMElement $node, string $name): string
    {
        $value = $node->getAttribute($name);
        if ($value === '') {
            throw new MapperParseException("Missing required attribute '{$name}' in <{$node->nodeName}>");
        }
        return $value;
    }

    private function readOptionalAttribute(DOMElement $node, string $name): ?string
    {
        $value = $node->getAttribute($name);
        if ($value === '') {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private function readOptionalNonEmptyAttribute(DOMElement $node, string $name): ?string
    {
        if (!$node->hasAttribute($name)) {
            return null;
        }
        $value = trim($node->getAttribute($name));
        if ($value === '') {
            throw new MapperParseException("Attribute '{$name}' is empty in <{$node->nodeName}>");
        }
        return $value;
    }

    private function readOptionalBoolAttribute(DOMElement $node, string $name): ?bool
    {
        if (!$node->hasAttribute($name)) {
            return null;
        }
        $raw = $this->readOptionalNonEmptyAttribute($node, $name);
        if ($raw === null) {
            return null;
        }
        $value = strtolower($raw);
        if ($value === 'true' || $value === '1') {
            return true;
        }
        if ($value === 'false' || $value === '0') {
            return false;
        }
        throw new MapperParseException("Invalid boolean value for attribute '{$name}' in <{$node->nodeName}>");
    }

    private function parsePositiveIntAttribute(DOMElement $node, string $name): ?int
    {
        $raw = $this->readOptionalNonEmptyAttribute($node, $name);
        if ($raw === null) {
            return null;
        }
        if (!ctype_digit($raw)) {
            throw new MapperParseException("Invalid integer value for attribute '{$name}' in <{$node->nodeName}>");
        }
        $value = (int)$raw;
        if ($value <= 0) {
            throw new MapperParseException("Attribute '{$name}' must be a positive integer in <{$node->nodeName}>");
        }
        return $value;
    }

    private function assertValidPhpClassName(string $value, string $context, string $name = 'type'): void
    {
        if (!$this->isValidClassName($value)) {
            throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
        }
        $normalized = ltrim($value, '\\');
        $parts = explode('\\', $normalized);
        $short = end($parts) ?: '';
        if ($short === '' || $this->isReservedPhpIdentifier($short)) {
            throw new MapperParseException("Invalid {$name} '{$value}' in {$context}");
        }
    }

    private function isReservedPhpIdentifier(string $identifier): bool
    {
        $lower = strtolower($identifier);

        if ($this->isBuiltinType($lower)) {
            return true;
        }
        if (in_array($lower, ['self', 'parent', 'static', 'true', 'false', 'never'], true)) {
            return true;
        }

        $tokens = token_get_all('<?php ' . $identifier . ';');
        foreach ($tokens as $idx => $token) {
            if ($idx === 0) {
                continue;
            }
            if (is_array($token) && $token[0] === T_WHITESPACE) {
                continue;
            }
            return !is_array($token) || $token[0] !== T_STRING;
        }

        return false;
    }

    private function assertReadAccess(string $access, string $context): void
    {
        $allowed = ['reflection', 'getter', 'mixed'];
        if (!in_array($access, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} readAccess '{$access}'");
        }
    }

    private function assertWriteAccess(string $access, string $context): void
    {
        $allowed = ['reflection', 'setter', 'mixed'];
        if (!in_array($access, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} writeAccess '{$access}'");
        }
    }

    private function assertAssignAccess(string $access, string $context): void
    {
        $allowed = ['reflection', 'setter'];
        if (!in_array($access, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} assign '{$access}'");
        }
    }

    private function assertConstructorMode(string $mode, string $context): void
    {
        $allowed = ['auto', 'explicit', 'none'];
        if (!in_array($mode, $allowed, true)) {
            throw new MapperParseException("Unsupported {$context} constructor '{$mode}'");
        }
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }

    /** @return string[] */
    private function resultMapColumns(MapperIr $mapper, ResultMapIr $map): array
    {
        $columns = [];
        foreach ($map->getFields() as $field) {
            $columns[] = $field->getColumn();
        }
        foreach ($map->getEmbeddables() as $embeddable) {
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $columns[] = $prefix . $field->getColumn();
            }
        }
        return $columns;
    }

    /** @return string[] */
    private function resultMapIdProperties(ResultMapIr $map): array
    {
        $props = [];
        foreach ($map->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                $props[] = $field->getProperty();
            }
        }
        return $props;
    }

    /**
     * @return array{0:string, 1:?string}
     */
    private function splitPropertyPath(string $raw, string $context): array
    {
        $raw = trim($raw);
        $parts = explode('.', $raw);
        if (count($parts) > 2) {
            throw new MapperParseException("Property path is too deep for {$context}: {$raw}");
        }
        foreach ($parts as $part) {
            if ($part === '' || !$this->isValidIdentifier($part)) {
                throw new MapperParseException("Invalid {$context} parameter '{$raw}'");
            }
        }
        return [$parts[0], $parts[1] ?? null];
    }

    private function isAllowedForeachCollectionType(array $typeInfo): bool
    {
        $type = $typeInfo['type'];
        $builtin = $typeInfo['builtin'];

        if ($type === null) {
            return true;
        }
        if (!$builtin) {
            return false;
        }
        return in_array($type, ['array', 'iterable'], true);
    }

    private function isObjectParamType(array $typeInfo): bool
    {
        $type = $typeInfo['type'];
        if ($type === null) {
            return false;
        }
        if (!$typeInfo['builtin']) {
            return true;
        }
        return $type === 'object';
    }
}
