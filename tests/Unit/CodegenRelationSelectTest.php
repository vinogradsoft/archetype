<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

class FrozenProfile
{
    public int $id;
    public readonly string $name;
}

final class ProfileOwner
{
    public int $id;
    public FrozenProfile $profile;
}

interface FrozenProfiles
{
    public function owner(): ProfileOwner;
    public function profile(int $id): FrozenProfile;
}

final class CodegenRelationSelectTest extends TestCase
{
    public function testLazyProxyCannotReloadAReadonlySlotAfterRollback(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Cannot reload readonly property Test\Unit\FrozenProfile::$name');
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Example\Frozen" interface="Test\Unit\FrozenProfiles">
              <resultMap id="Owner" type="Test\Unit\ProfileOwner">
                <id property="id" column="id"/>
                <association property="profile" select="profile" column="id" lazy="true"/>
              </resultMap>
              <resultMap id="Profile" type="Test\Unit\FrozenProfile">
                <id property="id" column="id"/>
                <result property="name" column="name"/>
              </resultMap>
              <select id="owner" resultMap="Owner">SELECT id FROM owners</select>
              <select id="profile" resultMap="Profile">SELECT id,name FROM profiles WHERE id=#{id}</select>
            </mapper>
            XML);
    }

    public function testLazyAndBatchAreMutuallyExclusiveOnEveryDraftCheck(): void
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-batch.xml'));
        $draft = (new MapperXmlParser())->parseDraft(str_replace('batch="true"', 'batch="true" lazy="true"', $xml));
        $compiler = new MappingCompiler();
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail('Accepted two load modes for one secondary read.');
            } catch (MappingException $error) {
                self::assertStringContainsString('lazy is not allowed when batch="true"', $error->description);
                self::assertSame('CommentMap', $error->definitionId);
                self::assertSame('author', $error->definitionProperty);
                self::assertStringContainsString('property="author"', explode("\n", $xml)[$error->xmlLine - 1]);
            }
        }
    }

    public function testRelationSelectRequiresColumn(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-missing-column.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testRelationSelectParamCountFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-bad-params.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testRelationSelectCollectionReturnFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-bad-return.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testRelationBatchRequiresResultMap(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-batch-missing-resultmap.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testRelationBatchRequiresColumnInResultMap(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-batch-missing-column.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testRelationBatchRequiresIterableParamType(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-batch-bad-param-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testRelationSelectCompositeParamMappingFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-composite-bad-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testRelationBatchCompositeRequiresBatchSelectId(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-batch-composite-missing-batch-id.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testRelationBatchParamMismatchFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-batch-bad-batch-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }
}
