<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PropertyMapFieldIr;
use Archetype\Codegen\Ir\PropertyMapIr;
use Archetype\Codegen\MappingException;
use DOMElement;

/** @internal */
final class FieldMappingParser
{
    use MapperParserHelpers;

    public function parseField(DOMElement $child, MapperIr $mapper, string $id, bool $embedded = false): FieldMapIr
    {
        $context = $embedded ? 'embeddableMap' : 'resultMap';
        $this->assertLeaf($child, [
            'property',
            'column',
            'converter',
            'cast',
            'secret',
            'readAccess',
            'writeAccess',
            'assign',
            'getter',
            'setter',
            ...($embedded ? ['required'] : ['dbType', 'nullable', 'default', 'generated']),
        ]);
        $property = $this->requireAttribute($child, 'property');
        $column = $this->requireAttribute($child, 'column');
        $converter = $this->readOptionalNonEmptyAttribute($child, 'converter');
        $cast = $this->readOptionalNonEmptyAttribute($child, 'cast');
        $secret = $this->readOptionalBoolAttribute($child, 'secret') ?? false;
        $converter = $this->resolveSecretConverter(
            $mapper,
            $converter,
            $secret,
            "{$context} field '{$property}'"
        );
        if ($converter !== null) {
            $this->assertValidPhpClassName($converter, "{$context} '{$id}' field '{$property}'", 'converter');
        }
        $fieldReadAccess = $this->readOptionalNonEmptyAttribute($child, 'readAccess');
        $fieldWriteAccess = $this->readOptionalNonEmptyAttribute($child, 'writeAccess');
        $fieldAssignAccess = $this->readOptionalNonEmptyAttribute($child, 'assign');
        if ($fieldAssignAccess !== null && $fieldWriteAccess !== null && $fieldAssignAccess !== $fieldWriteAccess) {
            throw new MappingException("Field '{$property}' has conflicting assign/writeAccess");
        }
        $fieldWriteAccess ??= $fieldAssignAccess;
        $getter = $this->readOptionalNonEmptyAttribute($child, 'getter');
        $setter = $this->readOptionalNonEmptyAttribute($child, 'setter');
        if ($getter !== null && !$this->isValidIdentifier($getter)) {
            throw new MappingException("Invalid getter '{$getter}' in {$context} '{$id}' field '{$property}'");
        }
        if ($setter !== null && !$this->isValidIdentifier($setter)) {
            throw new MappingException("Invalid setter '{$setter}' in {$context} '{$id}' field '{$property}'");
        }
        if ($fieldReadAccess !== null) {
            $this->assertReadAccess($fieldReadAccess, "field '{$property}'");
        }
        if ($fieldWriteAccess !== null) {
            $this->assertWriteAccess($fieldWriteAccess, "field '{$property}'");
        }
        if ($getter !== null && $fieldReadAccess !== 'getter') {
            throw new MappingException("field getter is only allowed with readAccess=\"getter\"");
        }
        if ($setter !== null && $fieldWriteAccess !== 'setter') {
            throw new MappingException("field setter is only allowed with writeAccess=\"setter\"");
        }
        if ($converter !== null && $cast !== null) {
            throw new MappingException("{$context} field cannot define both converter and cast");
        }
        if ($cast !== null && !$this->isSupportedCast($cast)) {
            throw new MappingException("Unsupported cast '{$cast}' in {$context}");
        }

        if ($this->isNestedProperty($property)) {
            throw new MappingException("Nested property paths are not allowed: {$property}");
        }
        if (!$this->isValidIdentifier($property)) {
            throw new MappingException("Invalid field property '{$property}' in {$context} '{$id}'");
        }

        return new FieldMapIr(
            $child->tagName,
            $property,
            $column,
            $converter,
            $cast,
            $fieldReadAccess,
            $fieldWriteAccess,
            $getter,
            $setter,
            $embedded && $this->readOptionalBoolAttribute($child, 'required'),
        );
    }

    public function parsePropertyMap(DOMElement $node, MapperIr $mapper): void
    {
        $this->assertAllowedAttributes($node, ['id', 'type', 'access']);
        $id = $this->requireAttribute($node, 'id');
        if (!$this->isValidIdentifier($id)) {
            throw new MappingException("Invalid propertyMap id: {$id}");
        }
        $type = $this->requireAttribute($node, 'type');
        $this->assertValidPhpClassName($type, "propertyMap '{$id}'", 'propertyMap type');
        $access = $this->readOptionalNonEmptyAttribute($node, 'access') ?? PropertyMapIr::ACCESS_AUTO;
        $this->assertPropertyAccess($access, 'propertyMap');

        $map = new PropertyMapIr($id, $type, $access);

        $seen = [];
        foreach (MapperXmlDocument::elements($node) as $child) {
            if ($child->nodeName !== 'property') {
                throw new MappingException("Unsupported tag in propertyMap: <{$child->nodeName}>");
            }
            $this->assertLeaf($child, ['name', 'access', 'method', 'converter', 'cast', 'secret']);
            $name = $this->requireAttribute($child, 'name');
            if (!$this->isValidIdentifier($name) || $this->isNestedProperty($name)) {
                throw new MappingException("Invalid property name '{$name}' in <propertyMap>");
            }
            if (isset($seen[$name])) {
                throw $this->elementError($child, "Duplicate property '{$name}' in <propertyMap> '{$id}'", $name);
            }
            $seen[$name] = true;

            $propAccess = $this->readOptionalNonEmptyAttribute($child, 'access');
            if ($propAccess !== null) {
                $this->assertPropertyAccess($propAccess, 'property');
            }
            $method = $this->readOptionalNonEmptyAttribute($child, 'method');
            if ($method !== null && !$this->isValidIdentifier($method)) {
                throw new MappingException("Invalid property method '{$method}' for '{$name}' in <propertyMap>");
            }
            if ($propAccess === PropertyMapIr::ACCESS_METHOD && $method === null) {
                throw new MappingException("property access=\"method\" requires method in <propertyMap>");
            }
            if ($propAccess !== PropertyMapIr::ACCESS_METHOD && $method !== null) {
                throw new MappingException("property method is only allowed with access=\"method\" in <propertyMap>");
            }
            $converter = $this->readOptionalNonEmptyAttribute($child, 'converter');
            $cast = $this->readOptionalNonEmptyAttribute($child, 'cast');
            $secret = $this->readOptionalBoolAttribute($child, 'secret') ?? false;
            $converter = $this->resolveSecretConverter(
                $mapper,
                $converter,
                $secret,
                "property '{$name}' in <propertyMap>"
            );
            if ($converter !== null) {
                $this->assertValidPhpClassName($converter, "property '{$name}' in <propertyMap>", 'converter');
            }
            if ($converter !== null && $cast !== null) {
                throw new MappingException("property cannot define both converter and cast in <propertyMap>");
            }
            if ($cast !== null && !$this->isSupportedCast($cast)) {
                throw new MappingException("Unsupported cast '{$cast}' in <propertyMap>");
            }

            $map->addProperty(new PropertyMapFieldIr($name, $propAccess, $method, $converter, $cast));
        }

        $mapper->addPropertyMap($map);
    }

    private function isSupportedCast(string $cast): bool
    {
        if (in_array($cast, ['int', 'float', 'string', 'bool'], true)) {
            return true;
        }
        if ($this->isStrictCast($cast)) {
            return true;
        }
        if (!str_starts_with($cast, 'class:') && !str_starts_with($cast, 'enum:')) {
            return false;
        }
        $spec = substr($cast, strpos($cast, ':') + 1);
        if ($spec === '') {
            return false;
        }
        $parts = explode('::', $spec, 2);
        $class = $parts[0];
        if (!$this->isValidClassName($class)) {
            return false;
        }
        $normalized = ltrim($class, '\\');
        $classParts = explode('\\', $normalized);
        $short = end($classParts) ?: '';
        if ($short === '' || $this->isReservedPhpIdentifier($short)) {
            return false;
        }
        if (isset($parts[1])) {
            $method = $parts[1];
            return $method !== '' && $this->isValidIdentifier($method);
        }
        return true;
    }

    private function isStrictCast(string $cast): bool
    {
        if (!str_starts_with($cast, 'strict:')) {
            return false;
        }
        $type = substr($cast, strlen('strict:'));
        return in_array($type, ['int', 'float', 'string', 'bool'], true);
    }

    private function assertPropertyAccess(string $access, string $context): void
    {
        $allowed = [
            PropertyMapIr::ACCESS_AUTO,
            PropertyMapIr::ACCESS_GETTER,
            PropertyMapIr::ACCESS_PROPERTY,
            PropertyMapIr::ACCESS_REFLECTION,
            PropertyMapIr::ACCESS_METHOD,
        ];
        if (!in_array($access, $allowed, true)) {
            throw new MappingException("Unsupported {$context} access '{$access}'");
        }
    }

    private function resolveSecretConverter(
        MapperIr $mapper,
        ?string $converter,
        bool $secret,
        string $context
    ): ?string {
        if (!$secret) {
            return $converter;
        }
        if ($converter !== null) {
            return $converter;
        }
        $policyConverter = $mapper->getSecretConverter();
        if ($policyConverter === null) {
            throw new MappingException(
                "secret=\"true\" requires mapper secretConverter for {$context}"
            );
        }
        return $policyConverter;
    }
}
