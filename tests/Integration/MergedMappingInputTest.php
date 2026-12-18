<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cli\ArchetypeApplication;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Tool\CodegenOptions;
use Archetype\Tool\CodegenTool;
use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use Archetype\Tool\XmlMergeOptions;
use Archetype\Tool\XmlMergeTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Test\Generated\Weather\WeatherRegistry;
use Test\Support\SqliteAccess;

final class MergedMappingInputTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/xml/merge';
    private const string WEATHER = self::FIXTURES . '/weather';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/archetype-merged-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        $paths = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            if ($path->isDir() && !$path->isLink()) {
                rmdir($path->getPathname());
            } else {
                unlink($path->getPathname());
            }
        }
        rmdir($this->dir);
    }

    public function testPackageModuleAndApplicationProduceTheSamePhpAndQueriesAsTheirExport(): void
    {
        $export = $this->dir . '/export';
        $merge = (new XmlMergeTool())->execute(new XmlMergeOptions(self::WEATHER, $export, strict: true));
        self::assertSame(['Test\Generated\Weather'], $merge->mapperKeys);
        self::assertCount(1, $merge->writtenFiles);
        $origins = array_column($merge->origins, 'sourceFile', 'id');
        $package = realpath(self::WEATHER . '/10-package/stations.xml');
        $module = realpath(self::WEATHER . '/20-module/stations.xml');
        $app = realpath(self::WEATHER . '/30-app/stations.xml');
        self::assertSame([$package, $module, $app], $merge->files);
        self::assertSame($package, $origins['StationMap']);
        self::assertSame($package, $origins['countAll']);
        self::assertSame($module, $origins['scope']);
        self::assertSame($app, $origins['stations']);

        $diag = (new DiagnosticsTool())->execute(new DiagnosticsOptions(self::WEATHER, noSql: true, strict: true));
        self::assertSame($merge->files, $diag->files);
        self::assertSame([], $diag->parseErrors);
        self::assertSame(1, $diag->parsedCount);

        $generator = new CodegenTool();
        $direct = $generator->execute(new CodegenOptions(self::WEATHER, $this->dir . '/direct'));
        $merged = $generator->execute(new CodegenOptions($export, $this->dir . '/merged'));
        self::assertSame(5, $direct->totalFiles);
        self::assertSame($direct->totalFiles, $merged->totalFiles);
        foreach ($direct->generatedPaths as $path) {
            $relative = substr($path, strlen($direct->outDir));
            self::assertFileEquals($path, $merged->outDir . $relative);
            require_once $path;
        }

        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE stations (id INTEGER PRIMARY KEY, temperature INTEGER NOT NULL)');
        $client->insert('INSERT INTO stations (temperature) VALUES (-4), (12), (15)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $queries = WeatherRegistry::create($clients);
        self::assertSame([15, 12], array_column($queries->stations(), 'temperature'));
        self::assertSame(3, $queries->countAll());
    }

    public function testRebuildingAfterDisablingOrRenamingAModuleMatchesDirectCodegen(): void
    {
        $input = $this->dir . '/input';
        $export = $this->dir . '/export';
        mkdir($input);
        $options = new XmlMergeOptions($input, $export, $export . '/report.json', strict: true);
        $tool = new XmlMergeTool();
        $generator = new CodegenTool();
        $module = '<mapper namespace="App\History"><select id="countAll" resultType="int">SELECT 2</select></mapper>';
        file_put_contents($input . '/package.xml', str_replace(['History', 'SELECT 2'], ['Stations', 'SELECT 1'], $module));
        file_put_contents($input . '/module.xml', $module);
        $first = $tool->execute($options);
        self::assertSame(['App\History', 'App\Stations'], $first->mapperKeys);
        self::assertSame(8, $generator->execute(new CodegenOptions($export, dryRun: true))->totalFiles);

        // Disabling the first mapper shifts the remaining mapper to a new file name.
        unlink($input . '/module.xml');
        $second = $tool->execute($options);
        self::assertSame(['App\Stations'], $second->mapperKeys);
        foreach ($first->writtenFiles as $previous) {
            self::assertFileDoesNotExist($previous);
        }
        self::assertSame(4, $generator->execute(new CodegenOptions($export, dryRun: true))->totalFiles);

        file_put_contents($input . '/module.xml', str_replace('History', 'Weather', $module));
        $third = $tool->execute($options);
        self::assertSame(['App\Stations', 'App\Weather'], $third->mapperKeys);
        self::assertSame($third->writtenFiles, glob($export . '/*.xml'));
        self::assertSame($third->toReportArray(), json_decode(file_get_contents($options->reportOut), true));
        $direct = $generator->execute(new CodegenOptions($input, $this->dir . '/direct'));
        $merged = $generator->execute(new CodegenOptions($export, $this->dir . '/merged'));
        self::assertSame(8, $merged->totalFiles);
        foreach ($direct->generatedPaths as $path) {
            self::assertFileEquals($path, $merged->outDir . substr($path, strlen($direct->outDir)));
        }
    }

    public function testSchemaDiffAndPlanUseTheSameMapAndFragmentAsCodegen(): void
    {
        $export = $this->dir . '/export';
        (new XmlMergeTool())->execute(new XmlMergeOptions(self::WEATHER, $export, strict: true));
        $schema = new SchemaTool();
        $diff = $schema->execute(new SchemaOptions('diff', fromMapping: self::WEATHER, toMapping: $export));
        self::assertSame([], $diff->diff['changes']);

        $empty = $this->dir . '/empty.json';
        file_put_contents($empty, '{"driver":"pgsql","schema":"public","tables":[]}');
        $direct = $schema->execute(new SchemaOptions('plan', from: $empty, toMapping: self::WEATHER, json: true));
        $merged = $schema->execute(new SchemaOptions('plan', from: $empty, toMapping: $export, json: true));
        $migration = $direct->plan['migration'];
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "stations"', $migration['statements']['up'][0]);
        self::assertSame($migration['statements'], $merged->plan['migration']['statements']);
        self::assertSame($migration['checksum'], $merged->plan['migration']['checksum']);
    }

    public function testSchemaUsesTheReplacedResultMapAndKeepsTheOtherMappers(): void
    {
        $input = $this->dir . '/input';
        mkdir($input);
        $map = <<<'XML'
<mapper namespace="App\Weather">
  <resultMap id="Map" type="Test\Support\WeatherStation" table="old_stations">
    <id property="id" column="id" dbType="integer"/>
  </resultMap>
</mapper>
XML;
        file_put_contents($input . '/10-package.xml', $map);
        file_put_contents($input . '/20-module.xml', str_replace('old_stations', 'stations', $map));
        file_put_contents($input . '/30-app.xml', str_replace(['App\Weather', 'old_stations'], ['App\History', 'records'], $map));
        $result = (new SchemaTool())->execute(new SchemaOptions(
            'diff', fromMapping: self::FIXTURES . '/ok', toMapping: $input,
        ));
        self::assertSame(['+ table records', '+ table stations'], $result->diff['changes']);

        $export = $this->dir . '/export';
        $tool = new XmlMergeTool();
        $options = new XmlMergeOptions($input, $export, strict: true);
        $tool->execute($options);
        unlink($input . '/30-app.xml');
        $tool->execute($options);
        $diff = (new SchemaTool())->execute(new SchemaOptions('diff', fromMapping: $input, toMapping: $export));
        self::assertSame([], $diff->diff['changes'], 'An old export must not bring back the records table.');
    }

    /** @dataProvider invalidMappings */
    public function testSchemaCommandReturnsAnInputErrorBeforeWritingThePlan(?string $xml, string $reason): void
    {
        $input = $this->dir . '/mappers';
        mkdir($input);
        if ($xml !== null) {
            file_put_contents($input . '/bad.xml', $xml);
        }
        $out = $this->dir . '/plan.json';
        $command = new CommandTester((new ArchetypeApplication())->find('schema'));
        $exit = $command->execute([
            'action' => 'plan', '--db' => 'pg', '--from-mapping' => self::WEATHER,
            '--to-mapping' => $input, '--out' => $out, '--json' => true,
        ]);
        self::assertSame(2, $exit);
        $result = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($result['ok']);
        self::assertSame(2, $result['error']['code']);
        self::assertStringContainsString($reason, $result['error']['message']);
        self::assertStringContainsString($xml === null ? $input : $input . '/bad.xml', $result['error']['message']);
        self::assertFileDoesNotExist($out);
    }

    public static function invalidMappings(): iterable
    {
        yield 'empty directory' => [null, 'No XML files found'];
        yield 'empty file' => ['', 'Invalid XML'];
        yield 'truncated file' => ['<mapper', 'Invalid XML'];
        yield 'invalid key' => ['<mapper namespace="123"/>', "Invalid namespace '123'"];
        yield 'missing result map' => [
            '<mapper namespace="A"><select id="read" resultMap="Missing">SELECT 1</select></mapper>',
            'Unknown resultMap id: Missing',
        ];
    }

    public function testXmlSizeLimitAlsoAppliesToTheMergedDocument(): void
    {
        $input = $this->dir . '/input';
        mkdir($input);
        foreach (['a', 'b'] as $id) {
            $xml = '<mapper namespace="Weather"><select id="' . $id . '" resultType="int">SELECT 1</select></mapper>';
            file_put_contents($input . '/' . $id . '.xml', $xml);
        }
        $previous = getenv('ARCHETYPE_MAPPER_MAX_XML_BYTES');
        putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES=150');
        try {
            $diagnostics = new DiagnosticsTool();
            $single = $diagnostics->execute(new DiagnosticsOptions($input . '/a.xml', noSql: true));
            self::assertSame([], $single->parseErrors);
            $both = $diagnostics->execute(new DiagnosticsOptions($input, noSql: true));
            self::assertSame(0, $both->parsedCount);
            self::assertStringContainsString('exceeds max size', $both->parseErrors[0]);
            self::assertStringContainsString($input . '/b.xml', $both->parseErrors[0]);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('exceeds max size');
            (new SchemaTool())->execute(new SchemaOptions('diff', fromMapping: $input, toMapping: $input));
        } finally {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES' . ($previous === false ? '' : '=' . $previous));
        }
    }

    public function testAnInvalidMergedMapperListsOnlyItsOwnSourcesInMergeOrder(): void
    {
        $input = $this->dir . '/input';
        mkdir($input);
        file_put_contents($input . '/package.xml', <<<'XML'
<mapper namespace="Weather">
  <select id="read" resultMap="Missing">SELECT 1</select>
</mapper>
XML);
        file_put_contents($input . '/scope.xml', '<mapper namespace="Weather"><sql id="scope">1 = 1</sql></mapper>');
        file_put_contents($input . '/unused.xml', '<mapper namespace="History"/>');

        $diag = (new DiagnosticsTool())->execute(new DiagnosticsOptions($input, noSql: true));
        $message = "Weather [{$input}/package.xml, {$input}/scope.xml]: Unknown resultMap id: Missing";
        self::assertSame(['[parse] ' . $message], $diag->parseErrors);
        try {
            (new CodegenTool())->execute(new CodegenOptions($input, dryRun: true));
            self::fail('Code generation should have rejected the unknown map');
        } catch (ToolException $error) {
            self::assertSame($message, $error->getMessage());
        }
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($message);
        (new SchemaTool())->execute(new SchemaOptions('diff', fromMapping: $input, toMapping: self::WEATHER));
    }

    public function testOverrideReplacesOnlyTheNamedSqlProfileAndKeepsOtherQueries(): void
    {
        $input = $this->dir . '/input';
        mkdir($input);
        copy(self::FIXTURES . '/../profile/profile-select.xml', $input . '/10-package.xml');
        file_put_contents($input . '/20-module.xml', <<<'XML'
<mapper namespace="Archetype\Codegen\User\ExampleUser">
  <select id="getUser" profile="pg" resultMap="UserMap">
    SELECT id, username, uuid FROM active_users WHERE id = #{id}
  </select>
</mapper>
XML);
        $export = $this->dir . '/export';
        $merge = (new XmlMergeTool())->execute(new XmlMergeOptions($input, $export, strict: true));
        $sources = [];
        foreach ($merge->origins as $origin) {
            if ($origin['id'] === 'getUser') {
                $sources[$origin['profile'] ?? 'default'] = basename($origin['sourceFile']);
            }
        }
        self::assertSame(['default' => '10-package.xml', 'pg' => '20-module.xml'], $sources);
        $generator = new CodegenTool();
        $path = '/Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        foreach ([null, 'pg', 'mysql'] as $profile) {
            $direct = $generator->execute(new CodegenOptions($input, $this->dir . '/direct', profile: $profile));
            $merged = $generator->execute(new CodegenOptions($export, $this->dir . '/merged', profile: $profile));
            self::assertFileEquals($direct->outDir . $path, $merged->outDir . $path);
            $php = file_get_contents($direct->outDir . $path);
            self::assertStringContainsString($profile === 'pg' ? 'FROM active_users' : 'FROM users', $php);
            self::assertSame($profile === 'pg' ? 3 : 0, substr_count($php, 'users_pg'));
        }
    }

    /** @dataProvider schemaActions */
    public function testSchemaRejectsStatementTypeChangesBeforeWritingOutput(string $action): void
    {
        $out = $this->dir . '/out.json';
        try {
            (new SchemaTool())->execute(new SchemaOptions(
                $action, db: 'pg', out: $out, fromMapping: self::FIXTURES . '/conflict', toMapping: self::WEATHER,
            ));
            self::fail('Expected a select/update conflict');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_INVALID_INPUT, $error->exitCode());
            self::assertStringContainsString('getUser', $error->getMessage());
            self::assertStringContainsString('10-vendor/user.xml', $error->getMessage());
            self::assertStringContainsString('20-app/user-conflict.xml', $error->getMessage());
            self::assertFileDoesNotExist($out);
        }
    }

    public static function schemaActions(): iterable
    {
        yield ['diff'];
        yield ['plan'];
    }

    public function testHybridInterfaceAddsAttributesAfterXmlOverrides(): void
    {
        $input = $this->dir . '/input';
        mkdir($input . '/hybrid', 0700, true);
        copy(__DIR__ . '/../Support/Interfaces/HybridOrderRepository.php', $input . '/HybridOrderRepository.php');
        copy(self::FIXTURES . '/../hybrid/hybrid-order-mapper.xml', $input . '/hybrid/hybrid-order-mapper.xml');
        file_put_contents($input . '/override.xml', <<<'XML'
<mapper namespace="App\HybridOrder">
  <select id="search" resultMap="OrderMap">
    SELECT * FROM orders WHERE status = #{status} ORDER BY id DESC
  </select>
</mapper>
XML);
        $result = (new CodegenTool())->execute(new CodegenOptions($input, $this->dir . '/php'));
        self::assertSame(6, $result->totalFiles);
        $sql = file_get_contents($result->outDir . '/App/HybridOrder/HybridOrderDataAccess.php');
        self::assertStringContainsString('ORDER BY id DESC', $sql);
        self::assertStringContainsString('SELECT COUNT(*) FROM orders', $sql);
        self::assertStringContainsString('INSERT INTO orders', $sql);
    }
}
