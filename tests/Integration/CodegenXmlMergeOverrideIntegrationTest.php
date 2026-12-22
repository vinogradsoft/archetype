<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeTool;
use Archetype\XmlMerge\XmlMergeService;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class CodegenXmlMergeOverrideIntegrationTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/xml/merge';

    public static function xmlInputs(): iterable
    {
        yield 'parsed directly' => ['Direct'];
        yield 'after XML merge' => ['Merged'];
    }

    /** @dataProvider xmlInputs */
    public function testXmlSeparatorsSurviveIncludesAndConditions(string $mode): void
    {
        $xml = str_replace('SpaceMode', 'Space' . $mode, <<<'XML'
<mapper namespace="Test\Generated\SpaceMode" interface="Test\Integration\SpaceQueries">
  <sql id="a">A</sql>
  <sql id="b">B</sql>
  <sql id="spaced"><include refid="a"/>  <include refid="b"/></sql>
  <sql id="tight"><include refid="a"/><include refid="b"/></sql>
  <select id="words" resultType="array">
    SELECT '<include refid="spaced"/>' AS spaced, '<include refid="tight"/>' AS tight
    <where><if test="a != null">1 = #{a}</if> <if test="b != null">AND 2 = #{b}</if></where>
  </select>
</mapper>
XML);
        if ($mode === 'Merged') {
            $input = tempnam(sys_get_temp_dir(), 'archetype-spaces-');
            try {
                file_put_contents($input, $xml);
                $result = (new XmlMergeService())->mergeFiles([$input]);
                $xml = $result->mergedXml['Test\Generated\SpaceMerged'];
            } finally {
                unlink($input);
            }
        }
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $registry = $mapping->mapper->getNamespace() . '\\Space' . $mode . 'Registry';
        $queries = $registry::create($clients, new SessionContext());
        $expected = [['spaced' => 'A  B', 'tight' => 'AB']];
        self::assertSame($expected, $queries->words(null, null));
        self::assertSame($expected, $queries->words(1, 2));
        self::assertSame([], $queries->words(1, 3));
        self::assertSame([], $queries->words(null, 3));
    }

    public function testMultiFileOverrideAffectsGeneratedDataAccessSql(): void
    {
        $files = glob(self::FIXTURES . '/ok/*/*.xml');
        self::assertIsArray($files);
        self::assertCount(2, $files);
        $merge = (new XmlMergeService())->mergeFiles(array_map('realpath', $files));
        $mapping = (new MappingCompiler())->compileXml($merge->mergedXml['Archetype\Codegen\User\ExampleUser']);
        $output = (new StubGenerator())->generate($mapping)->all();

        $path = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        self::assertArrayHasKey($path, $output);
        self::assertStringContainsString('active = 1', $output[$path]);
    }

    public function testStrictMergeRejectsAChangeFromSelectToUpdate(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('getUser');
        (new XmlMergeTool())->execute(new XmlMergeOptions([self::FIXTURES . '/conflict'], strict: true));
    }
}

interface SpaceQueries
{
    public function words(?int $a, ?int $b): array;
}
