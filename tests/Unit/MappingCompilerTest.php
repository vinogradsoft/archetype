<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\CriteriaIr;
use Archetype\Codegen\Ir\DuplicateDeclarationException;
use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PropertyMapIr;
use Archetype\Codegen\Ir\SelectOptionsIr;
use Archetype\Codegen\Ir\SqlInputsIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\UpsertIr;
use Archetype\Codegen\Linking\MapperLinker;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperDraft;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Validation\MapperValidator;
use Archetype\Mapping\Mapper;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\Interfaces\HybridOrderRepository;
use Test\Support\Interfaces\ScalarReturnRepository;

interface OrderedBindings
{
    public function read(int $first, int $second): array;
}

final class MappingCompilerTest extends TestCase
{
    private const string XML = __DIR__ . '/../fixtures/xml/';

    public function testInvalidZeroIdIsDistinctFromMissingIdInDiagnostics(): void
    {
        foreach ([['id="0"', '0'], ['', '?']] as [$attribute, $expected]) {
            try {
                (new MapperXmlParser())->parseDraft(
                    '<mapper namespace="Weather"><select ' . $attribute . '>SELECT 1</select></mapper>'
                );
                self::fail('Expected an invalid statement id.');
            } catch (MappingException $error) {
                self::assertSame($expected, $error->statementId);
                self::assertStringContainsString('<select id="' . $expected . '">', $error->getMessage());
            }
        }
    }

    public function testLinkerNamesTheStatementBeforeInputLocationsAreAttached(): void
    {
        foreach ([
            'resultMap' => '<select id="read" profile="pg" resultMap="Unknown">SELECT id FROM station</select>',
            'criteria' => '<select id="read" profile="pg" resultMap="Station" criteria="Unknown">SELECT id FROM station</select>',
            'projection' => '<select id="read" profile="pg" projection="Unknown">SELECT /*projection*/ FROM station</select>',
            'pagination' => '<select id="read" profile="pg" resultMap="Station" pagination="Unknown">SELECT id FROM station</select>',
            'writeMap' => '<update id="read" profile="pg" writeMap="Unknown">UPDATE station SET id = 1</update>',
        ] as $reference => $statement) {
            $kind = $reference === 'writeMap' ? 'update' : 'select';
            $xml = <<<XML
<mapper namespace="Weather">
  <resultMap id="Station" type="Test\Support\WeatherStation"><id property="id" column="id"/></resultMap>
  {$statement}
</mapper>
XML;
            $draft = (new MapperXmlParser())->parseDraft($xml, profile: 'pg');
            try {
                (new MapperLinker())->link($draft->mapper);
                self::fail("Expected an unknown {$reference}.");
            } catch (MappingException $error) {
                self::assertSame('read', $error->statementId);
                self::assertSame('pg', $error->statementProfile);
                self::assertSame("{$kind} 'read': Unknown {$reference} id: Unknown", $error->getMessage());
            }
        }
    }

    public static function compositionSources(): iterable
    {
        yield 'explicit key recipient' => ['codegen/codegen-user-keyproperty-param.xml'];
        yield 'embedded write fields' => ['codegen/codegen-embeddable.xml'];
        yield 'embedded collection key' => ['codegen/codegen-post-select-collection-cache-embeddable-key.xml'];
        yield 'inferred write argument' => ['codegen/codegen-post-select-collection-cache-write-map-object-where.xml'];
        yield 'direct managed update' => ['codegen/codegen-managed-stations.xml'];
        yield 'masked managed update and collection cache' => ['codegen/codegen-post-select-collection-cache-graph-fields.xml'];
        yield 'shared identity and primary key' => ['codegen/codegen-sti-cache.xml'];
        yield 'default profile' => ['profile/profile-select.xml'];
        yield 'selected profile' => ['profile/profile-select.xml', 'pg'];
        yield 'upsert families' => ['codegen/codegen-bulk-upsert.xml'];
        yield 'upsert with managed state and collection cache' => ['codegen/codegen-collection-upsert.xml'];
        yield 'criteria' => ['codegen/codegen-criteria.xml'];
        yield 'criteria and offset page' => ['e2e/e2e-pessimistic-lock.xml'];
        yield 'keyset page' => ['codegen/codegen-pagination-keyset.xml'];
        yield 'fetch profile' => ['codegen/codegen-fetch-profile.xml', null, 'detail'];
        yield 'XML then attributes' => ['hybrid/hybrid-order-mapper.xml', null, null, HybridOrderRepository::class];
    }

    /** @dataProvider compositionSources */
    public function testRepeatedPartialChecksAndCompositionMatchDirectCompilation(
        string $file,
        ?string $profile = null,
        ?string $fetchProfile = null,
        ?string $interface = null,
    ): void {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $xml = file_get_contents(self::XML . $file);
        $direct = $compiler->compileXml(
            $xml, $interface, $profile, $fetchProfile, $interface === null ? null : new Mapper('App\HybridOrder'),
        );
        $draft = (new MapperXmlParser())->parseDraft($xml, $interface, $interface !== null, $profile, $fetchProfile);
        $before = serialize($draft);
        $snapshot = $compiler->validateDraft($draft);
        self::assertTrue($snapshot->isSealed());
        self::assertSame(serialize($snapshot), serialize($compiler->validateDraft($draft)));
        self::assertSame($before, serialize($draft));
        if ($interface !== null) {
            (new AttributeParser())->collectInto($draft, $interface);
            $compiler->validateDraft($draft);
        }
        $composed = $compiler->compileDraft($draft);
        self::assertSame($generator->generate($direct)->all(), $generator->generate($composed)->all());
        self::assertSame($draft->mapper, $composed->mapper);
        $this->assertConsumed($draft);
    }

    public static function relationPlans(): iterable
    {
        foreach ([
            'insert-order', 'insert-batch', 'update-batch', 'update-batch-no-self', 'delete-batch',
            'detach', 'detach-batch', 'link', 'orphan-removal', 'orphan-removal-batch', 'orphan-removal-by-owner',
        ] as $fixture) {
            yield $fixture => ["write-graph/write-graph-{$fixture}.xml"];
        }
        yield 'cached batches' => ['codegen/codegen-relation-update-batch-collection-cache.xml'];
        yield 'cached links' => ['codegen/codegen-relation-link-collection-cache.xml'];
    }

    /** @dataProvider relationPlans */
    public function testRelationsAddedAfterDraftValidationUseTheFinalGraph(string $file): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $xml = file_get_contents(self::XML . $file);
        $direct = $compiler->compileXml($xml);
        $draft = (new MapperXmlParser())->parseDraft(preg_replace('~<(?:collection|association)\b[^>]*/>~', '', $xml));
        $checked = $compiler->validateDraft($draft);
        foreach ($direct->mapper->getResultMaps() as $id => $map) {
            self::assertFalse($checked->getResultMap($id)->hasRelations());
            $owner = $draft->mapper->getResultMap($id);
            foreach ($map->getAssociations() as $association) {
                $owner->addAssociation($association);
            }
            foreach ($map->getCollections() as $collection) {
                $owner->addCollection($collection);
            }
        }
        $compiled = $compiler->compileDraft($draft);
        self::assertEquals($direct->writes, $compiled->writes);
        $files = $generator->generate($direct)->all();
        self::assertSame($files, $generator->generate($compiled)->all());
        self::assertSame($files, $generator->generate($compiled)->all());
    }

    public function testUpsertIsPlannedIdenticallyForXmlAndAnExtendedDraft(): void
    {
        $sql = 'INSERT INTO tags (id, note) VALUES (#{id}, #{note})';
        $compiler = new MappingCompiler();
        $xml = <<<XML
<mapper namespace="Example">
  <insert id="put" upsert="postgres" upsertConflict="id" upsertUpdate="note" returning="id">{$sql}</insert>
  <insert id="plain">INSERT INTO tags (id) VALUES (1)</insert>
</mapper>
XML;
        $direct = $compiler->compileXml($xml, dialect: SqlDialect::Sqlite);
        $draft = new MapperDraft(new MapperIr('Example'), dialect: SqlDialect::Sqlite);
        $draft->mapper->addStatement(new StatementIr(
            'insert', 'put', $sql,
            insert: new InsertOptionsIr(returning: 'id', upsert: new UpsertIr('pg', ['id'], ['note'])),
            inputs: new SqlInputsIr(params: ['id', 'note']),
        ));
        self::assertSame($sql, $compiler->validateDraft($draft)->getStatement('put')->sql);
        $draft->mapper->addStatement(new StatementIr('insert', 'plain', 'INSERT INTO tags (id) VALUES (1)'));
        $composed = $compiler->compileDraft($draft);
        $plan = $composed->dml('put')->sql;
        self::assertEquals($direct->dml('put')->sql, $plan);
        self::assertSame(
            'INSERT INTO tags (id, note) VALUES (:id, :note) ON CONFLICT (id) DO UPDATE SET note = EXCLUDED.note RETURNING id',
            $plan->primary->sql,
        );
        $generator = new StubGenerator();
        $files = $generator->generate($composed)->all();
        self::assertSame($generator->generate($direct)->all(), $files);
        self::assertSame($files, $generator->generate($composed)->all());
        self::assertSame($sql, $composed->mapper->getStatement('put')->sql);
    }

    public static function invalidUpsertDrafts(): iterable
    {
        yield 'conflict' => [null, ' ON CONFLICT (id) DO NOTHING', 'already contains conflict clause'];
        yield 'returning' => [SqlDialect::Sqlite, ' RETURNING id', 'already contains RETURNING'];
        yield 'second statement' => [SqlDialect::PgSql, '; SELECT 1', 'single statement'];
        yield 'target' => [SqlDialect::MySql, '', 'requires upsert="mysql"'];
    }

    public function testManualUpsertNeedsTheActualTenantBindingInValues(): void
    {
        $compiler = new MappingCompiler();
        $draft = new MapperDraft(new MapperIr('Example'));
        $draft->mapper->addStatement(new StatementIr(
            'insert', 'put', 'INSERT INTO tags (id) VALUES (1)',
            insert: new InsertOptionsIr(upsert: new UpsertIr('pg', ['org_id', 'id'], ['note']), policyValues: ['org_id' => ':other']),
            tenantColumn: 'tags.org_id', tenantParam: 'org',
        ));
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail("{$method} accepted a mismatched tenant binding");
            } catch (MappingException $error) {
                self::assertSame('put', $error->statementId);
                self::assertStringContainsString("bind tenantColumn 'org_id' to tenantParam", $error->description);
            }
        }
    }

    /** @dataProvider invalidUpsertDrafts */
    public function testInvalidUpsertInAManualDraftFailsBeforePlanning(?SqlDialect $target, string $tail, string $reason): void
    {
        $compiler = new MappingCompiler();
        $draft = new MapperDraft(new MapperIr('Example'), dialect: $target);
        $draft->mapper->setProfile('archive');
        $draft->mapper->addStatement(new StatementIr(
            'insert', 'put', 'INSERT INTO tags (id) VALUES (1)' . $tail,
            insert: new InsertOptionsIr(returning: 'id', upsert: new UpsertIr('pg', ['id'])),
            profile: 'archive',
        ));
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail("{$method} accepted an invalid UPSERT");
            } catch (MappingException $error) {
                self::assertStringContainsString($reason, $error->description);
                self::assertSame('put', $error->statementId);
                self::assertSame('archive', $error->statementProfile);
            }
        }
    }

    public function testContractsReadAnAlreadyLinkedAndFrozenMapping(): void
    {
        $validator = new MapperValidator();
        foreach (['sti-cache', 'user-keyproperty-param', 'post-select-collection-cache-write-map-object-where'] as $case) {
            $xml = file_get_contents(self::XML . "codegen/codegen-{$case}.xml");
            $linked = (new MapperLinker())->link((new MapperXmlParser())->parseDraft($xml)->mapper);
            $mapper = $linked->mapper;
            self::assertTrue($mapper->isSealed());
            if ($case === 'sti-cache') {
                $root = $mapper->getResultMap('AnimalMap');
                $dog = $mapper->getResultMap('DogMap');
                $discriminator = $linked->discriminators['AnimalMap'];
                self::assertSame($root, $discriminator->base);
                self::assertSame('type', $discriminator->column);
                self::assertSame($dog, $discriminator->cases['dog']);
                self::assertSame($dog, $discriminator->targets['DogMap']);
                self::assertSame('AnimalMap', $dog->getDiscriminatorRootId());
                self::assertSame($root->getType(), $dog->getIdentityType());
                self::assertSame('animals.entity', $dog->getCacheRegion());
                self::assertSame(['id' => 'id'], $linked->lookups['AnimalMap']->bindings);
            } elseif ($case === 'user-keyproperty-param') {
                self::assertSame('user', $mapper->getStatement('insertUser')->insert?->selectKey->keyParam);
            } else {
                self::assertSame('comment', $mapper->getStatement('updateComment')->write?->writeParam);
                self::assertNotEmpty($linked->queries);
            }
            $before = serialize($linked);
            $validator->validate($linked);
            $validator->validate($linked);
            self::assertSame($before, serialize($linked));
        }
    }

    public function testFailedPartialCheckLeavesTheDraftOpenForAnUnresolvedRelation(): void
    {
        $parser = new MapperXmlParser();
        $draft = $parser->parseDraft(<<<'XML'
            <mapper namespace="App\Parent">
              <resultMap id="ParentMap" type="App\ParentEntity">
                <id property="id" column="id"/>
                <collection property="children" select="childrenById" column="id"/>
              </resultMap>
            </mapper>
            XML, profile: 'pg');
        $before = serialize($draft);
        $compiler = new MappingCompiler();
        try {
            $compiler->validateDraft($draft);
            self::fail('Unresolved select accepted.');
        } catch (MappingException $error) {
            self::assertSame('resultMap', $error->definitionKind);
            self::assertSame('ParentMap', $error->definitionId);
            self::assertSame('children', $error->definitionProperty);
            self::assertStringContainsString('childrenById', $error->getMessage());
            self::assertSame('pg', $error->statementProfile);
            self::assertSame(4, $error->xmlLine);
            self::assertSame(2, $error->lineOffset);
        }
        self::assertSame($before, serialize($draft));
        $other = $parser->parseDraft(<<<'XML'
            <mapper namespace="App\Parent">
              <select id="childrenById" resultType="array">SELECT #{id}</select>
            </mapper>
            XML);
        $draft->mapper->addStatement($other->mapper->getStatement('childrenById'));
        self::assertTrue($compiler->validateDraft($draft)->isSealed());
        self::assertSame('pg', $compiler->compileDraft($draft)->mapper->getProfile());
    }

    public static function compilationFailures(): iterable
    {
        foreach (['criteria', 'projection', 'pagination'] as $option) {
            yield "unknown {$option} precedes argument matching" => [
                "resultMap=\"Row\" {$option}=\"Missing\"",
                $option === 'projection' ? '/*projection*/ FROM rows' : '#{first}, #{second}',
                "Unknown {$option} id: Missing",
            ];
        }
        yield 'linking' => ['resultType="array"', '#{unknown}', 'Unknown parameter'];
        yield 'contract' => ['resultType="int" stream="true"', '#{first}, #{second}', 'return type'];
        yield 'planning' => ['resultType="array" lock="share"', '#{first}, #{second}', 'does not support row locks'];
    }

    /** @dataProvider compilationFailures */
    public function testFullCompilationConsumesDraftEvenOnFailure(string $options, string $sql, string $message): void
    {
        $xml = <<<XML
            <mapper namespace="App\Bindings">
              <select id="read" profile="pg" {$options}>SELECT {$sql}</select>
              <resultMap id="Row" type="App\Row"><id property="id" column="id"/></resultMap>
            </mapper>
            XML;
        $draft = (new MapperXmlParser())->parseDraft($xml, OrderedBindings::class, profile: 'pg', dialect: SqlDialect::Sqlite);
        $compiler = new MappingCompiler();
        if (str_contains($options, 'lock=')) {
            self::assertTrue($compiler->validateDraft($draft)->isSealed());
        }
        try {
            $compiler->compileDraft($draft);
            self::fail('Invalid input reached a completed mapping.');
        } catch (MappingException $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertSame('read', $error->statementId);
            self::assertSame('pg', $error->statementProfile);
            self::assertSame(2, $error->xmlLine);
        }
        $this->assertConsumed($draft);
    }

    public static function duplicateColumnInputs(): iterable
    {
        yield 'string' => [false];
        yield 'file' => [true];
    }

    /** @dataProvider duplicateColumnInputs */
    public function testDuplicateColumnPointsToTheSecondField(bool $file): void
    {
        $path = self::XML . 'merge/duplicate-column/02.xml';
        $xml = file_get_contents($path);
        $compiler = new MappingCompiler();
        try {
            $file ? $compiler->compileFile($path) : $compiler->compileXml($xml);
            self::fail('A duplicate result column must fail during parsing.');
        } catch (MappingException $error) {
            self::assertSame('resultMap', $error->definitionKind);
            self::assertSame('Station', $error->definitionId);
            self::assertSame('temperature', $error->definitionProperty);
            self::assertSame(4, $error->xmlLine);
            self::assertSame(2, $error->lineOffset);
            self::assertSame($file ? 1 : 0, substr_count($error->getMessage(), $path));
            self::assertSame(1, substr_count($error->getMessage(), '(XML line 4)'));
            self::assertStringContainsString('Duplicate resultMap column: id', $error->description);
            self::assertStringContainsString('Station', $error->description);
            self::assertStringContainsString('temperature', $error->description);
            $cause = $error->getPrevious();
            while ($cause instanceof MappingException) {
                $cause = $cause->getPrevious();
            }
            self::assertInstanceOf(DuplicateDeclarationException::class, $cause);
            self::assertSame('resultMap', $cause->kind);
            self::assertSame('column', $cause->key);
            self::assertSame('id', $cause->value);
        }
        $valid = str_replace('property="temperature" column="id"', 'property="temperature" column="t"', $xml);
        $mapping = $compiler->compileXml($valid);
        self::assertSame('t', $mapping->mapper->getResultMap('Station')->findField('temperature')->getColumn());
    }

    public function testLineIndexPreservesSqlAndGeneratedPhp(): void
    {
        $xml = <<<'XML'
            <mapper namespace="LargeSource">
              <sql id="fragment"><![CDATA[1 > 0]]></sql>
              <select id="read" resultType="array">SELECT <include refid="fragment"/> AS flag,&#10;'a&gt;b' AS label</select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $short = $compiler->compileXml($xml);
        $long = $compiler->compileXml(str_replace('<sql', str_repeat("\n", 66_000) . '<sql', $xml));
        self::assertSame("SELECT 1 > 0 AS flag, 'a>b' AS label", $long->mapper->getStatement('read')->sql);
        self::assertSame($generator->generate($short)->all(), $generator->generate($long)->all());
    }

    public function testLineIndexPreservesUtf16Coordinates(): void
    {
        $xml = file_get_contents(self::XML . 'merge/duplicate-column/02.xml');
        $bytes = unpack('C*', str_repeat("\n", 66_000) . $xml);
        foreach (["\xFF\xFE" => 'v*', "\xFE\xFF" => 'n*'] as $bom => $units) {
            try {
                (new MappingCompiler())->compileXml($bom . pack($units, ...$bytes));
                self::fail('Duplicate column accepted in UTF-16.');
            } catch (MappingException $error) {
                self::assertSame(66_004, $error->xmlLine);
                self::assertSame('temperature', $error->definitionProperty);
                self::assertSame(2, $error->lineOffset);
            }
        }
    }

    public function testIncludeErrorKeepsTheStatementProfileAndLine(): void
    {
        try {
            (new MappingCompiler())->compileXml(<<<'XML'
                <mapper namespace="App\Bindings">
                  <select id="read" profile="pg" resultType="array">
                    SELECT 1
                    <include refid="missing"/>
                  </select>
                </mapper>
                XML, profile: 'pg');
            self::fail('Unknown include accepted.');
        } catch (MappingException $error) {
            self::assertStringContainsString('missing', $error->getMessage());
            self::assertSame('read', $error->statementId);
            self::assertSame('pg', $error->statementProfile);
            self::assertSame(4, $error->xmlLine);
            self::assertSame(2, $error->lineOffset);
        }
    }

    private function assertConsumed(MapperDraft $draft): void
    {
        self::assertTrue($draft->mapper->isSealed());
        $compiler = new MappingCompiler();
        foreach ([
            fn() => $compiler->validateDraft($draft),
            fn() => $compiler->compileDraft($draft),
            fn() => (new AttributeParser())->collectInto($draft, HybridOrderRepository::class),
        ] as $again) {
            try {
                $again();
                self::fail('A consumed draft was reused.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('consumed', $error->getMessage());
            }
        }
    }

    public function testInterfaceDefinesArgumentOrderEvenWhenSqlUsesReverseOrder(): void
    {
        $compiled = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="App\Bindings">
              <select id="read" resultType="array">SELECT #{second}, #{first}</select>
            </mapper>
            XML, OrderedBindings::class);
        $statement = $compiled->mapper->getStatement('read');
        self::assertSame(['second', 'first'], $statement->inputs->params);
        self::assertSame(['first', 'second'], $statement->getParamOrder());
    }

    public function testPartialValidationRetainsTheExplicitKeyRecipientForCompilation(): void
    {
        $compiler = new MappingCompiler();
        $xml = file_get_contents(self::XML . 'codegen/codegen-user-keyproperty-param.xml');
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler->validateDraft($draft);
        $mapping = $compiler->compileDraft($draft);
        $key = $mapping->mapper->getStatement('insertUser')->insert?->selectKey;
        self::assertSame('user', $key->keyParam);
        self::assertSame('id', $key->keyProperty);
        self::assertTrue($mapping->symbols->transactionAccess);
        $generator = new StubGenerator();
        self::assertSame($generator->generate($compiler->compileXml($xml))->all(), $generator->generate($mapping)->all());
    }

    public function testCompilerSealsEntireMappingAfterLinking(): void
    {
        $xml = file_get_contents(self::XML . 'codegen/codegen-criteria.xml');
        $mapper = (new MappingCompiler())->compileXml($xml)->mapper;
        $statement = $mapper->getStatement('findUsers');
        self::assertSame($mapper->getInterface()->methods['findUsers'], $statement->signature);
        self::assertNotEmpty($statement->getParamOrder());
        self::assertInstanceOf(SelectOptionsIr::class, $statement->select);
        self::assertNull($statement->insert);
        self::assertSame('UserCriteria', $statement->select->criteriaId);
        foreach ([
            fn() => $mapper->setProfile('other'),
            fn() => $statement->bindSignature($statement->signature),
            fn() => $mapper->getResultMap('UserMap')->setCache('read_only', 'new'),
            fn() => $mapper->getCriteria('UserCriteria')->addField($mapper->getCriteria('UserCriteria')->getField('id')),
        ] as $modify) {
            try {
                $modify();
                self::fail('Compiled mapping was mutable');
            } catch (\LogicException $error) {
                self::assertStringContainsString('sealed', $error->getMessage());
            }
        }
    }

    public function testNestedOptionsBindingsAndPlansStayFrozenAcrossGeneration(): void
    {
        $xml = file_get_contents(self::XML . 'codegen/codegen-criteria.xml');
        $mapping = (new MappingCompiler())->compileXml($xml, profile: 'pg', dialect: SqlDialect::PgSql);
        $statement = $mapping->mapper->getStatement('findUsers');
        $plan = $mapping->select('findUsers');
        $before = serialize($mapping);
        foreach ([
            fn() => $mapping->dialect = SqlDialect::MySql,
            fn() => $mapping->statements['other'] = $plan,
            fn() => $mapping->criteria['UserCriteria']->pageTypes[] = 'Other',
            fn() => $mapping->criteria['UserCriteria']->canPage = false,
            fn() => $plan->sql->primary->sql = 'SELECT 0',
            fn() => $plan->bindings->modifiers['criteria'] = 'other',
            fn() => $mapping->writes->graph->dmlHelpers['other'] = 'other',
            fn() => $statement->inputs->params[] = 'more',
            fn() => $statement->select->criteriaId = 'Other',
            fn() => $statement->signature->parameters['more'] = null,
        ] as $mutate) {
            try {
                $mutate();
                self::fail('Nested data was mutable.');
            } catch (\Error $error) {
                self::assertStringContainsString('readonly', $error->getMessage());
            }
        }
        $generator = new StubGenerator();
        self::assertSame($generator->generate($mapping)->all(), $generator->generate($mapping)->all());
        self::assertSame($before, serialize($mapping));
    }

    public function testPartialInputDoesNotSatisfyTheGeneratorContract(): void
    {
        $draft = (new MapperXmlParser())->parseDraft('<mapper namespace="App\Partial"/>', OrderedBindings::class);
        $compiler = new MappingCompiler();
        $partial = $compiler->validateDraft($draft);
        try {
            (new StubGenerator())->generate($partial);
            self::fail('The generator accepted a partial input.');
        } catch (\TypeError $error) {
            self::assertStringContainsString('CompiledMapping', $error->getMessage());
        }
        try {
            $compiler->compileDraft($draft);
            self::fail('Missing repository method accepted.');
        } catch (MappingException $error) {
            self::assertSame('read', $error->statementId);
            self::assertNull($error->xmlLine);
            self::assertStringContainsString(OrderedBindings::class . '::read()', $error->getMessage());
        }
        $this->assertConsumed($draft);
    }

    public function testOnlyActiveReferencesAreLinkedAndAllOriginalVariantsAreClosed(): void
    {
        $draft = (new MapperXmlParser())->parseDraft(<<<'XML'
            <mapper namespace="App\Bindings">
              <select id="read" profile="other" lookup="unknown" resultMap="Missing">SELECT 1</select>
              <select id="read" resultType="array">SELECT #{second}, #{first}</select>
            </mapper>
            XML, OrderedBindings::class, profile: 'other');
        $inactive = $draft->mapper->getStatement('read');
        $draft->mapper->setProfile(null);
        $compiler = new MappingCompiler();
        $compiler->validateDraft($draft);
        self::assertFalse($inactive->isSealed());
        $compiled = $compiler->compileDraft($draft);
        self::assertTrue($inactive->isSealed());
        self::assertNull($inactive->signature);
        self::assertNotSame($inactive, $compiled->mapper->getStatement('read'));
        self::assertSame(['first', 'second'], $compiled->select('read')->parameterOrder);
    }

    public function testProfilesAndRepeatedGenerationAreIndependent(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $xml = file_get_contents(self::XML . 'profile/profile-select.xml');
        $pg = $compiler->compileXml($xml, profile: 'pg');
        $snapshot = serialize($pg);
        $files = $generator->generate($pg)->all();
        $default = $compiler->compileXml($xml);
        self::assertNotSame($files, $generator->generate($default)->all());
        self::assertSame($files, $generator->generate($pg)->all());
        self::assertSame($snapshot, serialize($pg));
        self::assertStringContainsString('users_pg', $pg->mapper->getStatement('getUser')->sql);
        self::assertStringNotContainsString('users_pg', $default->mapper->getStatement('getUser')->sql);
    }

    public function testAttributeAndXmlStatementsAreBuiltWithTheSameOptions(): void
    {
        $compiler = new MappingCompiler();
        $mapper = $compiler->compileAttributes(ScalarReturnRepository::class)->mapper;
        self::assertTrue($mapper->isSealed());
        self::assertInstanceOf(SelectOptionsIr::class, $mapper->getStatement('getUserName')->select);
        $bulk = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-bulk-upsert.xml'))->mapper;
        $pg = $bulk->getStatement('upsertUserPg');
        self::assertNull($pg->select);
        self::assertInstanceOf(InsertOptionsIr::class, $pg->insert);
        self::assertSame('pg', $pg->insert->upsert->dialect);
        self::assertSame('id', $pg->insert->returning);
        self::assertSame(['email', 'name'], $pg->insert->upsert->updateColumns);
    }

    public function testGraphUsesBoundArgumentsAndPreservesDependencyOrder(): void
    {
        $xml = file_get_contents(self::XML . 'e2e/e2e-user-projects.xml');
        $compiler = new MappingCompiler();
        $compiled = $compiler->compileXml($xml);
        $graph = $compiled->writes->graph;
        $update = $compiled->mapper->getStatement('updateUser');
        self::assertSame(['user', 'fields'], $update->getParamOrder());
        self::assertSame(['UserMap' => true], $graph->partialRelationUpdates);
        $relation = $compiled->mapper->getResultMap('UserMap')->getCollections()[0];
        $operations = $graph->owned['UserMap'];
        self::assertSame([$relation], $operations['insert_after']);
        self::assertSame([$relation], $operations['update_after']);
        self::assertSame([$relation], $operations['delete_before']);
        self::assertSame([], $operations['insert_before']);
        self::assertSame([], $operations['delete_after']);
        $generator = new StubGenerator();
        $php = implode("\n", $generator->generate($compiled)->all());
        self::assertSame(1, substr_count($php, 'function updateUserGraphFields('));
        self::assertNotSame($graph, $compiler->compileXml($xml)->writes->graph);
    }

    public function testGraphHelperNamesAndOrphanPathsMatchTheEmittedMethods(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $lookup = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-user-entity-cache-readwrite.xml'));
        self::assertSame(['insertUser' => 'executeInsertUserDml'], $lookup->writes->graph->dmlHelpers);
        $source = implode("\n", $generator->generate($lookup)->all());
        self::assertSame(1, substr_count($source, 'function executeInsertUserDml('));

        $orphan = $compiler->compileXml(file_get_contents(
            self::XML . 'codegen/codegen-relation-orphan-removal-by-owner-collection-cache.xml',
        ));
        self::assertSame([], $orphan->writes->graph->orphanItems);
        self::assertSame('projects', $orphan->writes->graph->orphanOwners['UserMap'][0]->getProperty());
        $source = implode("\n", $generator->generate($orphan)->all());
        self::assertSame(1, substr_count($source, 'function deleteUserProjectsOrphansByOwner('));
    }

    public function testResolvingStatementsTracksDraftChangesInDeclarationOrder(): void
    {
        $mapper = (new MapperXmlParser())->parseDraft(<<<'XML'
            <mapper namespace="App\Weather">
              <select id="first" profile="pg" resultType="int">SELECT 1</select>
              <select id="second" resultType="int">SELECT 2</select>
            </mapper>
            XML)->mapper;
        self::assertSame(['second'], array_keys($mapper->getStatements()));
        self::assertNull($mapper->getStatement('first'));
        $mapper->setProfile('pg');
        $pg = $mapper->getStatement('first');
        self::assertSame('SELECT 1', $pg->sql);
        self::assertSame(['first', 'second'], array_keys($mapper->getStatements()));
        $fallback = new StatementIr('select', 'first', 'SELECT 3');
        $mapper->addStatement($fallback);
        self::assertSame($pg, $mapper->getStatements()['first']);
        $mapper->setProfile('mysql');
        self::assertSame($fallback, $mapper->getStatements()['first']);
        $mysql = new StatementIr('select', 'first', 'SELECT 4', profile: 'mysql');
        $mapper->addStatement($mysql);
        self::assertSame($mysql, $mapper->getStatement('first'));
        self::assertSame($mysql, $mapper->getStatements()['first']);
        $mapper->setProfile(null);
        self::assertSame($fallback, $mapper->getStatement('first'));
        $mapper->seal();
        self::assertTrue($pg->isSealed());
        self::assertTrue($mysql->isSealed());
        self::assertSame($fallback, $mapper->getStatement('first'));
        self::assertSame(['first', 'second'], array_keys($mapper->getStatements()));
    }

    public function testPartialCheckFreezesAnIndependentViewOfOnlyTheSelectedProfile(): void
    {
        $xml = file_get_contents(self::XML . 'profile/profile-select.xml');
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler = new MappingCompiler();
        $snapshot = $compiler->validateDraft($draft);
        self::assertNotSame($draft->mapper, $snapshot);
        self::assertFalse($draft->mapper->isSealed());
        $draft->mapper->setProfile('pg');
        $draft->mapper->getResultMap('UserMap')->setCache('read_only', 'users.region');
        self::assertNull($snapshot->getProfile());
        self::assertFalse($snapshot->getResultMap('UserMap')->hasCache());
        self::assertTrue($snapshot->getStatement('getUser')->isSealed());
        self::assertFalse($draft->mapper->getStatement('getUser')->isSealed());
        self::assertSame('pg', $compiler->compileDraft($draft)->mapper->getProfile());
    }

    public function testSnapshotCopiesMutableContainersAndSharesImmutableFieldsAndSql(): void
    {
        $draft = (new MapperXmlParser())->parseDraft(file_get_contents(self::XML . 'codegen/codegen-embeddable.xml'));
        $source = $draft->mapper;
        $source->addCriteria(new CriteriaIr('ProductCriteria', 'ProductMap'));
        $source->addPropertyMap(new PropertyMapIr('Properties', $source->getResultMap('ProductMap')->getType(), 'auto'));
        $compiler = new MappingCompiler();
        $view = $compiler->validateDraft($draft);
        foreach (['getResultMaps', 'getEmbeddableMaps', 'getPropertyMaps', 'getWriteMaps', 'getCriteriaList', 'getStatements'] as $group) {
            self::assertNotEmpty($source->$group());
            foreach ($source->$group() as $key => $original) {
                $copy = $view->$group()[$key];
                self::assertNotSame($original, $copy);
                self::assertFalse($original->isSealed());
                self::assertTrue($copy->isSealed());
            }
        }
        $field = $source->getEmbeddableMap('MoneyMap')->findField('amount');
        self::assertNotNull($field);
        self::assertSame($field, $view->getEmbeddableMap('MoneyMap')->findField('amount'));
        $nodes = $source->getStatement('updateProduct')->sqlNodes;
        self::assertNotEmpty($nodes);
        self::assertSame($nodes, $view->getStatement('updateProduct')->sqlNodes);
        self::assertSame($source, $compiler->compileDraft($draft)->mapper);
    }

    public static function embeddedReferences(): iterable
    {
        yield 'read' => ['resultMap'];
        yield 'write' => ['writeMap'];
    }

    /** @dataProvider embeddedReferences */
    public function testMissingEmbeddedTargetIdentifiesTheReferenceAndLeavesTheDraftRepairable(string $kind): void
    {
        $parser = new MapperXmlParser();
        $compiler = new MappingCompiler();
        $xml = <<<XML
            <mapper namespace="App\Catalog">
              <{$kind} id="Product" type="App\Product">
                <embeddable property="price" map="Money" columnPrefix="price_"/>
              </{$kind}>
            </mapper>
            XML;
        $draft = $parser->parseDraft($xml);
        foreach (['validateDraft' => $draft, 'compileDraft' => $parser->parseDraft($xml)] as $method => $input) {
            try {
                $compiler->$method($input);
                self::fail('An embedded value must reference an existing map');
            } catch (MappingException $error) {
                self::assertSame($kind, $error->definitionKind);
                self::assertSame('Product', $error->definitionId);
                self::assertSame('price', $error->definitionProperty);
                self::assertSame(3, $error->xmlLine);
                foreach (['Money', 'Product', 'price'] as $part) {
                    self::assertStringContainsString($part, $error->description);
                }
            }
        }
        $money = $parser->parseDraft(<<<'XML'
            <mapper namespace="App\Catalog">
              <embeddableMap id="Money" type="App\Money"><result property="amount" column="amount"/></embeddableMap>
            </mapper>
            XML)->mapper->getEmbeddableMap('Money');
        $draft->mapper->addEmbeddableMap($money);
        $view = $compiler->validateDraft($draft);
        self::assertNotSame($money, $view->getEmbeddableMap('Money'));
        self::assertSame($money, $compiler->compileDraft($draft)->mapper->getEmbeddableMap('Money'));
    }

    /** @dataProvider embeddedReferences */
    public function testPrefixedColumnCollisionKeepsBothDeclarationsUntilValidation(string $kind): void
    {
        $field = $kind === 'resultMap' ? 'result' : 'field';
        $xml = <<<XML
            <mapper namespace="App\Catalog">
              <embeddableMap id="Money" type="App\Money"><result property="amount" column="amount"/></embeddableMap>
              <{$kind} id="Product" type="App\Product">
                <{$field} property="discount" column="price_amount"/>
                <embeddable property="price" map="Money" columnPrefix="price_"/>
              </{$kind}>
            </mapper>
            XML;
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler = new MappingCompiler();
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail('The effective column must be unique');
            } catch (MappingException $error) {
                self::assertStringContainsString('price_amount', $error->getMessage());
                self::assertSame($kind, $error->definitionKind);
                self::assertSame('Product', $error->definitionId);
                self::assertSame('price', $error->definitionProperty);
                self::assertSame(5, $error->xmlLine);
            }
        }
        $this->assertConsumed($draft);
    }

    /** @dataProvider embeddedReferences */
    public function testPolicyCollisionAfterPrefixExpansionIdentifiesTheReference(string $kind): void
    {
        $field = $kind === 'resultMap' ? 'result' : 'field';
        $xml = <<<XML
            <mapper namespace="App\Docs" auditCreatedByColumn="docs.created_by" auditActorParam="actor">
              <embeddableMap id="Stamp" type="App\Stamp"><result property="user" column="By"/></embeddableMap>
              <{$kind} id="Doc" type="App\Doc">
                <{$field} property="creator" column="created_by"/>
                <embeddable property="stamp" map="Stamp" columnPrefix="CREATED_"/>
              </{$kind}>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml);
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail('A prefix created a second policy property.');
            } catch (MappingException $error) {
                self::assertSame($kind, $error->definitionKind);
                self::assertSame('Doc', $error->definitionId);
                self::assertSame('stamp', $error->definitionProperty);
                self::assertSame(5, $error->xmlLine);
                self::assertStringContainsString('created_by', $error->description);
                self::assertStringContainsString('stamp.user', $error->description);
            }
        }
    }

    public static function invalidEmbeddedInputs(): iterable
    {
        yield 'root' => ['typo', 'amount', 'writeMap', 'Changes', 9];
        yield 'leaf' => ['price', 'typo', 'embeddableMap', 'Money', 3];
    }

    /** @dataProvider invalidEmbeddedInputs */
    public function testInvalidEmbeddedSqlReadIdentifiesTheMappedField(
        string $root, string $leaf, string $kind, string $id, int $line,
    ): void
    {
        $xml = <<<XML
            <mapper namespace="App\Catalog" interface="Archetype\Codegen\Embeddable\ExampleEmbeddable\Repository">
              <embeddableMap id="Money" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Money">
                <result property="{$leaf}" column="amount"/>
              </embeddableMap>
              <resultMap id="Product" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Product">
                <id property="id" column="id"/>
              </resultMap>
              <writeMap id="Changes" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Product">
                <embeddable property="{$root}" map="Money" columnPrefix="price_"/>
              </writeMap>
              <select id="getProduct" resultMap="Product">SELECT id FROM products WHERE id = #{id}</select>
              <update id="updateProduct" writeMap="Changes">
                UPDATE products <set><if test="fields.price_amount">price_amount = #{price_amount}</if></set> WHERE id = #{id}
              </update>
            </mapper>
            XML;
        // A standalone SQL binding can use an embedded field that the result map omits.
        $compiler = new MappingCompiler();
        $valid = $compiler->compileXml(str_replace('typo', $root === 'typo' ? 'price' : 'amount', $xml));
        self::assertSame('price.amount', $valid->dml('updateProduct')->bindings->inputs['price_amount']->property());
        self::assertArrayNotHasKey('price.amount', $valid->objects->results['Product']->paths);
        try {
            $compiler->compileXml($xml);
            self::fail('The SQL binding reads a missing property');
        } catch (MappingException $error) {
            self::assertSame($kind, $error->definitionKind);
            self::assertSame($id, $error->definitionId);
            self::assertSame('typo', $error->definitionProperty);
            self::assertSame($line, $error->xmlLine);
            foreach (["{$root}.{$leaf}", 'price_amount', 'updateProduct', 'Unknown property'] as $part) {
                self::assertStringContainsString($part, $error->description);
            }
        }
    }

    public static function missingSnapshotSegments(): iterable
    {
        yield 'root' => ['', 'amount'];
        yield 'leaf' => ['<embeddable property="price" map="Money" columnPrefix="price_"/>', 'minor'];
    }

    /** @dataProvider missingSnapshotSegments */
    public function testEmbeddedSnapshotRequiresTheWholePathOnTheReadMap(string $reference, string $leaf): void
    {
        $xml = <<<XML
            <mapper namespace="App\Catalog" interface="Archetype\Codegen\Embeddable\ExampleEmbeddable\Repository">
              <embeddableMap id="Money" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Money">
                <result property="amount" column="amount"/>
              </embeddableMap>
              <embeddableMap id="Payment" type="App\Payment">
                <result property="{$leaf}" column="amount"/>
              </embeddableMap>
              <resultMap id="Product" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Product" update="updateProduct">
                <id property="id" column="id"/>
                {$reference}
              </resultMap>
              <writeMap id="Changes" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Product">
                <embeddable property="price" map="Payment" columnPrefix="price_"/>
              </writeMap>
              <select id="getProduct" resultMap="Product">SELECT id, price_amount FROM products WHERE id = #{id}</select>
              <update id="updateProduct" writeMap="Changes">
                UPDATE products <set><if test="fields.price_amount">price_amount = #{price_amount}</if></set> WHERE id = #{id}
              </update>
            </mapper>
            XML;
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler = new MappingCompiler();
        $compiler->validateDraft($draft);
        try {
            $compiler->compileDraft($draft);
            self::fail('An invalid path must fail before PHP generation');
        } catch (MappingException $error) {
            self::assertSame('writeMap', $error->definitionKind);
            self::assertSame('Changes', $error->definitionId);
            self::assertSame('price', $error->definitionProperty);
            self::assertSame(13, $error->xmlLine);
            foreach (["price.{$leaf}", 'Product', 'Changes', 'updateProduct'] as $part) {
                self::assertStringContainsString($part, $error->description);
            }
        }
        $this->assertConsumed($draft);
    }

    public function testReadPlansResolveModifierArgumentsBeforeRendering(): void
    {
        $compiler = new MappingCompiler();
        $combined = $compiler->compileXml(file_get_contents(self::XML . 'e2e/e2e-pessimistic-lock.xml'));
        $page = $combined->select('pageForShare');
        self::assertSame(['criteria' => 'criteria', 'pagination' => 'page'], $page->bindings->modifiers);
        self::assertTrue($page->pageWithCriteria);

        $projection = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-projection.xml'));
        $stats = $projection->select('findUserStats');
        self::assertSame(['projection' => 'projection'], $stats->bindings->modifiers);
        self::assertFalse($stats->pageWithCriteria);
    }

    public function testMissingModifierInterfaceIsReportedDuringCompilation(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Pagination requires interface method for find');
        (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="App\Paging">
  <pagination id="Page"/>
  <select id="find" resultType="array" pagination="Page">SELECT 1</select>
</mapper>
XML);
    }

    public function testReadPlansRespectStreamsIdentityAndFetchProfiles(): void
    {
        $compiler = new MappingCompiler();
        $stream = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-user-stream.xml'));
        self::assertTrue($stream->select('streamUsers')->options->stream);
        self::assertFalse($stream->select('streamUsers')->tracksIdentity);
        self::assertTrue($stream->select('streamManagedUsers')->rowTransaction);
        self::assertNull($stream->select('streamUsernames')->map);
        $xml = file_get_contents(self::XML . 'codegen/codegen-fetch-profile.xml');
        $detail = $compiler->compileXml($xml, fetchProfile: 'detail')->select('getUser');
        $default = $compiler->compileXml($xml)->select('getUser');
        self::assertNull($default->relations);
        self::assertSame('getProfileByUserId', $detail->relations->selects[0]->load->selectId);
        self::assertFalse($detail->cursor);
        self::assertFalse($detail->rowTransaction);
        $joined = $compiler->compileXml(file_get_contents(self::XML . 'codegen/codegen-post-nested.xml'));
        $read = $joined->select('findPostsByUser');
        self::assertTrue($read->cursor);
        self::assertSame([0, 1, 2], array_column($read->relations->deferred, 'id'));
        self::assertStringNotContainsString('$relIndex', serialize($read));
    }

    public function testOneDraftPerProfileAndRepeatableGeneration(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Switching">
  <select id="read" resultType="array">SELECT 1</select>
  <select id="read" resultType="array" profile="pg">SELECT 2</select>
</mapper>
XML;
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $first = (new MappingCompiler())->compileDraft($parser->parseDraft($xml));
        $initial = $generator->generate($first)->all();
        self::assertStringContainsString('SELECT 1', implode('', $initial));

        $draft = $parser->parseDraft($xml);
        $draft->mapper->setProfile('pg');
        $pg = (new MappingCompiler())->compileDraft($draft);
        self::assertStringContainsString('SELECT 2', implode('', $generator->generate($pg)->all()));
        self::assertSame($initial, $generator->generate((new MappingCompiler())->compileDraft($parser->parseDraft($xml)))->all());
        self::assertSame($initial, $generator->generate($first)->all());
    }

    public function testConflictingOptionsIncludeStatementAndLocation(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessageMatches('/resultType cannot be combined with resultMap.*readOne.*line 2/');
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="App\Example">
              <select id="readOne" resultType="int" resultMap="One">SELECT 1</select>
            </mapper>
            XML);
    }
}
