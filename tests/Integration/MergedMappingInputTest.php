<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cli\ArchetypeApplication;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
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
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Test\Generated\HybridWeather\HybridWeatherRegistry;
use Test\Generated\Weather\WeatherRegistry;
use Test\Support\SqliteAccess;
use Test\Support\WeatherStation;

interface WeatherReadContract
{
    public function read(WeatherStation $station): int;
}

interface LazyReportContract
{
    public function read(): array;
    public function children(int $id): array;
}

interface InheritedCountRepository extends \Countable
{
    public function read(): int;
}

final class MergedMappingInputTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/xml/merge';
    private const string WEATHER = self::FIXTURES . '/weather';
    private string $dir;

    private static function sourcesById(array $origins): array
    {
        $definitions = array_filter($origins, static fn(array $entry): bool => $entry['id'] !== null);
        return array_column($definitions, 'sourceFile', 'id');
    }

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
        $merge = (new XmlMergeTool())->execute(new XmlMergeOptions([self::WEATHER], $export, strict: true));
        self::assertSame(['Test\Generated\Weather'], $merge->mapperKeys);
        self::assertCount(1, $merge->writtenFiles);
        $origins = self::sourcesById($merge->origins);
        $package = realpath(self::WEATHER . '/10-package/stations.xml');
        $module = realpath(self::WEATHER . '/20-module/stations.xml');
        $app = realpath(self::WEATHER . '/30-app/stations.xml');
        self::assertSame([$package, $module, $app], $merge->files);
        self::assertSame($package, $origins['StationMap']);
        self::assertSame($package, $origins['countAll']);
        self::assertSame($module, $origins['scope']);
        self::assertSame($app, $origins['stations']);

        $diag = (new DiagnosticsTool())->execute(new DiagnosticsOptions([self::WEATHER], noSql: true, strict: true));
        self::assertSame($merge->files, $diag->files);
        self::assertSame([], $diag->parseErrors);
        self::assertSame(1, $diag->parsedCount);

        $generator = new CodegenTool();
        $direct = $generator->execute(new CodegenOptions([self::WEATHER], $this->dir . '/direct'));
        $merged = $generator->execute(new CodegenOptions([$export], $this->dir . '/merged'));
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
        $options = new XmlMergeOptions([$input], $export, $export . '/report.json', strict: true);
        $tool = new XmlMergeTool();
        $generator = new CodegenTool();
        $module = '<mapper namespace="App\History"><select id="countAll" resultType="int">SELECT 2</select></mapper>';
        file_put_contents($input . '/package.xml', str_replace(['History', 'SELECT 2'], ['Stations', 'SELECT 1'], $module));
        file_put_contents($input . '/module.xml', $module);
        $first = $tool->execute($options);
        self::assertSame(['App\History', 'App\Stations'], $first->mapperKeys);
        self::assertSame(8, $generator->execute(new CodegenOptions([$export], dryRun: true))->totalFiles);

        // Disabling the first mapper shifts the remaining mapper to a new file name.
        unlink($input . '/module.xml');
        $second = $tool->execute($options);
        self::assertSame(['App\Stations'], $second->mapperKeys);
        foreach ($first->writtenFiles as $previous) {
            self::assertFileDoesNotExist($previous);
        }
        self::assertSame(4, $generator->execute(new CodegenOptions([$export], dryRun: true))->totalFiles);

        file_put_contents($input . '/module.xml', str_replace('History', 'Weather', $module));
        $third = $tool->execute($options);
        self::assertSame(['App\Stations', 'App\Weather'], $third->mapperKeys);
        self::assertSame($third->writtenFiles, glob($export . '/*.xml'));
        self::assertSame($third->toReportArray(), json_decode(file_get_contents($options->reportOut), true));
        $direct = $generator->execute(new CodegenOptions([$input], $this->dir . '/direct'));
        $merged = $generator->execute(new CodegenOptions([$export], $this->dir . '/merged'));
        self::assertSame(8, $merged->totalFiles);
        foreach ($direct->generatedPaths as $path) {
            self::assertFileEquals($path, $merged->outDir . substr($path, strlen($direct->outDir)));
        }
    }

    public function testSchemaDiffAndPlanUseTheSameMapAndFragmentAsCodegen(): void
    {
        $export = $this->dir . '/export';
        (new XmlMergeTool())->execute(new XmlMergeOptions([self::WEATHER], $export, strict: true));
        $schema = new SchemaTool();
        $diff = $schema->execute(new SchemaOptions('diff', fromMapping: [self::WEATHER], toMapping: [$export]));
        self::assertSame([], $diff->diff['changes']);

        $empty = $this->dir . '/empty.json';
        file_put_contents($empty, '{"driver":"pgsql","schema":"public","tables":[]}');
        $direct = $schema->execute(new SchemaOptions('plan', from: $empty, toMapping: [self::WEATHER], json: true));
        $merged = $schema->execute(new SchemaOptions('plan', from: $empty, toMapping: [$export], json: true));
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
            'diff', fromMapping: [self::FIXTURES . '/ok'], toMapping: [$input],
        ));
        self::assertSame(['+ table records', '+ table stations'], $result->diff['changes']);

        $export = $this->dir . '/export';
        $tool = new XmlMergeTool();
        $options = new XmlMergeOptions([$input], $export, strict: true);
        $tool->execute($options);
        unlink($input . '/30-app.xml');
        $tool->execute($options);
        $diff = (new SchemaTool())->execute(new SchemaOptions('diff', fromMapping: [$input], toMapping: [$export]));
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
            $single = $diagnostics->execute(new DiagnosticsOptions([$input . '/a.xml'], noSql: true));
            self::assertSame([], $single->parseErrors);
            $both = $diagnostics->execute(new DiagnosticsOptions([$input], noSql: true));
            self::assertSame(0, $both->parsedCount);
            self::assertStringContainsString('exceeds max size', $both->parseErrors[0]);
            self::assertStringContainsString($input . '/b.xml', $both->parseErrors[0]);
            $this->expectException(ToolException::class);
            $this->expectExceptionMessage('exceeds max size');
            (new SchemaTool())->execute(new SchemaOptions('diff', fromMapping: [$input], toMapping: [$input]));
        } finally {
            putenv('ARCHETYPE_MAPPER_MAX_XML_BYTES' . ($previous === false ? '' : '=' . $previous));
        }
    }

    public function testAnUnknownResultMapIdentifiesTheOriginalStatementAcrossCommands(): void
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

        $diag = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$input], noSql: true));
        $message = "{$input}/package.xml:2: Unknown resultMap id: Missing";
        self::assertSame(['[parse] ' . $message], $diag->parseErrors);
        try {
            (new CodegenTool())->execute(new CodegenOptions([$input], dryRun: true));
            self::fail('Code generation should have rejected the unknown map');
        } catch (ToolException $error) {
            self::assertSame($message, $error->getMessage());
        }
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($message);
        (new SchemaTool())->execute(new SchemaOptions('diff', fromMapping: [$input], toMapping: [self::WEATHER]));
    }

    public static function missingReferences(): iterable
    {
        yield 'nested include' => [
            '<sql id="columns">', '<include refid="missing"/>', '</sql>',
            '<select id="read" resultType="array">SELECT <include refid="columns"/></select>',
            'Unknown <sql> fragment id: missing',
        ];
        yield 'secondary read' => [
            '<resultMap id="UserMap" type="App\User"><id property="id" column="id"/>',
            '<collection property="tasks" select="missing" column="id"/>', '</resultMap>',
            '<select id="read" resultMap="UserMap">SELECT id FROM users</select>',
            "Unknown select statement for relation 'tasks': missing",
        ];
    }

    /** @dataProvider missingReferences */
    public function testMissingReferencePointsToTheOriginalChildAfterMerge(
        string $open, string $child, string $close, string $query, string $reason,
    ): void {
        $source = $this->dir . '/definition.xml';
        $statement = $this->dir . '/statement.xml';
        file_put_contents($source, <<<XML
            <mapper namespace="App\Tasks">
              <!-- keep the source line independent of the merged document -->
              {$open}
                {$child}
              {$close}
            </mapper>
            XML);
        file_put_contents($statement, '<mapper namespace="App\Tasks">' . $query . '</mapper>');
        $report = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$statement, $source], noSql: true, strict: true));
        self::assertCount(1, $report->parseErrors);
        self::assertStringContainsString("{$source}:4: {$reason}", $report->parseErrors[0]);
    }

    public function testAnUnlocatedMapperErrorListsOnlyItsOwnSourcesInMergeOrder(): void
    {
        $input = $this->dir . '/input';
        mkdir($input);
        file_put_contents($input . '/package.xml', '<mapper namespace="Weather" tenantColumn="owner_id"/>');
        file_put_contents($input . '/scope.xml', '<mapper namespace="Weather"><sql id="scope">1 = 1</sql></mapper>');
        file_put_contents($input . '/unused.xml', '<mapper namespace="History"/>');
        $diag = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$input], noSql: true));
        self::assertSame([
            "[parse] Weather [{$input}/package.xml, {$input}/scope.xml]: tenantColumn and tenantParam must be configured together",
        ], $diag->parseErrors);
    }

    public function testInvalidFieldUsesTheOriginalMapFileAndLine(): void
    {
        $statement = $this->dir . '/statement.xml';
        $fields = $this->dir . '/fields.xml';
        file_put_contents($statement, <<<'XML'
            <mapper namespace="Weather" interface="Test\Integration\LazyReportContract">
              <select id="read" resultMap="Station">SELECT 1 AS id, 3 AS t</select>
              <select id="children" resultType="array">SELECT #{id} AS id</select>
            </mapper>
            XML);
        file_put_contents($fields, <<<'XML'
            <mapper namespace="Weather" interface="Test\Integration\LazyReportContract">

              <resultMap id="Station" type="Test\Support\WeatherStation">
                <id property="id" column="id"/>
                <result property="temperature" column="t" writeAccess="setter" setter="record"/>
              </resultMap>
            </mapper>
            XML);
        $inputs = [$statement, $fields];
        $diag = (new DiagnosticsTool())->execute(new DiagnosticsOptions($inputs, noSql: true));
        self::assertCount(1, $diag->parseErrors);
        $message = $diag->parseErrors[0];
        self::assertStringStartsWith("[parse] {$fields}:5: ", $message);
        self::assertStringContainsString('WeatherStation::record()', $message);
        self::assertStringNotContainsString('XML line', $message);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage("{$fields}:5: ");
        (new CodegenTool())->execute(new CodegenOptions($inputs, dryRun: true));
    }

    public function testInvalidNestedFragmentReportsItsDefinitionBeforeWritingPhp(): void
    {
        $statement = $this->dir . '/statement.xml';
        $fragment = $this->dir . '/fragment.xml';
        $out = $this->dir . '/output';
        file_put_contents($statement, <<<'XML'
<mapper namespace="Weather">
  <sql id="outer"><include refid="scope"/></sql>
  <select id="read" resultType="int">SELECT 1 <include refid="outer"/></select>
</mapper>
XML);
        file_put_contents($fragment, <<<'XML'
<mapper namespace="Weather">
  <sql id="scope"><choose>WHERE 1 = 0<when test="flag">WHERE 1 = 1</when></choose></sql>
</mapper>
XML);
        $inputs = [$statement, $fragment];
        $diag = (new DiagnosticsTool())->execute(new DiagnosticsOptions($inputs, noSql: true));
        self::assertCount(1, $diag->parseErrors);
        $message = $diag->parseErrors[0];
        foreach ([$fragment, 'scope', 'id="read"', 'SQL text in <choose>'] as $label) {
            self::assertStringContainsString($label, $message);
        }
        self::assertStringNotContainsString('XML line', $message);
        try {
            (new CodegenTool())->execute(new CodegenOptions($inputs, outDir: $out));
            self::fail('Generation accepted misplaced SQL');
        } catch (ToolException $error) {
            self::assertSame($message, '[parse] ' . $error->getMessage());
            self::assertDirectoryDoesNotExist($out);
        }
    }

    public function testMergedAndInlineLiteralsKeepTheSameBytesAndSignature(): void
    {
        $head = '<mapper namespace="Test\Generated\SplitLiteral">';
        $fragment = '<sql id="outer"><include refid="inner"/></sql><sql id="inner">#{p}</sql>';
        $statement = <<<'XML'
<select id="read" resultType="array">SELECT 'a<include refid="outer"/>' AS n</select>
XML;
        $inputs = [$this->dir . '/statement.xml', $this->dir . '/fragment.xml'];
        file_put_contents($inputs[0], $head . $statement . '</mapper>');
        file_put_contents($inputs[1], $head . $fragment . '</mapper>');
        (new CodegenTool())->execute(new CodegenOptions($inputs, outDir: $this->dir . '/php'));
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $files = $generator->generate($compiler->compileXml($head . $fragment . $statement . '</mapper>'));
        foreach (["'a#{p}'", "'a<!-- x -->#{p}'", "'a<![CDATA[#{p}]]>'"] as $literal) {
            $sql = '<select id="read" resultType="array">SELECT ' . $literal . ' AS n</select>';
            $compiled = $compiler->compileXml($head . $sql . '</mapper>');
            self::assertSame([], $compiled->mapper->getStatement('read')->inputs->params);
            self::assertSame($files, $generator->generate($compiled));
        }
        foreach ($files as $file => $php) {
            $path = $this->dir . '/php/' . $file;
            self::assertSame($php, file_get_contents($path));
            require_once $path;
        }
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $access = new \Test\Generated\SplitLiteral\SplitLiteralDataAccess($clients);
        self::assertSame([['n' => 'a#{p}']], $access->read());
    }

    public function testInvalidOptionsIdentifyTheExactProfileSource(): void
    {
        $base = $this->dir . '/base.xml';
        $pg = $this->dir . '/pg.xml';
        file_put_contents($base, '<mapper namespace="Weather"><select id="read" resultType="int">SELECT 1</select></mapper>');
        file_put_contents($pg, <<<'XML'
<mapper namespace="Weather">
  <select id="read" profile="pg" resultType="int" resultMap="Station">SELECT 2</select>
</mapper>
XML);
        $message = $pg . ':2: resultType cannot be combined with resultMap in <select id="read">';
        $diagnostics = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$base, $pg], profile: 'pg', noSql: true));
        self::assertSame(['[parse] ' . $message], $diagnostics->parseErrors);
        try {
            (new CodegenTool())->execute(new CodegenOptions([$base, $pg], profile: 'pg', dryRun: true));
            self::fail('Generation accepted conflicting options');
        } catch (ToolException $error) {
            self::assertSame($message, $error->getMessage());
        }
    }

    public function testInvalidInputIdentifiesTheOriginalProfileAndLineAcrossAllCommands(): void
    {
        $base = $this->dir . '/base.xml';
        $pg = $this->dir . '/pg.xml';
        $out = $this->dir . '/out';
        file_put_contents($base, <<<'XML'
<mapper namespace="Weather" interface="Test\Integration\WeatherReadContract">
  <select id="read" resultType="int">SELECT #{station.id}</select>
</mapper>
XML);
        file_put_contents($pg, <<<'XML'
<mapper namespace="Weather">

  <select id="read" profile="pg" resultType="int">SELECT #{station.typo}</select>
</mapper>
XML);
        $args = ['--in', $base, '--in', $pg, '--profile', 'pg'];
        $report = json_decode($this->runCli(['diagnostics', ...$args, '--strict', '--no-sql', '--json'], 2), true, flags: JSON_THROW_ON_ERROR);
        $error = substr($report['parse']['errors'][0], strlen('[parse] '));
        foreach ([$pg . ':3:', "'read'", "profile 'pg'", WeatherStation::class, 'station.typo'] as $label) {
            self::assertStringContainsString($label, $error);
        }
        self::assertStringContainsString($error, $this->runCli(['codegen', ...$args, '--dry-run', '--out', $out], 1));
        self::assertStringContainsString($error, $this->runCli(['explain', ...$args, '--statement', 'read'], 1));
        self::assertDirectoryDoesNotExist($out);
    }

    public function testCompletedPlansCanBeReusedAcrossGenerateAndWrite(): void
    {
        $xml = file_get_contents(dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-alias-where.xml');
        $mapping = (new MappingCompiler())->compileXml($xml);
        $before = serialize($mapping);
        $renderer = new StubGenerator();
        $expected = $renderer->generate($mapping);
        foreach (['first', 'second'] as $output) {
            $dir = $this->dir . '/' . $output;
            $files = $renderer->write($mapping, $dir);
            self::assertCount(count($expected), $files);
            foreach ($expected as $path => $php) {
                self::assertSame($php, file_get_contents($dir . '/' . $path));
            }
        }
        self::assertSame($before, serialize($mapping));
        self::assertSame($expected, $renderer->generate(unserialize($before)));
    }

    public function testOverrideReplacesOnlyTheNamedSqlProfileAndKeepsOtherQueries(): void
    {
        $input = $this->dir . '/input';
        mkdir($input);
        $paths = [$input . '/z-package.xml', $input . '/a-module.xml'];
        copy(self::FIXTURES . '/../profile/profile-select.xml', $paths[0]);
        file_put_contents($paths[1], <<<'XML'
<mapper namespace="Archetype\Codegen\User\ExampleUser">
  <select id="getUser" profile="pg" resultMap="UserMap">
    SELECT id, username, uuid FROM active_users WHERE id = #{id}
  </select>
</mapper>
XML);
        $export = $this->dir . '/export';
        $merge = (new XmlMergeTool())->execute(new XmlMergeOptions($paths, $export, strict: true));
        $sources = [];
        foreach ($merge->origins as $origin) {
            if ($origin['id'] === 'getUser') {
                $sources[$origin['profile'] ?? 'default'] = basename($origin['sourceFile']);
            }
        }
        self::assertSame(['default' => 'z-package.xml', 'pg' => 'a-module.xml'], $sources);
        $generator = new CodegenTool();
        $path = '/Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        foreach ([null, 'pg', 'mysql'] as $profile) {
            $direct = $generator->execute(new CodegenOptions($paths, $this->dir . '/direct', profile: $profile));
            $merged = $generator->execute(new CodegenOptions([$export], $this->dir . '/merged', profile: $profile));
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
                $action, db: 'pg', out: $out, fromMapping: [self::FIXTURES . '/conflict'], toMapping: [self::WEATHER],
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

    public function testRepeatedInputOptionsPreserveTheOrderOfFilesAndDirectories(): void
    {
        $package = $this->dir . '/z-package.xml';
        $changes = $this->dir . '/a-<info>-changes';
        mkdir($changes);
        copy(self::WEATHER . '/10-package/stations.xml', $package);
        copy(self::WEATHER . '/30-app/stations.xml', $changes . '/20-order.xml');
        copy(self::WEATHER . '/20-module/stations.xml', $changes . '/10-filter.xml');

        $export = $this->dir . '/export';
        $args = ['--in', $package, '--in=' . $changes];
        $merge = json_decode($this->runCli(['xml:merge', '--out', $export, '--strict', '--json', ...$args]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$package, $changes], $merge['input']['paths']);
        self::assertSame([$package, $changes . '/10-filter.xml', $changes . '/20-order.xml'], $merge['input']['files']);
        $sources = self::sourcesById($merge['origins']);
        self::assertSame($package, $sources['countAll']);
        self::assertSame($changes . '/10-filter.xml', $sources['scope']);
        self::assertSame($changes . '/20-order.xml', $sources['stations']);
        $diag = json_decode($this->runCli(['diagnostics', '--no-sql', '--strict', '--json', ...$args]), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($merge['input'], $diag['input']);
        self::assertSame(1, $diag['parse']['parsed']);

        $this->runCli(['codegen', '--out', $this->dir . '/direct', ...$args]);
        $this->runCli(['codegen', '--out', $this->dir . '/merged', '--in', $export]);
        $path = '/Test/Generated/Weather/WeatherDataAccess.php';
        self::assertFileEquals($this->dir . '/merged' . $path, $this->dir . '/direct' . $path);
        self::assertStringContainsString('ORDER BY temperature DESC', file_get_contents($this->dir . '/direct' . $path));

        $this->runCli(['codegen', '--out', $this->dir . '/reversed', '--in', $changes, '--in', $package]);
        self::assertStringNotContainsString('ORDER BY temperature DESC', file_get_contents($this->dir . '/reversed' . $path));
    }

    public function testBothSidesOfSchemaCommandsHaveTheirOwnMappingOrder(): void
    {
        $before = $this->dir . '/z-<info>-before.xml';
        $after = $this->dir . '/a-after.xml';
        $xml = file_get_contents(self::WEATHER . '/10-package/stations.xml');
        file_put_contents($before, $xml);
        file_put_contents($after, str_replace('table="stations"', 'table="readings"', $xml));
        $inputs = [
            '--from-mapping', $after, '--from-mapping', $before,
            '--to-mapping', $before, '--to-mapping', $after,
        ];
        $diff = json_decode($this->runCli(['schema', 'diff', '--json', ...$inputs]), true, flags: JSON_THROW_ON_ERROR);
        self::assertEqualsCanonicalizing(['- table stations', '+ table readings'], $diff['changes']);
        $plan = json_decode($this->runCli(['schema', 'plan', '--db', 'pg', '--json', ...$inputs]), true, flags: JSON_THROW_ON_ERROR);
        $migration = $plan['plan']['migration'];
        self::assertSame([$after, $before], $migration['source']['fromMapping']);
        self::assertSame([$before, $after], $migration['source']['toMapping']);
        $single = $this->runCli(['schema', 'plan', '--db', 'pg', '--json', '--from-mapping', $before, '--to-mapping', $after]);
        $expected = json_decode($single, true, flags: JSON_THROW_ON_ERROR)['plan']['migration'];
        self::assertSame($expected['statements'], $migration['statements']);
        self::assertSame($expected['checksum'], $migration['checksum']);
    }

    public function testDuplicateTablesReportBothTargetInputs(): void
    {
        $base = self::WEATHER . '/10-package/stations.xml';
        $other = $this->dir . '/other.xml';
        file_put_contents($other, str_replace('Test\Generated\Weather', 'Test\Generated\Other', file_get_contents($base)));

        $error = $this->runCli([
            'schema', 'diff', '--from-mapping', $base, '--to-mapping', $base, '--to-mapping', $other, '--json',
        ], 2);
        self::assertStringContainsString("Duplicate table 'stations' across mapper schemas", $error);
        self::assertStringContainsString($base . ', ' . $other, $error);
    }

    public function testTypeConflictsAcrossArgumentsStopBeforeWritingXmlPhpOrSql(): void
    {
        $base = self::FIXTURES . '/conflict/10-vendor/user.xml';
        $override = self::FIXTURES . '/conflict/20-app/user-conflict.xml';
        $out = $this->dir . '/out';
        $args = ['--in', $base, '--in', $override];
        foreach ([
            [['xml:merge', ...$args, '--strict', '--out', $out], 2],
            [['codegen', ...$args, '--out', $out], 1],
            [['diagnostics', ...$args, '--no-sql'], 1],
            [['schema', 'plan', '--db', 'pg', '--from-mapping', self::WEATHER,
                '--to-mapping', $base, '--to-mapping', $override, '--out', $out], 2],
        ] as [$command, $exit]) {
            $message = $this->runCli($command, $exit);
            self::assertStringContainsString('getUser', $message);
            self::assertStringContainsString('user.xml', $message);
            self::assertStringContainsString('user-conflict.xml', $message);
            self::assertFileDoesNotExist($out);
        }
    }

    /** @param list<string> $args */
    private function runCli(array $args, int $expectedExit = 0): string
    {
        $app = new ArchetypeApplication();
        $app->setAutoExit(false);
        $app->setCatchExceptions(false);
        $output = new BufferedOutput();
        $exit = $app->run(new ArgvInput(['archetype', ...$args]), $output);
        $text = $output->fetch();
        self::assertSame($expectedExit, $exit, $text);
        return $text;
    }

    public function testBothCommandsRequireEveryInheritedMethodForTheSelectedProfile(): void
    {
        $base = $this->dir . '/base.xml';
        $extra = $this->dir . '/extra.xml';
        file_put_contents($base, <<<'XML'
<mapper namespace="App\Stats" interface="Test\Integration\InheritedCountRepository">
  <select id="read" resultType="int">SELECT 1</select>
</mapper>
XML);
        file_put_contents($extra, <<<'XML'
<mapper namespace="App\Stats">
  <select id="count" resultType="int" profile="pg">SELECT 2</select>
</mapper>
XML);
        $out = $this->dir . '/out';
        $args = ['--in', $base, '--in', $extra];
        $diag = ['diagnostics', ...$args, '--no-sql', '--strict', '--json'];
        $codegen = ['codegen', ...$args, '--out', $out];
        $report = json_decode($this->runCli($diag, 2), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($report['strictStopped']);
        self::assertTrue($report['sql']['skipped']);
        self::assertSame(0, $report['parse']['parsed']);
        $error = $this->runCli($codegen, 1);
        foreach ([$report['parse']['errors'][0], $error] as $message) {
            self::assertStringContainsString($base, $message);
            self::assertStringContainsString(InheritedCountRepository::class . '::count()', $message);
        }
        self::assertDirectoryDoesNotExist($out);

        $valid = json_decode($this->runCli([...$diag, '--profile', 'pg']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ok', $valid['status']);
        $this->runCli([...$codegen, '--profile', 'pg']);
        self::assertFileExists($out . '/App/Stats/StatsRepository.php');
    }

    public function testDiagnosticsRejectsAnUnmappedWeatherMethodEvenWithoutSql(): void
    {
        $source = self::FIXTURES . '/../hybrid/weather/weather.xml';
        $path = $this->dir . '/weather.xml';
        file_put_contents($path, str_replace(' update="changeTemperature"', '', file_get_contents($source)));
        $args = ['--in', $path, '--interface', \Test\Support\Interfaces\HybridWeatherRepository::class];
        $diag = $this->runCli(['diagnostics', ...$args, '--strict', '--no-sql'], 2);
        $gen = $this->runCli(['codegen', ...$args, '--dry-run'], 1);
        foreach ([$diag, $gen] as $message) {
            self::assertStringContainsString('HybridWeatherRepository::changeTemperature()', $message);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function incompleteCollectionKeys(): iterable
    {
        yield 'old owner unavailable' => ['unrecoverable-reparent'];
        yield 'physical column changed' => ['write-map-physical-mutation'];
    }

    /** @dataProvider incompleteCollectionKeys */
    public function testDiagnosticsAndGenerationRejectTheSameIncompleteCollectionKey(string $fixture): void
    {
        $prefix = dirname(__DIR__) . '/fixtures/xml/codegen/codegen-post-select-collection-cache-';
        $invalid = $prefix . $fixture . '.xml';
        $valid = $prefix . 'write-map-alias-where.xml';
        $out = $this->dir . '/output';
        $args = ['--in', $invalid, '--in', $valid];
        $diag = ['diagnostics', ...$args, '--no-sql', '--json'];
        $strict = json_decode($this->runCli([
            'diagnostics', '--in', $invalid, '--no-sql', '--json', '--strict',
        ], 2), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($strict['strictStopped']);
        self::assertTrue($strict['sql']['skipped']);
        self::assertSame(0, $strict['parse']['parsed']);
        $all = json_decode($this->runCli($diag, 2), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($all['strictStopped']);
        self::assertSame(1, $all['parse']['parsed']);
        self::assertSame($strict['parse']['errors'], $all['parse']['errors']);
        self::assertCount(1, $all['parse']['errors']);
        $cause = substr($all['parse']['errors'][0], strlen('[parse] '));
        foreach ([$invalid, 'Post::comments', 'updateComment', 'old-key source'] as $part) {
            self::assertStringContainsString($part, $cause);
        }
        foreach ([['--dry-run'], []] as $mode) {
            $error = $this->runCli(['codegen', ...$args, '--out', $out, ...$mode], 1);
            self::assertStringContainsString($cause, $error);
            self::assertDirectoryDoesNotExist($out);
        }
        $this->runCli(['codegen', '--in', $valid, '--dry-run']);
    }

    private function hybridWeatherInput(): string
    {
        $input = $this->dir . '/weather';
        mkdir($input);
        copy(__DIR__ . '/../Support/Interfaces/HybridWeatherRepository.php', $input . '/HybridWeatherRepository.php');
        copy(self::FIXTURES . '/../hybrid/weather/weather.xml', $input . '/weather.xml');
        return $input;
    }

    public function testXmlResultMapCanWriteThroughAnAttributedMethod(): void
    {
        $options = new CodegenOptions([$this->hybridWeatherInput()], $this->dir . '/php');
        $result = (new CodegenTool())->execute($options);
        foreach ($result->generatedPaths as $path) {
            require_once $path;
        }

        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE stations (id INTEGER PRIMARY KEY, temperature INTEGER)');
        $db->insert('INSERT INTO stations VALUES (1, 12)');
        $queries = [];
        $db->setLogger(static function (string $kind) use (&$queries): void {
            $queries[] = $kind;
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mappers = new MapperRegistry([WeatherStation::class => HybridWeatherRegistry::create($clients)]);
        $mapper = $mappers->getMapper(WeatherStation::class);
        $work = new UnitOfWork($mappers, $db->getTransactionManager());

        $station = $mapper->readStation(1);
        self::assertSame(12, $station->temperature);
        self::assertSame($station, $mapper->readStation(1));
        self::assertSame(['select'], $queries, 'The XML primaryKey lookup must survive the attribute merge.');
        $station->temperature = 15;
        $work->flush();
        $work->clearManagedState();
        self::assertSame(15, $mapper->readStation(1)->temperature);
        self::assertSame(['select', 'update', 'select'], $queries);
    }

    public static function invalidHybridLinks(): iterable
    {
        yield 'unknown' => ['update="missing"', "references unknown statement 'missing'"];
        yield 'wrong operation' => ['insert="changeTemperature"', 'must reference <insert>'];
        yield 'duplicate' => ['update="changeTemperature"', 'already defined in XML'];
    }

    /** @dataProvider invalidHybridLinks */
    public function testHybridErrorsAreReportedBeforeWritingFiles(string $link, string $reason): void
    {
        $input = $this->hybridWeatherInput();
        $file = $input . '/weather.xml';
        $xml = str_replace('update="changeTemperature"', $link, file_get_contents($file));
        if ($link === 'update="changeTemperature"') {
            $xml = str_replace('</mapper>', '<update id="changeTemperature">UPDATE stations SET temperature = 0</update></mapper>', $xml);
        }
        file_put_contents($file, $xml);
        $out = $this->dir . '/php';
        try {
            (new CodegenTool())->execute(new CodegenOptions([$input], $out));
            self::fail('Expected a mapping error');
        } catch (ToolException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertStringContainsString($file, $e->getMessage());
        }
        self::assertDirectoryDoesNotExist($out);
    }

    /** @dataProvider hybridInputs */
    public function testHybridInterfaceAddsAttributesAfterXmlOverrides(bool $separateInputs): void
    {
        $input = $this->dir . '/input';
        mkdir($input . '/hybrid', 0700, true);
        copy(__DIR__ . '/../Support/Interfaces/HybridOrderRepository.php', $input . '/HybridOrderRepository.php');
        copy(self::FIXTURES . '/../hybrid/hybrid-order-mapper.xml', $input . '/hybrid/hybrid-order-mapper.xml');
        $override = $separateInputs ? $this->dir . '/a-override.xml' : $input . '/override.xml';
        file_put_contents($override, <<<'XML'
<mapper namespace="App\HybridOrder">
  <select id="search" resultMap="OrderMap">
    SELECT * FROM orders WHERE status = #{status} ORDER BY id DESC
  </select>
</mapper>
XML);
        $paths = $separateInputs ? [$input, $override] : [$input];
        $result = (new CodegenTool())->execute(new CodegenOptions($paths, $this->dir . '/php'));
        self::assertSame(6, $result->totalFiles);
        $sql = file_get_contents($result->outDir . '/App/HybridOrder/HybridOrderDataAccess.php');
        self::assertStringContainsString('ORDER BY id DESC', $sql);
        self::assertStringContainsString('SELECT COUNT(*) FROM orders', $sql);
        self::assertStringContainsString('INSERT INTO orders', $sql);
    }

    public static function hybridInputs(): iterable
    {
        yield 'one directory' => [false];
        yield 'override outside the interface directory' => [true];
    }

    public static function nestedErrors(): iterable
    {
        yield 'criteria' => ['<criteria id="Filters" resultMap="User"><field name="id" column="id" ops="eq">',
            '</field></criteria>', '<field> must be empty'];
        yield 'unused fragment' => ['<sql id="scope"><bind name="n" value="1">',
            '</bind></sql>', '<bind> must be empty'];
        yield 'statement' => ['<select id="bad" resultType="array">SELECT 1 <bind name="n" value="1">',
            '</bind></select>', '<bind> must be empty'];
    }

    /** @dataProvider nestedErrors */
    public function testMergedErrorsPreserveTheOriginalFileAndChildLine(string $open, string $close, string $error): void
    {
        $file = $this->dir . '/module.xml';
        $other = $this->dir . '/app.xml';
        file_put_contents($file, <<<XML
<mapper namespace="Test\Source">
  <!-- original line before merging -->
  {$open}
    <typo/>
  {$close}
</mapper>
XML);
        file_put_contents($other, '<mapper namespace="Test\Source"><select id="read" resultType="array">SELECT 1</select></mapper>');
        $diag = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$file, $other], noSql: true, strict: true));
        self::assertCount(1, $diag->parseErrors);
        self::assertStringContainsString($file . ':4: ' . $error, $diag->parseErrors[0]);
    }

    public function testMissingConstructorArgumentIsReportedBeforeAnyRendering(): void
    {
        $file = $this->dir . '/users.xml';
        $out = $this->dir . '/generated';
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-user-constructor.xml');
        file_put_contents($file, str_replace('<result property="name" column="name"/>', '', $xml));
        $args = ['--in', $file];
        $report = json_decode($this->runCli(['diagnostics', ...$args, '--strict', '--no-sql', '--json'], 2), true, flags: JSON_THROW_ON_ERROR);
        $error = substr($report['parse']['errors'][0], strlen('[parse] '));
        self::assertStringContainsString("Constructor param 'name' not found in resultMap 'UserMap'", $error);
        self::assertStringContainsString($file . ':3:', $error);
        self::assertStringContainsString($error, $this->runCli(['codegen', ...$args, '--dry-run', '--out', $out], 1));
        self::assertStringContainsString($error, $this->runCli(['explain', ...$args, '--statement', 'selectUsers'], 1));
        self::assertDirectoryDoesNotExist($out);
    }

    public function testLazyTargetFailureIsTheSameForAllCompileCommands(): void
    {
        $file = $this->dir . '/lazy.xml';
        file_put_contents($file, <<<'XML'
<mapper namespace="Test\Generated\LazyReport" interface="Test\Integration\LazyReportContract">
  <resultMap id="ParentMap" type="Test\Generated\ParentObject">
    <id column="id" property="id"/>
    <collection property="children" select="children" column="id" collectionClass="ArrayIterator" lazy="true"/>
  </resultMap>
  <resultMap id="ChildMap" type="Test\Generated\ChildObject">
    <id column="id" property="id"/>
  </resultMap>
  <select id="read" resultMap="ParentMap">SELECT 1 AS id</select>
  <select id="children" resultMap="ChildMap">SELECT #{id} AS id</select>
</mapper>
XML);
        $out = $this->dir . '/generated';
        $args = ['--in', $file];
        $report = json_decode($this->runCli(['diagnostics', ...$args, '--strict', '--no-sql', '--json'], 2), true, flags: JSON_THROW_ON_ERROR);
        $error = substr($report['parse']['errors'][0], strlen('[parse] '));
        foreach ([$file . ':10:', 'ParentMap.children', 'ArrayIterator', 'clear()'] as $label) {
            self::assertStringContainsString($label, $error);
        }
        self::assertStringContainsString($error, $this->runCli(['codegen', ...$args, '--dry-run', '--out', $out], 1));
        self::assertStringContainsString($error, $this->runCli(['explain', ...$args, '--statement', 'read'], 1));
        self::assertDirectoryDoesNotExist($out);
    }
}
