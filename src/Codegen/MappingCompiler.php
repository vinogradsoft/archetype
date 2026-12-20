<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\Linking\MapperLinker;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperDraft;
use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Planning\CollectionCacheMutationPlanner;
use Archetype\Codegen\Planning\CollectionKeyResolver;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CompiledSelect;
use Archetype\Codegen\Planning\HydrationPlanner;
use Archetype\Codegen\Planning\InsertKeyPlanner;
use Archetype\Codegen\Planning\L2CollectionCacheContractValidator;
use Archetype\Codegen\Planning\L2CollectionCachePlanner;
use Archetype\Codegen\Planning\MapperCachePlan;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\ParameterBindingPlanner;
use Archetype\Codegen\Planning\PropertyPlanException;
use Archetype\Codegen\Planning\RelationPlanner;
use Archetype\Codegen\Planning\SqlPlanner;
use Archetype\Codegen\Planning\StatementPlanException;
use Archetype\Codegen\Planning\WriteOperationPlanner;
use Archetype\Codegen\Validation\MapperValidator;
use Archetype\Codegen\Validation\NameCollisionValidator;
use Archetype\Mapping\Mapper;
use Archetype\Sql\SqlDialect;

/** Compile one complete mapping. Input discovery, output files and live DB checks belong to the caller. */
final class MappingCompiler
{
    public function __construct(
        private readonly MapperXmlParser $xml = new MapperXmlParser(),
        private readonly AttributeParser $attributes = new AttributeParser(),
    ) {}

    public function compileFile(
        string $path,
        ?string $interface = null,
        ?string $profile = null,
        ?string $fetchProfile = null,
        ?Mapper $hybrid = null,
        ?SqlDialect $dialect = null,
    ): CompiledMapping {
        $xml = MapperXmlDocument::readFile($path);
        try {
            return $this->compileXml($xml, $interface, $profile, $fetchProfile, $hybrid, $dialect);
        } catch (MappingException $error) {
            throw $error->inFile($path);
        }
    }

    public function compileXml(
        string $xml,
        ?string $interface = null,
        ?string $profile = null,
        ?string $fetchProfile = null,
        ?Mapper $hybrid = null,
        ?SqlDialect $dialect = null,
    ): CompiledMapping {
        $draft = $this->xml->parseDraft($xml, $interface, $interface !== null, $profile, $fetchProfile, $dialect);
        if ($hybrid !== null) {
            $this->attributes->collectInto(
                $draft,
                $interface ?? throw new \InvalidArgumentException('A hybrid mapping requires an interface'),
                $hybrid->client,
            );
        }
        return $this->compileDraft($draft);
    }

    public function compileAttributes(string $interface, ?SqlDialect $dialect = null): CompiledMapping
    {
        return $this->compileDraft($this->attributes->parseDraft($interface, $dialect));
    }

    /** Takes ownership of the draft even when linking, validation or a later plan fails. */
    public function compileDraft(MapperDraft $draft): CompiledMapping
    {
        $draft->assertOpen();
        $linked = $this->check($draft, $draft->mapper);
        $linked->mapper->repositoryStatements();
        try {
            return $this->plan($linked);
        } catch (PropertyPlanException $error) {
            throw $draft->locate(new MappingException(
                $error->getMessage(), previous: $error, definitionKind: $error->kind,
                definitionId: $error->id, definitionProperty: $error->property,
            ));
        } catch (StatementPlanException $error) {
            throw $draft->locate((new MappingException($error->getMessage(), previous: $error))->inStatement($error->statement));
        } catch (MappingException $error) {
            throw $draft->locate($error);
        }
    }

    private function check(MapperDraft $draft, MapperIr $mapper): LinkedMapping
    {
        try {
            $linked = (new MapperLinker())->link($mapper, $draft->dialect);
            (new MapperValidator())->validate($linked);
            return $linked;
        } catch (MappingException $error) {
            throw $draft->locate($error);
        }
    }

    private function plan(LinkedMapping $linked): CompiledMapping
    {
        $mapper = $linked->mapper;
        $target = $linked->dialect;
        $planner = new ParameterBindingPlanner($mapper);
        $parameters = [];
        foreach ($mapper->getStatements() as $id => $statement) {
            $parameters[$id] = $planner->plan($statement, $linked->parameters[$id]);
        }
        $collections = (new L2CollectionCachePlanner())->plan($linked);
        $cache = new MapperCachePlan($mapper, $linked->features->queryRegions, $collections);
        $relations = new RelationPlanner($mapper, $linked->queries);
        (new NameCollisionValidator())->validateOutput($mapper, $linked->symbols, $relations->lazy, $cache);

        $mutations = new CollectionCacheMutationPlanner(new CollectionKeyResolver($parameters));
        $direct = new L2CollectionCacheContractValidator($mutations);
        $statements = [];
        foreach ($mapper->getStatements() as $id => $statement) {
            $bindings = $parameters[$id];
            $sql = SqlPlanner::forStatement($statement, $bindings, $target);
            $statements[$id] = $statement->getKind() === StatementIr::KIND_SELECT
                ? new CompiledSelect(
                    $statement, $bindings, $sql, $mapper, $linked->features, $relations->forStatement($statement),
                )
                : new CompiledDml(
                    $statement, $bindings, $sql, $mapper, $linked->graph, $cache,
                    InsertKeyPlanner::forStatement($mapper, $statement),
                    $direct->forStatement($mapper, $statement, $collections),
                );
        }
        $operations = (new WriteOperationPlanner($mutations))->plan($mapper, $linked->graph, $collections);
        $writes = new MapperWritePlan($linked->graph, $operations);
        return new CompiledMapping(
            $mapper, $target, $linked->symbols, $statements, $cache,
            $writes, $relations->lazy, HydrationPlanner::forMapper($mapper, $writes, $statements, $relations->lazy),
        );
    }

    /** Validate a partial input on an isolated snapshot. The original draft remains open for composition. */
    public function validateDraft(MapperDraft $draft): MapperIr
    {
        $draft->assertOpen();
        return $this->check($draft, $draft->mapper->snapshot())->mapper;
    }

    public function validateAttributes(string $interface): MapperIr
    {
        return $this->validateDraft($this->attributes->parseDraft($interface));
    }

    public function validateFile(
        string $path,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null
    ): MapperIr
    {
        $xml = MapperXmlDocument::readFile($path);
        try {
            return $this->validateXml($xml, $interfaceFqcn, $interfaceOverride, $profile, $fetchProfile);
        } catch (MappingException $error) {
            throw $error->inFile($path);
        }
    }

    public function validateXml(
        string $xml,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null
    ): MapperIr
    {
        $draft = $this->xml->parseDraft($xml, $interfaceFqcn, $interfaceOverride, $profile, $fetchProfile);
        return $this->validateDraft($draft);
    }
}
