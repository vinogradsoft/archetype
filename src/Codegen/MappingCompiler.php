<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperDraft;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Mapper;

/** Compile one complete mapping. Input discovery, output files and live DB checks belong to the caller. */
final class MappingCompiler
{
    public function __construct(
        private readonly MapperXmlParser $xml = new MapperXmlParser(),
        private readonly AttributeParser $attributes = new AttributeParser(),
    ) {}

    public function compileXml(
        string $xml,
        ?string $interface = null,
        ?string $profile = null,
        ?string $fetchProfile = null,
        ?Mapper $hybrid = null,
    ): MapperIr {
        $draft = $this->xml->parseDraft($xml, $interface, $interface !== null, $profile, $fetchProfile);
        if ($hybrid !== null) {
            $this->attributes->collectInto(
                $draft,
                $interface ?? throw new \InvalidArgumentException('A hybrid mapping requires an interface'),
                $hybrid->client,
            );
        }
        return $this->finish($draft);
    }

    public function compileAttributes(string $interface): MapperIr
    {
        return $this->finish($this->attributes->parseDraft($interface));
    }

    private function finish(MapperDraft $draft): MapperIr
    {
        $mapper = $draft->validate();
        // Partial parsing is useful to tools and modules. A repository must implement every method.
        $mapper->repositoryStatements();
        $mapper->seal();
        return $mapper;
    }
}
