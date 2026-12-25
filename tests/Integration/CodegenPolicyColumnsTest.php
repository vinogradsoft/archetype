<?php
declare(strict_types=1);

namespace Test\Integration\PolicyColumns;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Document
{
    public int $id;
    public string $title;
    public int $owner;
    public int $creator;
    public int $editor;
    public int $other = 0;
}

interface Writer
{
    public function save(Document $doc, array $fields, int $tenant, int $actor): void;
}

interface Documents extends Writer
{
    public function find(int $id, int $tenant): Document;
}

interface ChainedWriter extends Writer
{
    public function revise(Document $doc, array $fields, int $tenant, int $actor): void;
}

interface HybridWriter
{
    #[Update('UPDATE docs <set><if test="fields.title">title = #{doc.title},</if></set> WHERE id = #{doc.id}')]
    public function save(Document $doc, array $fields, int $tenant, int $actor): void;
}

interface CreatorOnly
{
    public function save(Document $doc, array $fields): void;
}

interface Remover
{
    public function drop(int $id, int $owner): void;
}

/** @group security */
final class CodegenPolicyColumnsTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\PolicyColumns" interface="Test\Integration\PolicyColumns\Writer"
                tenantColumn="docs.org" tenantParam="tenant" auditActorParam="actor"
                auditCreatedByColumn="docs.created_by" auditUpdatedByColumn="docs.updated_by">
          <resultMap id="Doc" type="Test\Integration\PolicyColumns\Document" update="save">
            <id property="id" column="id"/>
            <result property="title" column="title"/>
            <result property="owner" column="ORG"/>
            <result property="creator" column="CREATED_BY"/>
            <result property="editor" column="UPDATED_BY"/>
          </resultMap>
          <update id="save">
            UPDATE docs
            <set><if test="fields.title">title = #{doc.title},</if></set>
            WHERE id = #{doc.id}
          </update>
        </mapper>
        XML;

    private const string WRITE = <<<'XML'
        <writeMap id="Changes" type="Test\Integration\PolicyColumns\Document">
          <field property="title" column="title"/>
          <field property="owner" column="org"/>
          <field property="creator" column="created_by"/>
          <field property="editor" column="updated_by"/>
        </writeMap>
        XML;

    private static function withWriteMap(string $write): string
    {
        return str_replace('<update id="save">', $write . "\n" . '<update id="save" writeMap="Changes">', self::XML);
    }

    public static function collisions(): iterable
    {
        foreach (self::policyFields() as [$column, $property]) {
            foreach (['resultMap' => 'result', 'writeMap' => 'field'] as $kind => $tag) {
                $read = $kind === 'resultMap';
                $name = $read ? strtoupper($column) : $column;
                $field = "<{$tag} property=\"{$property}\" column=\"{$name}\"/>";
                $other = "<{$tag} property=\"other\" column=\"" . ucfirst($column) . '"/>';
                foreach (['first' => [$other, $field], 'last' => [$field, $other]] as $order => $fields) {
                    $source = str_replace($field, implode("\n", $fields), $read ? self::XML : self::WRITE);
                    $xml = $read ? $source : self::withWriteMap($source);
                    yield "{$kind} {$column} alias {$order}" => [
                        $xml, $kind, $read ? 'Doc' : 'Changes', $column, $property,
                        $order === 'first' ? $property : 'other',
                        substr_count($xml, "\n", 0, strpos($xml, $fields[1])) + 1,
                    ];
                }
            }
        }
    }

    /** @dataProvider collisions */
    public function testPolicyColumnHasOnePathInEitherOrder(
        string $xml, string $kind, string $id, string $column, string $property, string $second, int $line,
    ): void {
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml);
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail("Accepted two paths for {$column} in {$kind}");
            } catch (MappingException $error) {
                self::assertSame($kind, $error->definitionKind);
                self::assertSame($id, $error->definitionId);
                self::assertSame($second, $error->definitionProperty);
                self::assertSame($line, $error->xmlLine);
                self::assertStringContainsString("Duplicate policy column '{$column}'", $error->description);
                self::assertStringContainsString($property, $error->description);
                self::assertStringContainsString('other', $error->description);
            }
        }
    }

    public function testCreatorAliasCannotMakeTheCreatorSelectableByAMask(): void
    {
        $xml = str_replace(
            ['<result property="creator"', '</set>'],
            [
                '<result property="other" column="created_by"/><result property="creator"',
                '<if test="fields.creator">created_by = #{doc.creator},</if></set>',
            ],
            self::XML,
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Duplicate policy column 'created_by'");
        (new MappingCompiler())->compileXml($xml);
    }

    public function testUnrelatedAliasesAreLiteralEvenWithATenantPolicy(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Integration\PolicyColumns" classPrefix="LiteralNames"
                    tenantColumn="docs.org" tenantParam="tenant">
              <resultMap id="Doc" type="Test\Integration\PolicyColumns\Document">
                <id property="id" column="id"/>
                <result property="title" column="0"/>
                <result property="owner" column="OrG"/>
                <result property="creator" column="author"/>
                <result property="editor" column="AUTHOR"/>
                <result property="other" column="other.org"/>
              </resultMap>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $mapping = $compiler->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $builder = new LiteralNamesObjectConstructor();
        $row = ['id' => 1, 0 => 'zero', 'OrG' => 7, 'other.org' => 8, 'author' => 11, 'AUTHOR' => 12, 'org' => 9];
        $doc = $builder->buildForDocument($row);
        self::assertSame('zero', $doc->title);
        self::assertSame([7, 8, 11, 12], [$doc->owner, $doc->other, $doc->creator, $doc->editor]);
        unset($row['OrG']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing column: OrG');
        $builder->buildForDocument($row);
    }

    public function testWithoutPoliciesCaseVariantsRemainDistinctInBothMaps(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Integration\PolicyColumns" interface="Test\Integration\PolicyColumns\CreatorOnly">
              <resultMap id="Doc" type="Test\Integration\PolicyColumns\Document" update="save">
                <id property="id" column="id"/>
                <result property="owner" column="org"/>
                <result property="other" column="ORG"/>
              </resultMap>
              <writeMap id="Changes" type="Test\Integration\PolicyColumns\Document">
                <field property="other" column="ORG"/>
                <field property="owner" column="org"/>
              </writeMap>
              <update id="save" writeMap="Changes">
                UPDATE docs
                <set>
                  <if test="fields.owner">org = #{doc.org},</if>
                  <if test="fields.other">"ORG" = #{doc.ORG},</if>
                </set>
                WHERE id = #{doc.id}
              </update>
            </mapper>
            XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        self::assertSame(['other' => true, 'owner' => true], $mapping->writes->operations['Doc']->fields->allowlist);
        self::assertSame('owner', $mapping->dml('save')->bindings->inputs['doc.org']->read->property);
        self::assertSame('other', $mapping->dml('save')->bindings->inputs['doc.ORG']->read->property);
    }

    public static function policyFields(): iterable
    {
        yield 'tenant' => ['org', 'owner'];
        yield 'creator' => ['created_by', 'creator'];
        yield 'editor' => ['updated_by', 'editor'];
    }

    /** @dataProvider policyFields */
    public function testWriteAndResultMapCannotDisagreeOnTheProperty(string $column, string $property): void
    {
        $write = str_replace('property="' . $property . '"', 'property="other"', self::WRITE);
        $xml = self::withWriteMap($write);
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler = new MappingCompiler();
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail("Accepted conflicting properties for {$column}");
            } catch (MappingException $error) {
                self::assertSame('writeMap', $error->definitionKind);
                self::assertSame('Changes', $error->definitionId);
                self::assertSame('other', $error->definitionProperty);
                self::assertSame(substr_count($xml, "\n", 0, strpos($xml, 'property="other"')) + 1, $error->xmlLine);
                foreach (['Doc', 'Changes', $property, 'other', $column] as $part) {
                    self::assertStringContainsString($part, $error->description);
                }
            }
        }
    }

    private static function creatorOnly(): string
    {
        return str_replace(
            [Writer::class, 'tenantColumn="docs.org" tenantParam="tenant"', 'auditUpdatedByColumn="docs.updated_by"'],
            [CreatorOnly::class, '', ''],
            self::XML,
        );
    }

    public function testCreatorIsProtectedEvenWhenTheUpdateNeedsNoContextArgument(): void
    {
        $xml = self::creatorOnly();
        $compiler = new MappingCompiler();
        $valid = $compiler->compileXml($xml);
        self::assertFalse($valid->writes->graph->contextual);
        self::assertSame(['title' => true], $valid->writes->operations['Doc']->fields->allowlist);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('fields.creator');
        $compiler->compileXml(str_replace('fields.title', 'fields.creator', $xml));
    }

    public function testOnlyActiveGraphBindingsNeedToAgreeBetweenMaps(): void
    {
        $write = str_replace('property="owner"', 'property="other"', self::WRITE);
        $compiler = new MappingCompiler();
        $unused = str_replace('<update id="save">', $write . '<update id="save">', self::XML);
        $operation = $compiler->compileXml($unused)->writes->operations['Doc'];
        self::assertSame('owner', $operation->update->steps[0]->policy->tenant);

        $unscoped = str_replace(
            [Writer::class, 'auditUpdatedByColumn="docs.updated_by"', '<update id="save"'],
            [CreatorOnly::class, '', '<update applyTenantScope="false" id="save"'],
            self::withWriteMap($write),
        );
        $operation = $compiler->compileXml($unscoped)->writes->operations['Doc'];
        self::assertNull($operation->update->steps[0]->policy);
        self::assertSame(['title' => true], $operation->fields->allowlist);
    }

    public function testCreatorWithoutAnActorCannotBeTheOptimisticVersion(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Policy field 'creator' cannot also be the optimistic version");
        (new MappingCompiler())->compileXml(str_replace(
            '<update id="save">',
            '<update id="save" optimisticLock="true" versionProperty="creator">',
            self::creatorOnly(),
        ));
    }

    public static function maskedUpdates(): iterable
    {
        $where = '<where>id = #{doc.id}<if test="doc.owner != null"> AND org = #{doc.owner}</if></where>';
        foreach ([null, ...SqlDialect::cases()] as $dialect) {
            $mode = $dialect?->value ?? 'auto';
            foreach (['plain' => '', 'semicolon' => ';', 'comment' => ' /* end */'] as $kind => $suffix) {
                yield "{$mode} where {$kind}" => [$dialect, 'docs', '', $where . $suffix];
            }
        }
        foreach ([SqlDialect::MySql, SqlDialect::MariaDb] as $dialect) {
            $mode = $dialect->value;
            yield "{$mode} where order" => [$dialect, 'docs', '', $where . ' ORDER BY id LIMIT 1'];
            yield "{$mode} unqualified" => [$dialect, 'docs AS d', '', 'WHERE d.id = #{doc.id}'];
            yield "{$mode} alias t" => [$dialect, 'docs AS t', 't.', 'WHERE t.id = #{doc.id}'];
            yield "{$mode} alias d" => [$dialect, 'docs AS d', 'd.', 'WHERE d.id = #{doc.id}'];
            yield "{$mode} table" => [$dialect, 'docs', 'docs.', 'WHERE docs.id = #{doc.id}'];
            yield "{$mode} quoted alias and dynamic where" => [
                $dialect, '`docs` `row`', '`row`.', $where . ' ORDER BY `row`.id LIMIT 1; /* end */',
            ];
        }
    }

    /** @dataProvider maskedUpdates */
    public function testMaskedAssignmentsUseTheActualTableAndKeepTheCreatorProtected(
        ?SqlDialect $dialect, string $table, string $qualifier, string $predicate,
    ): void
    {
        $xml = str_replace(
            ['UPDATE docs', 'title = #{doc.title}', 'WHERE id = #{doc.id}'],
            ['UPDATE ' . $table, $qualifier . 'title = #{doc.title}', $predicate],
            self::creatorOnly(),
        );
        $compiler = new MappingCompiler();
        $valid = $compiler->compileXml($xml, dialect: $dialect);
        self::assertSame(['title' => true], $valid->writes->operations['Doc']->fields->allowlist);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("column 'created_by' in fields.title");
        $compiler->compileXml(str_replace('title = #{doc.title}', 'CREATED_BY = #{doc.creator}', $xml), dialect: $dialect);
    }

    public static function unknownQualifiers(): iterable
    {
        yield 'mysql unrelated alias' => [SqlDialect::MySql, 't'];
        yield 'mariadb table hidden by alias' => [SqlDialect::MariaDb, 'docs'];
        yield 'possible composite' => [null, 'd'];
        yield 'postgres composite' => [SqlDialect::PgSql, 'd'];
        yield 'sqlite qualified assignment' => [SqlDialect::Sqlite, 'd'];
    }

    /** @dataProvider unknownQualifiers */
    public function testAnUnknownQualifiedTargetCannotProveCreatorStability(?SqlDialect $dialect, string $qualifier): void
    {
        $xml = str_replace(
            ['UPDATE docs', 'title = #{doc.title}', 'WHERE id'],
            ['UPDATE docs AS d', $qualifier . '.title = #{doc.title}', 'WHERE d.id'],
            self::creatorOnly(),
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Cannot confirm a stable audit column 'created_by'");
        (new MappingCompiler())->compileXml($xml, dialect: $dialect);
    }

    public function testAProtectedColumnWithTwoGuardsIsStillAWriteTarget(): void
    {
        $xml = str_replace(
            ['UPDATE docs', 'title = #{doc.title},</if>', 'WHERE id = #{doc.id}'],
            [
                'UPDATE docs AS d',
                'd.created_by = 0,</if><if test="fields.owner">d.CREATED_BY = #{doc.owner},</if>',
                '<where>d.id = #{doc.id}</where> ORDER BY d.id LIMIT 1',
            ],
            self::creatorOnly(),
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Cannot confirm a stable audit column 'created_by' for graph 'save'");
        (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::MySql);
    }

    public static function assignmentSeparators(): iterable
    {
        yield 'leading' => ['Leading', '', ', ', ''];
        yield 'comment before leading comma' => ['BeforeComma', '', ' /* org */ , ', ';'];
        yield 'comment after trailing comma' => ['AfterComma', ', /* title */', '', ' /* end */'];
    }

    /** @dataProvider assignmentSeparators */
    public function testAssignmentSeparatorsAndAnOptionalWherePreserveTheCreator(
        string $prefix, string $afterTitle, string $beforeOrg, string $suffix,
    ): void
    {
        $xml = str_replace(
            ['<mapper ', 'title = #{doc.title},</if>', 'WHERE id = #{doc.id}'],
            [
                '<mapper classPrefix="' . $prefix . '" ',
                'title = #{doc.title}' . $afterTitle . '</if><if test="fields.owner">' . $beforeOrg . 'org = #{doc.owner}</if>',
                '<where><if test="doc.id">id = #{doc.id}</if></where>' . $suffix,
            ],
            self::creatorOnly(),
        );
        $compiler = new MappingCompiler();
        $mapping = $compiler->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE docs (id INT PRIMARY KEY, title TEXT, org INT, created_by INT)');
        $db->insert("INSERT INTO docs VALUES (1, 'before', 1, 11), (2, 'other', 2, 12)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        $doc = new Document();
        $doc->id = 0;
        $doc->title = 'after';
        $doc->owner = 3;
        $doc->creator = $doc->editor = 99;
        self::assertSame(['title' => true, 'owner' => true], $mapper->updateFieldsAllowlist($doc));
        $writes = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $values) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = $values;
            }
        });
        try {
            $mapper->updateGraph($doc, ['title' => true]);
            self::fail('Accepted a missing dynamic WHERE');
        } catch (\RuntimeException $error) {
            self::assertSame('Empty dynamic WHERE for save', $error->getMessage());
        }
        self::assertSame([], $writes);
        $doc->id = 1;
        $mapper->updateGraph($doc, ['owner' => true, 'creator' => true]);
        self::assertSame([['title' => 'before', 'org' => 3]], $db->select('SELECT title, org FROM docs WHERE id = 1'));
        $mapper->updateGraph($doc, ['title' => true]);
        $doc->owner = 4;
        $mapper->updateGraph($doc, ['title' => true, 'owner' => true]);
        self::assertSame([
            ['doc__owner' => 3, 'doc__id' => 1],
            ['doc__title' => 'after', 'doc__id' => 1],
            ['doc__title' => 'after', 'doc__owner' => 4, 'doc__id' => 1],
        ], $writes);
        self::assertSame([
            ['id' => 1, 'title' => 'after', 'org' => 4, 'created_by' => 11],
            ['id' => 2, 'title' => 'other', 'org' => 2, 'created_by' => 12],
        ], $db->select('SELECT * FROM docs ORDER BY id'));
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("column 'created_by' in fields.owner");
        $compiler->compileXml(str_replace('org = #{doc.owner}', '"CREATED_BY" = #{doc.owner}', $xml));
    }

    /** @dataProvider policyFields */
    public function testOrdinaryMaskKeyCannotTargetAPolicyColumn(string $column, string $property): void
    {
        $xml = str_replace(
            'title = #{doc.title},',
            'title = #{doc.title}, ' . strtoupper($column) . ' = #{doc.' . $property . '},',
            self::XML,
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("column '{$column}' in fields.title");
        (new MappingCompiler())->compileXml($xml);
    }

    public function testLiteralSqlCannotExtendAFieldMaskWithAnAuditAssignment(): void
    {
        $xml = str_replace(
            'WHERE id = #{doc.id}',
            ', created_by = #{doc.creator} <where>id = #{doc.id}</where>',
            self::creatorOnly(),
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Cannot confirm a stable audit column 'created_by'");
        (new MappingCompiler())->compileXml($xml);
    }

    public function testPolicyTargetsIgnoreQuotedCommentMarkersAndColumnNamesInValues(): void
    {
        $xml = str_replace(
            'title = #{doc.title},',
            "title = COALESCE(#{doc.title}, '-- created_by = 1') /* updated_by */,",
            self::creatorOnly(),
        );
        foreach ([null, ...SqlDialect::cases()] as $dialect) {
            $plan = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
            self::assertSame(['title' => true], $plan->writes->operations['Doc']->fields->allowlist);
        }
    }

    public function testEmbeddedCreatorUsesThePropertyPathBehindTheMaskKey(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-embeddable.xml');
        $xml = str_replace('<mapper ', '<mapper auditCreatedByColumn="PRICE_AMOUNT" auditActorParam="actor" ', $xml);
        $compiler = new MappingCompiler();
        $valid = str_replace('<if test="fields.price_amount">price_amount = #{price_amount},</if>', '', $xml);
        $fields = $compiler->compileXml($valid)->writes->operations['ProductMap']->fields;
        self::assertSame('price.amount', $fields->properties['price_amount']);
        self::assertSame(['name' => true, 'price_currency' => true], $fields->allowlist);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown SET key 'fields.price_amount'");
        $compiler->compileXml($xml);
    }

    private static function chain(string $second): string
    {
        return str_replace(
            [Writer::class, 'update="save"', 'column="CREATED_BY"', '</mapper>'],
            [ChainedWriter::class, 'update="save,revise"', 'column="creator_key"', $second . "\n</mapper>"],
            self::withWriteMap(self::WRITE),
        );
    }

    public function testSecondStatementCannotReintroduceAProtectedPathIntoTheSharedMask(): void
    {
        $xml = self::chain(<<<'XML'
            <update id="revise">
              UPDATE docs <set><if test="fields.creator">title = #{doc.title},</if></set> WHERE id = #{doc.id}
            </update>
            XML);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown SET key 'fields.creator'");
        (new MappingCompiler())->compileXml($xml);
    }

    public function testTwoWriteMapsInOneChainCannotResolveDifferentCreators(): void
    {
        $xml = self::chain(<<<'XML'
            <writeMap id="Revision" type="Test\Integration\PolicyColumns\Document">
              <field property="title" column="title"/>
              <field property="other" column="CREATED_BY"/>
            </writeMap>
            <update id="revise" writeMap="Revision">
              UPDATE docs <set><if test="fields.title">title = #{doc.title},</if></set> WHERE id = #{doc.id}
            </update>
            XML);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Duplicate policy column 'created_by'");
        (new MappingCompiler())->validateXml($xml);
    }

    public function testAnUpdateCannotReuseTheCreatorsColumnForTheEditor(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Duplicate policy column');
        (new MappingCompiler())->validateXml(str_replace('docs.created_by', 'other.UPDATED_BY', self::XML));
    }

    public function testAnEditorAliasCannotOverwriteTheCreatorProperty(): void
    {
        $write = str_replace(
            ['<field property="creator" column="created_by"/>', 'property="editor"'],
            ['', 'property="creator"'],
            self::WRITE,
        );
        $xml = str_replace('column="UPDATED_BY"', 'column="editor_key"', self::withWriteMap($write));
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("both creator and editor");
        (new MappingCompiler())->compileXml($xml);
    }

    public function testTenantParameterFallbackCannotReadAnAuditFieldOnDelete(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Integration\PolicyColumns" interface="Test\Integration\PolicyColumns\Remover"
                    tenantColumn="docs.org" tenantParam="owner" auditCreatedByColumn="created_by" auditActorParam="actor">
              <resultMap id="Doc" type="Test\Integration\PolicyColumns\Document" delete="drop">
                <id property="id" column="id"/>
                <result property="owner" column="tenant_key"/>
              </resultMap>
              <delete id="drop">DELETE FROM docs WHERE id = #{id}</delete>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $plan = $compiler->compileXml($xml)->writes->operations['Doc']->delete;
        self::assertSame('owner', $plan->steps[0]->policy->tenant);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('both tenant and audit');
        $compiler->compileXml(str_replace('tenant_key', 'CREATED_BY', $xml));
    }

    public function testHybridUpdateUsesTheSameChecksAndPlansAsXml(): void
    {
        $xml = substr(self::XML, 0, strpos(self::XML, '<update')) . '</mapper>';
        $compiler = new MappingCompiler();
        $parser = new MapperXmlParser();
        $hybrid = new Mapper('Test\Integration\PolicyColumns');
        $draft = $parser->parseDraft($xml, HybridWriter::class, true);
        (new AttributeParser())->collectInto($draft, HybridWriter::class);
        $compiler->validateDraft($draft);
        $direct = $compiler->compileXml($xml, HybridWriter::class, hybrid: $hybrid);
        $generator = new StubGenerator();
        self::assertSame($generator->generate($direct)->all(), $generator->generate($compiler->compileDraft($draft))->all());

        $invalid = str_replace('</resultMap>', '<result property="other" column="org"/></resultMap>', $xml);
        $draft = $parser->parseDraft($invalid, HybridWriter::class, true);
        (new AttributeParser())->collectInto($draft, HybridWriter::class);
        foreach ([
            fn() => $compiler->validateDraft($draft),
            fn() => $compiler->compileDraft($draft),
            fn() => $compiler->compileXml($invalid, HybridWriter::class, hybrid: $hybrid),
        ] as $check) {
            try {
                $check();
                self::fail('Hybrid mapping accepted a second tenant property.');
            } catch (MappingException $error) {
                self::assertSame('Doc', $error->definitionId);
                self::assertSame('other', $error->definitionProperty);
                self::assertSame(10, $error->xmlLine);
            }
        }
    }

    public function testRenamedReadColumnsKeepTheTenantAndAuthorsOnTheManagedDocument(): void
    {
        $xml = str_replace(
            [Writer::class, 'column="ORG"', 'column="UPDATED_BY"', '</mapper>'],
            [
                Documents::class, 'column="OwnerKey"', 'column="byEditor"',
                <<<'XML'
                <select id="find" resultMap="Doc">
                  SELECT id, title, org AS OwnerKey, created_by AS CREATED_BY, updated_by AS byEditor,
                         999 AS other
                  FROM docs WHERE id = #{id}
                </select>
                </mapper>
                XML,
            ],
            self::withWriteMap(self::WRITE),
        );
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE docs (id INT, title TEXT, org INT, created_by INT, updated_by INT, PRIMARY KEY (org, id))');
        $db->insert("INSERT INTO docs VALUES (1, 'first', 7, 11, 12), (1, 'other', 8, 21, 22)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $session = new SessionContext(tenant: 7, actor: 13);
        $mapper = PolicyColumnsRegistry::create($clients, $session);
        $tx = $db->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([Document::class => $mapper], $session), $tx);
        $doc = $mapper->find(1, 7);
        self::assertSame([7, 11, 12, 0], [$doc->owner, $doc->creator, $doc->editor, $doc->other]);
        self::assertSame(['title' => true], $mapper->updateFieldsAllowlist($doc));
        $snapshot = $session->snapshotMap->get(Document::class, '1');
        $rows = static fn() => $db->select('SELECT * FROM docs ORDER BY org');
        $before = $rows();
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $params) use (&$calls): void {
            if ($kind !== 'select') {
                $calls[] = [$sql, $params];
            }
        });

        foreach (['owner', 'creator', 'editor'] as $field) {
            self::assertSame([], $mapper->updateGraph($doc, [$field => true]));
            try {
                $work->markDirty($doc, ['title', $field]);
                self::fail("Accepted {$field} as a user field");
            } catch (\RuntimeException $error) {
                self::assertStringContainsString("Unknown update fields for " . Document::class . ": {$field}", $error->getMessage());
            }
        }
        self::assertSame(0, $work->pendingCount());
        $doc->creator = $doc->editor = 99;
        $work->flush();
        self::assertSame([], $calls);
        self::assertSame($before, $rows());
        self::assertSame($snapshot, $session->snapshotMap->get(Document::class, '1'));
        [$doc->creator, $doc->editor] = [11, 12];
        $doc->owner = 8;
        try {
            $mapper->updateGraph($doc, ['title' => true]);
            self::fail('The tenant check must read the mapped owner');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        self::assertSame([], $calls);
        self::assertSame($snapshot, $session->snapshotMap->get(Document::class, '1'));
        $doc->owner = 7;
        $doc->title = 'edited';
        $tx->beginTransaction();
        $mapper->updateGraph($doc, ['creator' => true, 'title' => true]);
        self::assertSame([11, 13], [$doc->creator, $doc->editor]);
        self::assertSame($mapper->snapshotEntity($doc), $session->snapshotMap->get(Document::class, '1'));
        self::assertSame(13, $rows()[0]['updated_by']);
        $tx->rollBack();
        self::assertSame($before, $rows());
        self::assertSame(['edited', 7, 11, 12], [$doc->title, $doc->owner, $doc->creator, $doc->editor]);
        self::assertSame($snapshot, $session->snapshotMap->get(Document::class, '1'));
        self::assertSame($doc, $session->identityMap->get(Document::class, '1'));

        $session->setActor(14);
        $work->markDirty($doc, ['title']);
        $session->setActor(15);
        $work->flush();
        $work->flush();
        $sql = 'UPDATE docs SET title = :doc__title, updated_by = :actor WHERE id = :doc__id AND docs.org = :tenant';
        $values = ['doc__title' => 'edited', 'doc__id' => 1];
        self::assertSame([
            [$sql, $values + ['actor' => 13, 'tenant' => 7]],
            [$sql, $values + ['actor' => 14, 'tenant' => 7]],
        ], $calls);
        self::assertSame([
            ['id' => 1, 'title' => 'edited', 'org' => 7, 'created_by' => 11, 'updated_by' => 14],
            $before[1],
        ], $rows());
        self::assertSame([7, 11, 14], [$doc->owner, $doc->creator, $doc->editor]);
        self::assertSame($doc, $session->identityMap->get(Document::class, '1'));
        self::assertSame($mapper->snapshotEntity($doc), $session->snapshotMap->get(Document::class, '1'));
    }
}
