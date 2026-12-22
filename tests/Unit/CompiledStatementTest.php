<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Planning\CompiledDml;
use Archetype\Codegen\Planning\CompiledSelect;
use Archetype\Codegen\Planning\DmlResult;
use Archetype\Codegen\Planning\SelectResult;
use Archetype\Diagnostics\StatementExplanation;
use PHPUnit\Framework\TestCase;

interface PlannedMethods
{
    public function label(int $right, int $left): ?string;
    public function keys(): iterable;
    public function counts(): array;
    public function add(int $id): ?int;
    public function rename(string $label): void;
    public function remove(): bool;
}

interface PlannedRowCount
{
    public function touch(): int;
}

final class CompiledStatementTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="Test\Generated\Planned" interface="Test\Unit\PlannedMethods">
  <insert id="add">
    INSERT INTO tags (id) VALUES (#{id})
    <selectKey resultType="int">SELECT #{id}</selectKey>
  </insert>
  <select id="label" resultType="string">SELECT 'default' WHERE #{left} > #{right}</select>
  <select id="keys" stream="true" resultType="int">SELECT id FROM tags</select>
  <select id="label" profile="archive" client="history" resultType="string">
    SELECT 'archive' WHERE #{right} &lt; #{left}
  </select>
  <select id="counts" resultType="int" cacheTtl="30" cacheRegion="totals" cacheMode="get">
    SELECT COUNT(*) FROM tags
  </select>
  <update id="rename">UPDATE tags SET label = #{label}</update>
  <delete id="remove">DELETE FROM tags</delete>
</mapper>
XML;

    public function testIndexContainsOnlySelectedDeclarationsAndTheirOwnInputs(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML, profile: 'archive');
        self::assertSame(['add', 'label', 'keys', 'counts', 'rename', 'remove'], array_keys($mapping->statements));
        self::assertSame(array_keys($mapping->mapper->getStatements()), array_keys($mapping->statements));
        foreach ($mapping->statements as $id => $statement) {
            self::assertSame($id, $statement->id);
            self::assertSame($mapping->mapper->getInterface()->methods[$id], $statement->signature);
            self::assertSame($statement, $mapping->statement($id));
            self::assertInstanceOf($statement->kind === 'select' ? CompiledSelect::class : CompiledDml::class, $statement);
            foreach ($statement->sql->primary->bindings as $source) {
                self::assertSame($source, $statement->bindings->input($source)->path);
            }
        }
        $label = $mapping->select('label');
        self::assertSame('archive', $label->profile);
        self::assertSame('history', $label->client);
        self::assertSame(['right', 'left'], $label->parameterOrder);
        self::assertSame(['right', 'left'], array_keys($label->sql->primary->bindings));
        self::assertSame(SelectResult::Value, $label->result);
        self::assertTrue($label->allowsNull);
        self::assertNull($mapping->select('keys')->profile);
        self::assertSame(SelectResult::Values, $mapping->select('keys')->result);
        $counts = $mapping->select('counts');
        self::assertSame(SelectResult::Values, $counts->result);
        self::assertTrue($counts->queryCache->read);
        self::assertNull($counts->queryCache->writeTtl);
        self::assertSame(DmlResult::Void, $mapping->dml('rename')->result);
        self::assertSame([], $mapping->dml('rename')->invalidateQueries);
        self::assertSame(DmlResult::Changed, $mapping->dml('remove')->result);
        $insert = $mapping->dml('add');
        self::assertSame(DmlResult::SelectKey, $insert->result);
        self::assertSame('int', $insert->keyType);
        self::assertSame('SELECT :id', $insert->sql->selectKey->primary->sql);
        self::assertSame(['id' => 'id'], $insert->sql->selectKey->primary->bindings);
        self::assertStringNotContainsString("SELECT 'default'", serialize($mapping->statements));
    }

    public function testIntegerRowCountsAreNotGeneratedKeys(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\RowCount" interface="Test\Unit\PlannedRowCount">
  <update id="touch">UPDATE tags SET label = 'new'</update>
</mapper>
XML);
        $statement = $mapping->dml('touch');
        self::assertSame(DmlResult::RowCount, $statement->result);
        self::assertNull($statement->keyType);
        self::assertTrue($statement->direct->isEmpty());
    }

    public function testRenderingAndExplanationReuseTheSelectedPlans(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $label = $mapping->select('label');
        $generator = new StubGenerator();
        $before = serialize($mapping);
        $files = $generator->generate($mapping)->all();
        $report = StatementExplanation::describe($mapping, 'label');
        self::assertSame(['right', 'left'], $report['parameters']);
        self::assertSame(['left', 'right'], array_column($report['variants']['default']['bindings'], 'key'));
        self::assertSame('value', $report['result']);
        self::assertTrue($report['allowsNull']);
        self::assertSame($label->sql->primary->sql, $report['variants']['default']['sql']);
        self::assertStringContainsString($label->sql->primary->sql, $files['Test/Generated/Planned/PlannedDataAccess.php']);
        self::assertStringNotContainsString("SELECT 'archive'", implode('', $files));
        self::assertSame($files, $generator->generate($mapping)->all());
        self::assertSame($label, $mapping->statement('label'));
        self::assertSame($before, serialize($mapping));
        $repository = $files['Test/Generated/Planned/PlannedRepository.php'];
        preg_match_all('/public function (\w+)\(/', $repository, $methods);
        self::assertSame(['__construct', 'label', 'keys', 'counts', 'add', 'rename', 'remove'], $methods[1]);
    }

    public function testInactiveMethodsCannotBeResolvedById(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="App\Selected">
  <select id="foreign" profile="other" resultType="int">SELECT #{hidden}</select>
  <select id="visible" resultType="array">SELECT 1</select>
</mapper>
XML);
        self::assertSame(['visible'], array_keys($mapping->statements));
        self::assertSame(SelectResult::Rows, $mapping->select('visible')->result);
        $this->expectException(\OutOfBoundsException::class);
        $this->expectExceptionMessage('foreign');
        StatementExplanation::describe($mapping, 'foreign');
    }

    public function testSecondaryReadCannotResolveToAWrite(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("Expected a SELECT for 'add'");
        $mapping->select('add');
    }

    public function testWriteStepCannotResolveToARead(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("Expected a write for 'keys'");
        $mapping->dml('keys');
    }

    public function testMethodPlansHaveOnePublicIndex(): void
    {
        foreach (['bindings', 'sql', 'reads', 'writeGraph'] as $field) {
            self::assertFalse(property_exists(CompiledMapping::class, $field));
        }
    }
}
