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
use Archetype\Codegen\Planning\CriteriaPlan;
use Archetype\Codegen\Planning\HydrationPlanner;
use Archetype\Codegen\Planning\InsertKeyPlanner;
use Archetype\Codegen\Planning\L2CollectionCacheContractValidator;
use Archetype\Codegen\Planning\L2CollectionCachePlanner;
use Archetype\Codegen\Planning\MapperCachePlan;
use Archetype\Codegen\Planning\MapperWritePlan;
use Archetype\Codegen\Planning\OutputNameValidator;
use Archetype\Codegen\Planning\ParameterBindingPlanner;
use Archetype\Codegen\Planning\PropertyPlanException;
use Archetype\Codegen\Planning\RelationPlanner;
use Archetype\Codegen\Planning\SqlPlanner;
use Archetype\Codegen\Planning\StatementPlanException;
use Archetype\Codegen\Planning\WriteOperationPlanner;
use Archetype\Codegen\Validation\MapperValidator;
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
        $linked = $this->linkAndValidate($draft, complete: true);
        try {
            return $this->plan($linked);
        } catch (PropertyPlanException $error) {
            throw $draft->locate(new MappingException(
                $error->getMessage(), previous: $error, definitionKind: $error->kind,
                definitionId: $error->id, definitionProperty: $error->property,
            ));
        } catch (StatementPlanException $error) {
            throw $draft->locate(new MappingException(
                $error->getMessage(), previous: $error,
                statementId: $error->statement->id, statementProfile: $error->statement->profile,
            ));
        } catch (MappingException $error) {
            throw $draft->locate($error);
        }
    }

    private function linkAndValidate(MapperDraft $draft, bool $complete): LinkedMapping
    {
        $draft->assertOpen();
        $mapper = $complete ? $draft->mapper : $draft->mapper->snapshot();
        try {
            $linked = (new MapperLinker())->link($mapper, $draft->dialect);
            (new MapperValidator())->validate($linked, requireAllMethods: $complete);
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
        foreach ($linked->statements as $id => $method) {
            $parameters[$id] = $planner->plan($method);
        }
        $collections = (new L2CollectionCachePlanner())->plan($linked);
        $cache = new MapperCachePlan($mapper, $linked->features->queryRegions, $collections);
        $relations = new RelationPlanner($mapper, $linked->queries);
        (new OutputNameValidator())->validate($mapper, $linked->symbols, $relations->lazy, $cache);

        $mutations = new CollectionCacheMutationPlanner(new CollectionKeyResolver($parameters));
        $direct = new L2CollectionCacheContractValidator($mutations);
        $statements = [];
        foreach ($linked->statements as $id => $method) {
            $statement = $method->statement;
            $bindings = $parameters[$id];
            $sql = SqlPlanner::forStatement($statement, $bindings, $target);
            $statements[$id] = $statement->kind === StatementIr::KIND_SELECT
                ? new CompiledSelect(
                    $method, $bindings, $sql, $linked->features, $relations->forStatement($method),
                )
                : new CompiledDml(
                    $method, $bindings, $sql, $linked->graph, $cache,
                    InsertKeyPlanner::forStatement($mapper, $method),
                    $direct->forStatement($mapper, $statement, $collections),
                );
        }
        $operations = (new WriteOperationPlanner($mutations))->plan($linked, $collections);
        $writes = new MapperWritePlan($linked->graph, $operations);
        return new CompiledMapping(
            $mapper, $target, $linked->symbols, $statements, CriteriaPlan::forMapper($linked, $statements), $cache,
            $writes, $relations->lazy, HydrationPlanner::forMapper($mapper, $writes, $statements, $relations->lazy),
        );
    }

    /** Validate a partial input on an isolated snapshot. The original draft remains open for composition. */
    public function validateDraft(MapperDraft $draft): MapperIr
    {
        return $this->linkAndValidate($draft, complete: false)->mapper;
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
