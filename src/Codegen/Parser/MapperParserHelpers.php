<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Analysis\PhpNames;
use Archetype\Codegen\Ir\DuplicateDeclarationException;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingException;
use DOMElement;

trait MapperParserHelpers
{
    use PhpNames;

    private function elementError(
        DOMElement $node,
        string $message,
        ?string $property = null,
        ?DuplicateDeclarationException $previous = null,
    ): MappingException {
        return new MappingException(
            $message, previous: $previous, xmlLine: $node->getLineNo(),
            definitionProperty: $property, memberIndex: MapperXmlDocument::memberIndex($node),
        );
    }

    private function duplicateMember(
        DOMElement $node,
        string $id,
        string $property,
        DuplicateDeclarationException $error,
    ): MappingException {
        return $this->elementError($node, $error->getMessage() . " ({$id}.{$property})", $property, $error);
    }

    private function isNestedProperty(string $property): bool
    {
        return str_contains($property, '.') || str_contains($property, '[') || str_contains($property, ']');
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
     * @param string[] $allowed
     */
    private function assertAllowedAttributes(DOMElement $node, array $allowed): void
    {
        $set = array_fill_keys($allowed, true);
        foreach ($node->attributes ?? [] as $attr) {
            $name = $attr->nodeName;
            if (!isset($set[$name])
                && !$this->isIgnorableXmlAttribute($name, $attr->prefix ?? '', $attr->namespaceURI ?? '', $attr->localName ?? '')) {
                throw $this->elementError($node, "Unsupported attribute '{$name}' in <{$node->nodeName}>");
            }
        }
    }

    /** @param list<string> $allowed */
    private function assertLeaf(DOMElement $node, array $allowed): void
    {
        $this->assertAllowedAttributes($node, $allowed);
        foreach ($node->childNodes as $child) {
            if (!MapperXmlDocument::isFormatting($child)) {
                throw new MappingException(
                    "<{$node->tagName}> must be empty except for whitespace and XML comments",
                    xmlLine: $child->getLineNo(),
                );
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
            throw $this->elementError($node, "Missing required attribute '{$name}' in <{$node->nodeName}>");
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
            throw $this->elementError($node, "Attribute '{$name}' is empty in <{$node->nodeName}>");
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
        throw $this->elementError($node, "Invalid boolean value for attribute '{$name}' in <{$node->nodeName}>");
    }

    private function parsePositiveIntAttribute(DOMElement $node, string $name): ?int
    {
        $raw = $this->readOptionalNonEmptyAttribute($node, $name);
        if ($raw === null) {
            return null;
        }
        if (!ctype_digit($raw)) {
            throw $this->elementError($node, "Invalid integer value for attribute '{$name}' in <{$node->nodeName}>");
        }
        $value = (int)$raw;
        if ($value <= 0) {
            throw $this->elementError($node, "Attribute '{$name}' must be a positive integer in <{$node->nodeName}>");
        }
        return $value;
    }

    private function assertValidPhpClassName(string $value, string $context, string $name = 'type'): void
    {
        if (!$this->isValidClassName($value)) {
            throw new MappingException("Invalid {$name} '{$value}' in {$context}");
        }
        $normalized = ltrim($value, '\\');
        $parts = explode('\\', $normalized);
        $short = end($parts) ?: '';
        if ($short === '' || $this->isReservedPhpIdentifier($short)) {
            throw new MappingException("Invalid {$name} '{$value}' in {$context}");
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
            throw new MappingException("Unsupported {$context} readAccess '{$access}'");
        }
    }

    private function assertWriteAccess(string $access, string $context): void
    {
        $allowed = ['reflection', 'setter', 'mixed'];
        if (!in_array($access, $allowed, true)) {
            throw new MappingException("Unsupported {$context} writeAccess '{$access}'");
        }
    }

    private function assertAssignAccess(string $access, string $context): void
    {
        $allowed = ['reflection', 'setter'];
        if (!in_array($access, $allowed, true)) {
            throw new MappingException("Unsupported {$context} assign '{$access}'");
        }
    }

    private function assertConstructorMode(string $mode, string $context): void
    {
        $allowed = ['auto', 'explicit', 'none'];
        if (!in_array($mode, $allowed, true)) {
            throw new MappingException("Unsupported {$context} constructor '{$mode}'");
        }
    }

    private function normalizeResultMapCacheUsage(?string $raw, string $context): ?string
    {
        if ($raw === null) {
            return null;
        }

        $normalized = strtolower(str_replace(['-', ' '], '_', trim($raw)));
        if (str_starts_with($normalized, 'cache_')) {
            $normalized = substr($normalized, 6);
        }

        return match ($normalized) {
            ResultMapIr::CACHE_USAGE_READ_ONLY,
            ResultMapIr::CACHE_USAGE_NONSTRICT_READ_WRITE,
            ResultMapIr::CACHE_USAGE_READ_WRITE => $normalized,
            default => throw new MappingException(
                "Unsupported cacheUsage '{$raw}' in {$context}. Allowed: read_only, nonstrict_read_write, read_write."
            ),
        };
    }
}
