<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class PropertyMapIr
{
    use SealableIr;

    public const string ACCESS_AUTO = 'auto';
    public const string ACCESS_GETTER = 'getter';
    public const string ACCESS_PROPERTY = 'property';
    public const string ACCESS_REFLECTION = 'reflection';
    public const string ACCESS_METHOD = 'method';

    /** @var array<string, PropertyMapFieldIr> */
    private array $properties = [];

    public function __construct(
        private readonly string $id,
        private readonly string $type,
        private readonly string $access
    ) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getAccess(): string
    {
        return $this->access;
    }

    public function addProperty(PropertyMapFieldIr $property): void
    {
        $this->assertMutable();
        $name = $property->getName();
        if (isset($this->properties[$name])) {
            throw new \RuntimeException("Duplicate property in propertyMap: {$name}");
        }
        $this->properties[$name] = $property;
    }

    public function getProperty(string $name): ?PropertyMapFieldIr
    {
        return $this->properties[$name] ?? null;
    }

    /**
     * @return array<string, PropertyMapFieldIr>
     */
    public function getProperties(): array
    {
        return $this->properties;
    }
}
