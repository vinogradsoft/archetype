<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\Assert;

final class PredicateDocument
{
    public int $id = 1;
    public string $title = 'edited';
    public int $org = 7;
    public int $creator = 11;
    public int $editor = 12;
    public string $lookup = 'docs.id';
    public array $ids = [1, 3];
}

interface LookupWriter
{
    public function save(PredicateDocument $doc, int $tenant, int $actor): void;
}

interface ListWriter
{
    public function save(PredicateDocument $doc, array $ids, int $tenant, int $actor): void;
}

/** Compare the generated UPDATE and its effects with the equivalent literal predicate. */
final class FullUpdatePredicate
{
    public static function check(ClientRegistry $clients, bool $fixed, bool $list): void
    {
        $db = $clients->get('default');
        $target = $db->providerCapabilities()->dialect;
        $db->update('CREATE TEMPORARY TABLE docs (id INT, title TEXT, org INT, created_by INT, updated_by INT, PRIMARY KEY (org, id))');
        $interface = $list ? ListWriter::class : LookupWriter::class;
        $predicates = $list ? [
            'List' => 'WHERE id IN <foreach collection="ids" item="k" open="(" separator="," close=")" empty="error">#{k}</foreach>',
            'Open' => '<foreach collection="ids" item="k" open="WHERE id IN (" separator="," close=")" empty="error">#{k}</foreach>',
        ] : [
            'Literal' => 'WHERE docs.id = #{doc.id}',
            'Lookup' => 'WHERE ${doc.lookup} = #{doc.id}',
        ];
        $reference = null;
        foreach ($predicates as $case => $predicate) {
            $prefix = $case . $target->name . ($fixed ? 'Fixed' : 'Auto');
            $options = $case === 'Lookup' ? 'textSubstitution="identifier"' : '';
            $xml = <<<XML
                <mapper namespace="Test\\Generated\\Predicate" classPrefix="{$prefix}" interface="{$interface}"
                        tenantColumn="docs.org" tenantParam="tenant" auditActorParam="actor"
                        auditCreatedByColumn="created_by" auditUpdatedByColumn="updated_by">
                  <resultMap id="Doc" type="Test\\Support\\PredicateDocument" update="save">
                    <id property="id" column="id"/>
                    <result property="title" column="title"/>
                    <result property="org" column="org"/>
                    <result property="creator" column="created_by"/>
                    <result property="editor" column="updated_by"/>
                    <result property="lookup" column="lookup"/>
                    <result property="ids" column="ids"/>
                  </resultMap>
                  <update id="save" {$options}>UPDATE docs SET title = #{doc.title} {$predicate}</update>
                </mapper>
                XML;
            $mapping = (new MappingCompiler())->compileXml($xml, dialect: $fixed ? $target : null);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext(tenant: 7, actor: 13));
            $db->delete('DELETE FROM docs');
            $db->insert("INSERT INTO docs VALUES (1, 'one', 7, 11, 12), (2, 'two', 7, 31, 32), (1, 'other', 8, 21, 22)");
            $writes = [];
            $db->setLogger(static function ($kind, $sql, $params) use (&$writes): void {
                if ($kind === 'update') {
                    $writes[] = [$sql, $params];
                }
            });
            $doc = new PredicateDocument();
            if ($list) {
                $empty = new PredicateDocument();
                $empty->ids = [];
                try {
                    $mapper->updateGraph($empty);
                    Assert::fail('Expected the empty list to abort the update');
                } catch (\RuntimeException $error) {
                    Assert::assertSame('Empty collection in foreach', $error->getMessage());
                }
                Assert::assertSame([], $writes);
                Assert::assertSame(12, $empty->editor);
            }
            $mapper->updateGraph($doc);
            Assert::assertSame([7, 11, 13], [$doc->org, $doc->creator, $doc->editor]);
            Assert::assertSame([
                ['id' => 1, 'title' => 'edited', 'org' => 7, 'created_by' => 11, 'updated_by' => 13],
                ['id' => 2, 'title' => 'two', 'org' => 7, 'created_by' => 31, 'updated_by' => 32],
                ['id' => 1, 'title' => 'other', 'org' => 8, 'created_by' => 21, 'updated_by' => 22],
            ], $db->select('SELECT * FROM docs ORDER BY org, id'));
            Assert::assertCount(1, $writes);
            if ($reference === null) {
                $reference = $writes;
            } else {
                Assert::assertSame($reference, $writes);
            }
        }
    }
}
