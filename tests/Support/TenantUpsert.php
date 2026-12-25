<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use PHPUnit\Framework\Assert;

interface ScopedTags
{
    #[Insert('INSERT INTO scoped_tags (id, note) VALUES (#{id}, #{note})')]
    public function add(int $id, string $note, int $org, int $actor): void;
    public function put(int $id, string $note, int $org, int $actor): int;
    public function keep(int $id, string $note, int $org, int $actor): ?int;
    public function pair(int $id, string $note, int $other, string $text, int $org, int $actor): bool;
    public function many(iterable $items, int $org, int $actor): bool;
}

/** One executable contract for SQLite and PostgreSQL, including the ordinary hybrid INSERT. */
final class TenantUpsert
{
    public static function check(ClientRegistry $clients): void
    {
        $db = $clients->get('default');
        $target = $db->providerCapabilities()->dialect;
        $db->update('CREATE TEMPORARY TABLE scoped_tags (
            org_id INT NOT NULL, id INT NOT NULL, note VARCHAR(32) NOT NULL UNIQUE,
            created_by INT NOT NULL, updated_by INT NOT NULL, PRIMARY KEY (org_id, id)
        )');
        $source = file_get_contents(ProjectRoot::path('tests/fixtures/xml/examples/tenant-upsert.xml'));
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        foreach (['Auto' => null, 'Fixed' => $target] as $mode => $dialect) {
            $name = 'Test\Generated\Tags' . $target->name . $mode;
            $xml = str_replace('App\\Tags', $name, $source);
            $definition = new Mapper($name);
            $draft = (new MapperXmlParser())->parseDraft($xml, dialect: $dialect);
            $compiler->validateDraft($draft);
            (new AttributeParser())->collectInto($draft, ScopedTags::class, $definition);
            $mapping = $compiler->compileDraft($draft);
            $direct = $compiler->compileXml($xml, ScopedTags::class, hybrid: $definition, dialect: $dialect);
            $files = $generator->generate($mapping);
            Assert::assertSame($generator->generate($direct)->all(), $files->all());
            GeneratedClasses::load($files);
            $tags = new ($mapping->symbols->repository)(($mapping->symbols->registry)::create($clients, new SessionContext()));
            $db->delete('DELETE FROM scoped_tags');
            $calls = [];
            $db->setLogger(static function (string $kind, string $sql, ?array $values) use (&$calls): void {
                $calls[] = [$kind, $sql, $values];
            });
            $tags->add(7, 'first', 1, 10);
            Assert::assertSame(7, $tags->put(7, 'second', 2, 20));
            Assert::assertSame(7, $tags->put(7, 'edited', 1, 11));
            Assert::assertNull($tags->keep(8, 'second', 1, 12));
            Assert::assertSame(8, $tags->keep(8, 'third', 1, 13));
            Assert::assertTrue($tags->pair(7, 'revised', 8, 'fourth', 2, 21));
            Assert::assertTrue($tags->many([['id' => 8, 'note' => 'fifth'], ['id' => 9, 'note' => 'sixth']], 1, 14));
            $db->setLogger(null);

            $insert = 'INSERT INTO scoped_tags (id, note, created_by, updated_by, org_id) VALUES (:id, :note, :actor, :actor, :org)';
            $update = $insert . ' ON CONFLICT (id, ORG_ID) DO UPDATE SET note = EXCLUDED.note, updated_by = EXCLUDED.updated_by RETURNING id';
            $keep = $insert . ' ON CONFLICT (note) DO NOTHING RETURNING id';
            $clause = ' ON CONFLICT (org_id, id) DO UPDATE SET note = EXCLUDED.note';
            $bulk = strtr($insert, [':id' => ':items__id', ':note' => ':items__note']) . $clause;
            Assert::assertSame([
                ['insert', $insert, ['id' => 7, 'note' => 'first', 'org' => 1, 'actor' => 10]],
                ['insert', $update, ['id' => 7, 'note' => 'second', 'org' => 2, 'actor' => 20]],
                ['insert', $update, ['id' => 7, 'note' => 'edited', 'org' => 1, 'actor' => 11]],
                ['insert', $keep, ['id' => 8, 'note' => 'second', 'org' => 1, 'actor' => 12]],
                ['insert', $keep, ['id' => 8, 'note' => 'third', 'org' => 1, 'actor' => 13]],
                ['insert', $insert . ', (:other, :text, :actor, :actor, :org)' . $clause,
                    ['id' => 7, 'note' => 'revised', 'other' => 8, 'text' => 'fourth', 'org' => 2, 'actor' => 21]],
                ['insert', $bulk, ['items__id' => 8, 'items__note' => 'fifth', 'org' => 1, 'actor' => 14]],
                ['insert', $bulk, ['items__id' => 9, 'items__note' => 'sixth', 'org' => 1, 'actor' => 14]],
            ], $calls);
            Assert::assertSame([
                ['org_id' => 1, 'id' => 7, 'note' => 'edited', 'created_by' => 10, 'updated_by' => 11],
                ['org_id' => 1, 'id' => 8, 'note' => 'fifth', 'created_by' => 13, 'updated_by' => 13],
                ['org_id' => 1, 'id' => 9, 'note' => 'sixth', 'created_by' => 14, 'updated_by' => 14],
                ['org_id' => 2, 'id' => 7, 'note' => 'revised', 'created_by' => 20, 'updated_by' => 20],
                ['org_id' => 2, 'id' => 8, 'note' => 'fourth', 'created_by' => 21, 'updated_by' => 21],
            ], $db->select('SELECT * FROM scoped_tags ORDER BY org_id, id'));
        }
    }
}
