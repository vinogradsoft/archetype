<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class Label
{
    public int $id;
}

interface LabelRepository
{
    public function find(int $id): Label;
    public function save(int $id): void;
    public function executeSaveDml(int $id): void;
}

final class CodegenMapperNameCollisionTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Unit" classPrefix="Labels" interface="Test\Unit\LabelRepository">
          <resultMap id="Label" type="Test\Unit\Label" insert="save">
            <id property="id" column="id" cast="int"/>
          </resultMap>
          <select id="find" resultMap="Label">SELECT id FROM labels WHERE id = #{id}</select>
          <insert id="save">INSERT INTO labels(id) VALUES (#{id})</insert>
          <delete id="executeSaveDml">DELETE FROM labels WHERE id = #{id}</delete>
        </mapper>
        XML;

    public static function conflictingClasses(): iterable
    {
        yield 'same name across emitters' => [
            '<projection id="Page"><field name="id" column="id"/></projection><pagination id="Page"/>',
        ];
        yield 'mapper' => ['<pagination id="PostsMapper"/>'];
        yield 'registry ignoring case' => ['<pagination id="postsregistry"/>'];
        yield 'same kind ignoring case' => ['<pagination id="Page"/><pagination id="page"/>'];
        yield 'same PSR-0 destination' => ['<pagination id="Page_By"/><pagination id="Page__By"/>'];
    }

    /** @dataProvider conflictingClasses */
    public function testConflictingGeneratedClassesFailBeforeOneCanReplaceAnother(string $definitions): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Generation collision');
        $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Example\Conflict" classPrefix="Posts">$definitions</mapper>
XML);
        (new StubGenerator())->generate($mapping);
    }

    public static function mappedNames(): iterable
    {
        yield 'entity' => ['label', 'Label'];
        yield 'repository contract' => ['LabelRepository', 'LabelRepository'];
    }

    /** @dataProvider mappedNames */
    public function testGeneratedFilesCannotReplaceDeclaredMappingTypes(string $page, string $expected): void
    {
        $xml = str_replace('</mapper>', '<pagination id="' . $page . '"/></mapper>', self::XML);
        $mapping = (new MappingCompiler())->compileXml($xml);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('mapped type Test\Unit\\' . $expected);
        (new StubGenerator())->generate($mapping);
    }

    public function testAMappedGlobalTypeBeginningWithAnUnderscoreIsNotAnOutputPath(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Example\Read">
  <resultMap id="Record" type="_ExternalRecord"><id property="id" column="id"/></resultMap>
</mapper>
XML);
        $files = (new StubGenerator())->generate($mapping);
        self::assertArrayHasKey('Example/Read/ReadMapper.php', $files);
    }

    public function testConventionalRepositorySuffixIgnoresCaseOfInterfaceName(): void
    {
        $xml = str_replace('classPrefix="Labels"', 'classPrefix="label"', self::XML);
        $mapping = (new MappingCompiler())->compileXml($xml);
        $files = (new StubGenerator())->generate($mapping);
        self::assertArrayHasKey('Test/Unit/labelRepositoryImpl.php', $files);
        self::assertArrayNotHasKey('Test/Unit/labelRepository.php', $files);
    }

    public static function invalidClassNames(): iterable
    {
        yield ['<pagination id="self"/>', 'pagination'];
        yield ['<criteria id="Class" resultMap="Label"><field name="id" column="id" ops="eq"/></criteria>', 'criteria'];
        yield ['<projection id="String"><field name="id" column="id"/></projection>', 'projection'];
    }

    /** @dataProvider invalidClassNames */
    public function testQueryDefinitionsMustNameValidPhpClasses(string $definition, string $kind): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Invalid {$kind} id");
        (new MapperXmlParser())->parseString(<<<XML
<mapper namespace="Example\Naming">
  <resultMap id="Label" type="Test\Unit\Label"><id property="id" column="id"/></resultMap>
  $definition
</mapper>
XML);
    }

    public function testTwoMappersSameNamespaceDoNotCollide(): void
    {
        $compiler = new MappingCompiler();
        $mapperUser = $compiler->compileFile($this->rootPath('tests/fixtures/xml/mapper/mapper-name-same-namespace-user.xml'));
        $mapperPost = $compiler->compileFile($this->rootPath('tests/fixtures/xml/mapper/mapper-name-same-namespace-post.xml'));

        $generator = new StubGenerator();
        $filesUser = $generator->generate($mapperUser);
        $filesPost = $generator->generate($mapperPost);

        $overlap = array_values(array_intersect(array_keys($filesUser), array_keys($filesPost)));
        $this->assertSame([], $overlap);

        $this->assertArrayHasKey('Archetype/Codegen/Post/ExampleMulti/UserMapper.php', $filesUser);
        $this->assertArrayHasKey('Archetype/Codegen/Post/ExampleMulti/PostMapper.php', $filesPost);
    }

    public function testUnderscoredLazyPropertyAndItsGeneratedLoaderCollide(): void
    {
        $xml = file_get_contents($this->rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-lazy.xml'));
        $xml = str_replace(
            ['property="comments"', '</mapper>'],
            ['property="post_comments"', '<select id="loadPostComments" resultType="int">SELECT 1</select></mapper>'],
            $xml,
        );
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("lazy loader for relation 'PostMap.post_comments'");
        (new MapperXmlParser())->parseString($xml);
    }

    public function testStatementNameIsAvailableWhenNoPrivateExecutionMethodIsGenerated(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $code = (new StubGenerator())->generate($mapping)['Test/Unit/LabelsMapper.php'];
        self::assertStringContainsString('public function executeSaveDml(', $code);
        self::assertSame(1, substr_count($code, 'function executeSaveDml('));
    }

    public function testStatementCannotShadowAnActualGraphExecutionMethod(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("statement execution helper for statement 'save'");
        (new MapperXmlParser())->parseString(str_replace('id="find"', 'id="find" lookup="primaryKey"', self::XML));
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
