<?php
declare(strict_types=1);

namespace Archetype\Codegen;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\Linking\MapperLinker;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperDraft;
use Archetype\Codegen\Parser\MapperXmlFile;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Planning\CollectionCacheMutationPlanner;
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
use Archetype\Codegen\Planning\SingleRowUpdatePlanner;
use Archetype\Codegen\Planning\SqlPlanner;
use Archetype\Codegen\Planning\StatementPlanException;
use Archetype\Codegen\Planning\UpsertWritePlanner;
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
        $xml = MapperXmlFile::readFile($path);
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
                $hybrid,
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
        $cache = new MapperCachePlan($linked, $collections);
        $relations = new RelationPlanner($linked);
        (new OutputNameValidator())->validate($mapper, $linked->symbols, $relations->lazy, $cache);

        $mutations = new CollectionCacheMutationPlanner($linked, $parameters);
        $direct = new L2CollectionCacheContractValidator($linked, $mutations);
        $queries = $evictions = [];
        foreach ($linked->statements as $id => $method) {
            $queries[$id] = SqlPlanner::forStatement($method->statement, $parameters[$id], $target);
            $upsert = $method->statement->insert?->upsert;
            if ($upsert !== null) {
                $evictions[$id] = (new UpsertWritePlanner($linked, $method->statement, $upsert, $queries[$id]))->plan($collections);
            } elseif ($method->statement->kind !== StatementIr::KIND_SELECT) {
                $evictions[$id] = $direct->forStatement($method->statement, $collections);
            }
        }
        $updates = new SingleRowUpdatePlanner($linked, $parameters, $queries);
        $operations = (new WriteOperationPlanner($mutations, $updates, $queries))->plan($linked, $collections);
        $singleRows = [];
        foreach ($operations as $operation) {
            $update = $operation->update;
            if ($update?->singleRow !== null) {
                $singleRows[$update->steps[0]->statementId] = $update->singleRow;
            }
        }
        $statements = [];
        foreach ($linked->statements as $id => $method) {
            $statement = $method->statement;
            $bindings = $parameters[$id];
            $sql = $queries[$id];
            $statements[$id] = $statement->kind === StatementIr::KIND_SELECT
                ? new CompiledSelect(
                    $method, $bindings, $sql, $linked->features, $relations->forStatement($method),
                    $statement->select->lookup === null ? null : $linked->lookups[$statement->resultMapId],
                )
                : new CompiledDml(
                    $method, $bindings, $sql, $linked->graph, $cache,
                    InsertKeyPlanner::forStatement($mapper, $method),
                    $evictions[$id], $singleRows[$id] ?? null,
                );
        }
        $writes = new MapperWritePlan($linked->graph, $operations, $statements);
        return new CompiledMapping(
            $mapper, $target, $linked->symbols, $statements, CriteriaPlan::forMapper($linked, $statements), $cache,
            $writes, $relations->lazy, HydrationPlanner::forMapper($linked, $writes, $statements, $relations->lazy),
        );
    }

    /** Validate a partial input on an isolated snapshot. The original draft remains open for composition. */
    public function validateDraft(MapperDraft $draft): MapperIr
    {
        return $this->linkAndValidate($draft, complete: false)->mapper;
    }

    public function validateAttributes(string $interface, ?SqlDialect $dialect = null): MapperIr
    {
        return $this->validateDraft($this->attributes->parseDraft($interface, $dialect));
    }

    public function validateFile(
        string $path,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null,
        ?SqlDialect $dialect = null,
    ): MapperIr {
        $xml = MapperXmlFile::readFile($path);
        try {
            return $this->validateXml($xml, $interfaceFqcn, $interfaceOverride, $profile, $fetchProfile, $dialect);
        } catch (MappingException $error) {
            throw $error->inFile($path);
        }
    }

    public function validateXml(
        string $xml,
        ?string $interfaceFqcn = null,
        bool $interfaceOverride = false,
        ?string $profile = null,
        ?string $fetchProfile = null,
        ?SqlDialect $dialect = null,
    ): MapperIr {
        $draft = $this->xml->parseDraft($xml, $interfaceFqcn, $interfaceOverride, $profile, $fetchProfile, $dialect);
        return $this->validateDraft($draft);
    }
}
