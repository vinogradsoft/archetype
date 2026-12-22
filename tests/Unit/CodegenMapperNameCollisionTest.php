<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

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

interface LabelKeyRepository
{
    public function create(Label $target): int;
    public function transactionExecutor(): array;
}

final class CodegenMapperNameCollisionTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Unit" classPrefix="Labels" interface="Test\Unit\LabelRepository">
          <resultMap id="Label" type="Test\Unit\Label">
            <id property="id" column="id" cast="int"/>
          </resultMap>
          <select id="find" resultMap="Label">SELECT id FROM labels WHERE id = #{id}</select>
          <insert id="save">INSERT INTO labels(id) VALUES (#{id})</insert>
          <delete id="executeSaveDml">DELETE FROM labels WHERE id = #{id}</delete>
        </mapper>
        XML;

    public function testKeyRecipientEnablesTransactionHelperBeforeCollisionChecks(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("'transactionExecutor' (data-access infrastructure)");
        (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\LabelKeys" interface="Test\Unit\LabelKeyRepository">
  <insert id="create" keyProperty="target.id">INSERT INTO labels(name) VALUES ('new')</insert>
  <select id="transactionExecutor" resultType="array">SELECT 1</select>
</mapper>
XML);
    }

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
    public function testConflictingGeneratedClassesFailDuringCompilation(string $definitions): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Generation collision');
        (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Example\Conflict" classPrefix="Posts">$definitions</mapper>
XML);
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
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('mapped type Test\Unit\\' . $expected);
        (new MappingCompiler())->compileXml($xml);
    }

    public function testOnlyMethodsActuallyEmittedByEmbeddablesAreReserved(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Example\Read">
  <embeddableMap id="Part" type="Example\Address"><result property="city" column="city"/></embeddableMap>
  <resultMap id="Record" type="Example\EmbeddableAddress"><id property="id" column="id"/></resultMap>
</mapper>
XML);
        $code = (new StubGenerator())->generate($mapping)->all()['Example/Read/ReadObjectConstructor.php'];
        $constructor = new GeneratedClassSource($code, $mapping->symbols->objectConstructor);
        self::assertFalse($constructor->hasMethod('refEmbeddableAddress'));
        self::assertStringContainsString(
            'static $ref = new \ReflectionClass(\Example\EmbeddableAddress::class);',
            $constructor->publicMethod('buildForEmbeddableAddress')
        );
        self::assertStringStartsWith(
            'private static function buildEmbeddableForAddress(',
            $constructor->privateMethod('buildEmbeddableForAddress')
        );
    }

    public function testOnlyActiveCacheHelperNamesAreReserved(): void
    {
        $xml = <<<'XML'
<mapper namespace="Example\Read">
  <resultMap id="Record" type="Example\Record"><id property="id" column="id"/></resultMap>
  <select id="L2EntityCacheLoadRow" resultType="int">SELECT 1</select>
</mapper>
XML;
        $compiler = new MappingCompiler();
        $compiler->compileXml($xml);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('L2EntityCacheLoadRow');
        $compiler->compileXml(str_replace('<resultMap ', '<resultMap cacheUsage="read_only" cacheRegion="records" ', $xml));
    }

    public function testAMappedGlobalTypeBeginningWithAnUnderscoreIsNotAnOutputPath(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Example\Read">
  <resultMap id="Record" type="_ExternalRecord"><id property="id" column="id"/></resultMap>
</mapper>
XML);
        $files = (new StubGenerator())->generate($mapping)->all();
        self::assertArrayHasKey('Example/Read/ReadMapper.php', $files);
    }

    public function testConventionalRepositorySuffixIgnoresCaseOfInterfaceName(): void
    {
        $xml = str_replace('classPrefix="Labels"', 'classPrefix="label"', self::XML);
        $mapping = (new MappingCompiler())->compileXml($xml);
        $files = (new StubGenerator())->generate($mapping)->all();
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
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Invalid {$kind} id");
        (new MappingCompiler())->validateXml(<<<XML
<mapper namespace="Example\Naming">
  <resultMap id="Label" type="Test\Unit\Label"><id property="id" column="id"/></resultMap>
  $definition
</mapper>
XML);
    }

    public function testTwoMappersSameNamespaceDoNotCollide(): void
    {
        $compiler = new MappingCompiler();
        $mapperUser = $compiler->compileFile(ProjectRoot::path('tests/fixtures/xml/mapper/mapper-name-same-namespace-user.xml'));
        $mapperPost = $compiler->compileFile(ProjectRoot::path('tests/fixtures/xml/mapper/mapper-name-same-namespace-post.xml'));

        $generator = new StubGenerator();
        $filesUser = $generator->generate($mapperUser)->all();
        $filesPost = $generator->generate($mapperPost)->all();

        $overlap = array_values(array_intersect(array_keys($filesUser), array_keys($filesPost)));
        $this->assertSame([], $overlap);

        $this->assertArrayHasKey('Archetype/Codegen/Post/ExampleMulti/UserMapper.php', $filesUser);
        $this->assertArrayHasKey('Archetype/Codegen/Post/ExampleMulti/PostMapper.php', $filesPost);
    }

    public function testUnderscoredLazyPropertyAndItsGeneratedLoaderCollide(): void
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-lazy.xml'));
        $xml = str_replace(
            ['property="comments"', '</mapper>'],
            ['property="post_comments"', '<select id="loadPostComments" resultType="int">SELECT 1</select></mapper>'],
            $xml,
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("lazy loader for relation 'PostMap.post_comments'");
        (new MappingCompiler())->validateXml($xml);
    }

    public function testStatementNameIsAvailableWhenNoPrivateExecutionMethodIsGenerated(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $code = (new StubGenerator())->generate($mapping)->all()['Test/Unit/LabelsMapper.php'];
        $mapper = new GeneratedClassSource($code, $mapping->symbols->mapper);
        $delete = $mapper->publicMethod('executeSaveDml');
        self::assertStringStartsWith('public function executeSaveDml(int $id): void', $delete);
        self::assertStringContainsString('$this->dataAccess->executeSaveDml($id);', $delete);
    }

    public function testOnlyMapsWithIdentityReserveTypedAttachAndMergeMethods(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="App\Cards">
              <resultMap id="Summary" type="App\Preview"><result property="title" column="title"/></resultMap>
              <resultMap id="Record" type="App\Card"><id property="id" column="id"/></resultMap>
              <select id="attachPreview" resultType="int">SELECT 1</select>
              <select id="attach" resultType="int">SELECT 2</select>
            </mapper>
            XML);
        self::assertSame(['Record' => $mapping->mapper->getResultMap('Record')], $mapping->symbols->identityMaps);
        self::assertFalse($mapping->symbols->attachMerge);
        $files = (new StubGenerator())->generate($mapping)->all();
        $mapper = new GeneratedClassSource($files['App/Cards/CardsMapper.php'], $mapping->symbols->mapper);
        self::assertTrue($mapper->hasMethod('attachCard'));
        self::assertTrue($mapper->hasMethod('mergeCard'));
        self::assertFalse($mapper->hasMethod('mergePreview'));
        self::assertFalse($mapper->hasMethod('merge'));
        self::assertStringContainsString('$this->dataAccess->attachPreview(', $mapper->publicMethod('attachPreview'));
    }

    public function testStatementCannotShadowAnActualGraphExecutionMethod(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("statement execution helper for statement 'save'");
        (new MappingCompiler())->validateXml(str_replace('id="Label"', 'id="Label" insert="save"', self::XML));
    }
}
