<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cli\ExplainCommand;
use Archetype\Tool\ExplainTool;
use Archetype\Tool\MappingOptions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ExplainCommandTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/xml/';
    private string $input;

    protected function setUp(): void
    {
        $this->input = sys_get_temp_dir() . '/archetype-explain-' . bin2hex(random_bytes(8));
        mkdir($this->input);
    }

    protected function tearDown(): void
    {
        foreach (new \DirectoryIterator($this->input) as $file) {
            if (!$file->isDot()) {
                unlink($file->getPathname());
            }
        }
        rmdir($this->input);
    }

    public function testStatementOriginComesFromTheSelectedDefinitionAfterMerge(): void
    {
        $paths = [self::FIXTURES . 'merge/ok/10-vendor', self::FIXTURES . 'merge/ok/20-app'];
        $selected = $this->report($paths, 'getUser');
        self::assertStringContainsString('active = 1', $selected['variants']['default']['sql']);
        self::assertSame(realpath($paths[1] . '/user-override.xml'), $selected['source']['file']);
        $original = $this->report(array_reverse($paths), 'getUser');
        self::assertStringNotContainsString('active = 1', $original['variants']['default']['sql']);
        self::assertSame(realpath($paths[0] . '/user.xml'), $original['source']['file']);
        $unchanged = $this->report($paths, 'renameUser');
        self::assertSame(realpath($paths[0] . '/user.xml'), $unchanged['source']['file']);
    }

    public function testRequestedAndSelectedProfilesRemainDistinctIncludingFallback(): void
    {
        $default = $this->input . '/base.xml';
        $reporting = $this->input . '/stats.xml';
        file_put_contents($default, '<mapper namespace="App\Weather"><select id="average" resultType="array">SELECT 1</select></mapper>');
        file_put_contents($reporting, '<mapper namespace="App\Weather"><select id="average" profile="stats" resultType="array">SELECT 2</select></mapper>');
        $active = $this->report([$default, $reporting], 'average', ['--profile' => 'stats']);
        self::assertSame('stats', $active['profile']);
        self::assertSame($reporting, $active['source']['file']);
        self::assertSame('SELECT 2', $active['variants']['default']['sql']);
        $fallback = $this->report([$default, $reporting], 'average', ['--profile' => 'other']);
        self::assertSame('other', $fallback['requestedProfile']);
        self::assertNull($fallback['profile']);
        self::assertSame($default, $fallback['source']['file']);
        self::assertSame('SELECT 1', $fallback['variants']['default']['sql']);
    }

    public function testAutomaticAndSpecializedSqlKeepTheirOwnBindingsPoliciesAndLocks(): void
    {
        $input = $this->mapping(<<<'XML'
<select id="read" resultType="array" globalFilter="owner = #{user__id}" lock="share">
  SELECT 5 --2 + #{user.id}
  FROM stations
</select>
XML);
        $auto = $this->report([$input], 'read');
        self::assertSame(['user', 'user__id'], $auto['parameters']);
        self::assertSame(['standard', 'mysql', 'mariadb'], array_keys($auto['variants']));
        self::assertStringContainsString('WHERE owner = :user__id', $auto['variants']['standard']['sql']);
        self::assertStringNotContainsString(':user__id_1', $auto['variants']['standard']['sql']);
        self::assertStringContainsString('FOR SHARE', $auto['variants']['mysql']['sql']);
        self::assertStringContainsString('LOCK IN SHARE MODE', $auto['variants']['mariadb']['sql']);
        self::assertSame([
            ['key' => 'user__id_1', 'source' => 'user.id'],
            ['key' => 'user__id', 'source' => 'user__id'],
        ], $auto['variants']['mysql']['bindings']);
        self::assertCount(1, $auto['variants']['standard']['bindings']);
        $target = $this->report([$input], 'read', ['--dialect' => 'mariadb']);
        self::assertSame(['mariadb' => $auto['variants']['mariadb']], $target['variants']);
        self::assertSame(['.', '..', 'mapping.xml'], scandir($this->input));
        $text = $this->runCommand(['--in' => [$input], '--statement' => 'read', '--dialect' => 'mysql']);
        self::assertStringContainsString('App\Weather::read(user, user__id)', $text);
        self::assertStringContainsString('Result  rows    Return type  array', $text);
        self::assertStringContainsString(':user__id_1 <- user.id', $text);
        self::assertStringNotContainsString('LOCK IN SHARE MODE', $text);
    }

    public function testExplainDistinguishesTheKeySourceFromTheDeferredSqlClause(): void
    {
        $input = $this->mapping(<<<'XML'
<insert id="add" textSubstitution="raw" returning="id">
  INSERT INTO stations (name) VALUES (#{name}) ${tail}
</insert>
XML);
        $report = $this->report([$input], 'add');
        self::assertSame('returningKey', $report['result']);
        self::assertSame('id', $report['variants']['default']['deferred']['returning']);
        $text = $this->runCommand(['--in' => [$input], '--statement' => 'add']);
        self::assertStringContainsString('Result  returningKey    Return type  implicit', $text);
        self::assertStringContainsString('deferred', $text);
        self::assertStringContainsString('returning', $text);
    }

    public function testUpsertReportsTheConflictAndTheActualInvalidationPlans(): void
    {
        $path = self::FIXTURES . 'codegen/codegen-collection-upsert.xml';
        $report = $this->report([$path], 'put', ['--dialect' => 'sqlite'])['write'];
        self::assertSame('pg', $report['upsert']);
        self::assertSame(['org_id', 'id'], $report['upsertConflict']);
        self::assertSame(['post_id', 'body'], $report['upsertUpdate']);
        self::assertTrue($report['writesOnConflict']);
        self::assertSame(['comment__id', 'comment__orgId'], $report['entityEvictions'][0]['bindings']);
        self::assertSame('upsert_region', $report['collectionEvictions'][0]['path']);
        self::assertSame('UNCONFIRMED', $report['writeGraph'][0]['snapshot']);

        $query = $this->mapping('<insert id="keep" upsert="mysql" upsertConflict="id">INSERT INTO t (id) VALUES (1)</insert>');
        $keep = $this->report([$query], 'keep')['write'];
        self::assertTrue($keep['writesOnConflict']);
        self::assertFalse($keep['explicitConflictTarget']);
    }

    public function testNestedCommentsReportTheChosenSqlOrTheMissingTarget(): void
    {
        $file = $this->mapping(<<<'XML'
<select id="read" resultType="array" globalFilter="tenant_id = #{tenant}">
  SELECT s.offset FROM samples s /* a /* b */ ORDER BY #{ghost} */ ORDER BY s.offset
</select>
XML);
        $failure = $this->runCommand(['--in' => [$file], '--statement' => 'read'], 1);
        self::assertStringContainsString('--dialect pg', $failure);
        $report = $this->report([$file], 'read', ['--dialect' => 'pg']);
        self::assertSame(['tenant'], $report['parameters']);
        self::assertSame('SELECT s.offset FROM samples s /* a /* b */ ORDER BY #{ghost} */ WHERE tenant_id = :tenant ORDER BY s.offset',
            $report['variants']['pg']['sql']);
        self::assertSame([['key' => 'tenant', 'source' => 'tenant']], $report['variants']['pg']['bindings']);
    }

    public function testDynamicTreeIncludesBindChooseLoopAndEmptyPathWithoutInventingAQuery(): void
    {
        $input = $this->mapping(<<<'XML'
<select id="find" resultType="array" globalFilter="enabled = #{enabled}">
  <bind name="label" value="trim(name)"/>
  SELECT * FROM stations
  <where>
    <choose>
      <when test="null != name and !(ids == ((null)))">name = #{label}</when>
      <otherwise>id IN <foreach collection="ids" item="item" open="(" close=")" separator="," empty="(NULL)">#{item}</foreach></otherwise>
    </choose>
  </where>
</select>
XML);
        $report = $this->report([$input], 'find');
        $variant = $report['variants']['default'];
        self::assertNull($variant['sql']);
        self::assertSame('dynamic SQL', $variant['runtime']);
        self::assertSame(['enabled = :enabled'], $variant['deferred']['conditions']);
        self::assertSame(['key' => 'enabled', 'source' => 'enabled'], $variant['bindings'][0]);
        $nodes = array_column($variant['nodes'], null, 'kind');
        self::assertSame('trim(name)', $nodes['bind']['expression']);
        $choice = $nodes['where']['children'][0];
        self::assertSame('choose', $choice['kind']);
        self::assertSame('name != null and !(ids == null)', $choice['when'][0]['test']);
        self::assertSame(['name', 'ids'], $choice['when'][0]['inputs']);
        self::assertSame(['label'], $choice['when'][0]['children'][0]['inputs']);
        $loop = array_column($choice['otherwise'], null, 'kind')['foreach'];
        self::assertSame('ids', $loop['collection']);
        self::assertSame('item', $loop['item']);
        self::assertSame('(NULL)', $loop['empty']['template']);
        self::assertSame(['item'], $loop['children'][0]['inputs']);
        $text = $this->runCommand(['--in' => [$input], '--statement' => 'find']);
        self::assertStringContainsString('foreach', $text);
        self::assertStringContainsString('trim(name)', $text);
    }

    public function testSelectKeyAndIdentifierSubstitutionHaveSeparateShapes(): void
    {
        $input = $this->mapping(<<<'XML'
<insert id="add">
  INSERT INTO readings(n) VALUES(#{n})
  <selectKey resultType="int">SELECT 5 --2 + #{n}</selectKey>
</insert>
<select id="sorted" resultType="array" textSubstitution="identifier">
  SELECT id FROM readings ORDER BY ${sort}
</select>
XML);
        $insert = $this->report([$input], 'add');
        self::assertSame('AFTER', $insert['selectKey']['order']);
        self::assertSame([], $insert['selectKey']['variants']['standard']['bindings']);
        self::assertSame('n', $insert['selectKey']['variants']['mysql']['bindings'][0]['source']);
        self::assertFalse($insert['write']['lastInsertId']);
        $sort = $this->report([$input], 'sorted');
        self::assertSame('identifier', $sort['textSubstitution']);
        self::assertNull($sort['variants']['default']['sql']);
        self::assertSame(['sort'], $sort['variants']['default']['textInputs']);
        self::assertStringContainsString('${sort}', $sort['variants']['default']['template']);
    }

    public function testSingleRowUpdateIdentifiesTheBindingsThatCanAdvanceASnapshot(): void
    {
        $xml = self::FIXTURES . 'codegen/codegen-managed-stations.xml';
        $update = $this->report([$xml], 'changeTemperature')['write'];
        self::assertSame([
            'resultMap' => 'Station',
            'argument' => 'station',
            'keyBindings' => ['station__id'],
            'fields' => ['temperature' => 'station__temperature'],
            'masked' => false,
        ], $update['singleRowUpdate']);
        self::assertSame('MERGE', $update['writeGraph'][0]['snapshot']);

        $input = $this->input . '/computed.xml';
        file_put_contents($input, str_replace('= #{station.temperature}', '= 1 + #{station.temperature}', file_get_contents($xml)));
        self::assertArrayNotHasKey('singleRowUpdate', $this->report([$input], 'changeTemperature')['write']);
    }

    public function testReadAndWriteReportsIncludeRelationsCacheAndGraphDecisions(): void
    {
        $xml = self::FIXTURES . 'codegen/codegen-post-';
        $lazy = $this->report([$xml . 'select-collection-cache-lazy.xml'], 'findPostsByUser');
        $collection = $lazy['read']['relations'][0];
        self::assertSame('lazy', $collection['load']);
        self::assertSame('findCommentsByPost', $collection['select']);
        self::assertStringEndsWith('Post::comments', $collection['collectionCache']);
        $nested = $this->report([$xml . 'nested-select-batch-chunk.xml'], 'findPostsByUser');
        self::assertSame('join', $nested['read']['relations'][0]['load']);
        self::assertSame('comments.author', $nested['read']['relations'][1]['path']);
        self::assertSame(2, $nested['read']['relations'][1]['batchChunk']);
        $write = $this->report([$xml . 'select-collection-cache-dynamic-lookup.xml'], 'updateComment');
        self::assertSame('findCommentById', $write['write']['collectionEvictions'][0]['lookup']);
        self::assertSame('update_lookup_dual', $write['write']['collectionEvictions'][0]['path']);
        self::assertSame('default', $write['write']['collectionEvictions'][0]['lookupClient']);
        self::assertSame(['postId' => 'post_id'], $write['write']['collectionEvictions'][0]['oldKeyColumns']);
        $lookup = $this->report([$xml . 'select-collection-cache-dynamic-lookup-alias.xml'], 'findCommentById');
        self::assertArrayNotHasKey('primaryKeyLookup', $lookup['read']);
        self::assertSame('post_id', $lookup['read']['cacheLookup']['columns']['post_owner_ref']);
        self::assertSame('id', $lookup['read']['cacheLookup']['arguments'][0]['paramName']);
        self::assertSame(['updateComment'], $write['write']['writeGraph'][0]['order']);
    }

    public function testAttributesAndHybridUseTheDefiningFile(): void
    {
        $php = __DIR__ . '/../Support/Interfaces/';
        copy($php . 'ScalarReturnRepository.php', $this->input . '/ScalarReturnRepository.php');
        copy($php . 'HybridWeatherRepository.php', $this->input . '/HybridWeatherRepository.php');
        copy(self::FIXTURES . 'hybrid/weather/weather.xml', $this->input . '/weather.xml');
        $attribute = $this->report([$this->input], 'countUsers');
        self::assertSame('attribute', $attribute['source']['type']);
        self::assertSame('SELECT COUNT(*) FROM users', $attribute['variants']['default']['sql']);
        $update = $this->report([$this->input], 'changeTemperature');
        self::assertSame('attribute', $update['source']['type']);
        self::assertStringEndsWith('/HybridWeatherRepository.php', $update['source']['file']);
        self::assertSame('station.temperature', $update['variants']['default']['bindings'][0]['source']);
        $read = $this->report([$this->input], 'readStation');
        self::assertSame('xml', $read['source']['type']);
        self::assertSame($this->input . '/weather.xml', $read['source']['file']);
        self::assertTrue($read['read']['tracksIdentity']);
        self::assertNotEmpty($read['read']['primaryKeyLookup']);
    }

    public function testDiscoveryReadsAllInterfaceDeclarationsAndSkipsCommentsAndStrings(): void
    {
        $file = $this->input . '/Reports.php';
        file_put_contents($file, <<<'PHP'
<?php
namespace Test\Support\Interfaces {
    /*
    interface ResultMapWithoutSelectRepository {}
    */
    $example = 'interface ResultMapOnNonSelectRepository {}';
}
namespace Test\ExampleReports {
    use Archetype\Mapping\{Mapper, Select};
    #[Mapper(namespace: 'App\First')] interface First {
        #[Select(sql: 'SELECT 1')] public function first(): int;
    }
    #[Mapper(namespace: 'App\Second')] interface Second {
        #[Select(sql: 'SELECT 2')] public function second(): int;
    }
}
PHP);
        require_once $file;
        $first = $this->report([$this->input], 'first');
        self::assertSame('App\First', $first['mapper']);
        self::assertSame('SELECT 1', $first['variants']['default']['sql']);
        $second = $this->report([$this->input], 'second');
        self::assertSame('App\Second', $second['mapper']);
        self::assertSame($file, $second['source']['file']);
    }

    public function testErrorsIdentifyMissingAndAmbiguousStatementsAndAllowQualification(): void
    {
        $input = self::FIXTURES . 'e2e';
        $args = ['--in' => [$input]];
        self::assertStringContainsString('--statement', $this->runCommand($args, 2));
        self::assertStringContainsString('Unknown statement', $this->runCommand($args + ['--statement' => 'typo'], 2));
        $args['--statement'] = 'getUser';
        $ambiguous = $this->runCommand($args, 2);
        self::assertStringContainsString('--namespace', $ambiguous);
        self::assertStringContainsString('Archetype\E2E\PessimisticLock', $ambiguous);
        $report = $this->report([$input], 'getUser', ['--namespace' => 'Archetype\E2E\PessimisticLock']);
        self::assertSame('FOR UPDATE', $report['variants']['default']['lock']);
        self::assertStringContainsString('Unknown statement', $this->runCommand($args + ['--namespace' => 'Unknown'], 2));
    }

    public function testToolDoesNotRenderOrCreateFiles(): void
    {
        $file = $this->mapping('<select id="one" resultType="array">SELECT 1</select>');
        $tool = new ExplainTool($this->input);
        $report = $tool->execute(new MappingOptions([$file], dialect: 'postgresql'), 'one');
        self::assertSame('pg', $report['dialect']);
        self::assertSame('SELECT 1', $report['variants']['pg']['sql']);
        self::assertSame(['.', '..', 'mapping.xml'], scandir($this->input));
    }

    public function testCompilerWarningIsInsideJsonAndErrorHandlerIsRestored(): void
    {
        $before = set_error_handler(static fn(): bool => false);
        try {
            $file = self::FIXTURES . 'collisions/mapper-collision-1.xml';
            $report = $this->report([$file], 'getUser');
            self::assertStringContainsString("Return type 'mixed'", $report['warnings'][0]);
            self::assertStringContainsString('getUser', $report['warnings'][0]);
            self::assertStringContainsString('Unknown statement', $this->runCommand(['--in' => [$file], '--statement' => 'missing'], 2));
        } finally {
            restore_error_handler();
        }
        $after = set_error_handler(static fn(): bool => false);
        restore_error_handler();
        self::assertSame($before, $after);
    }

    private function mapping(string $body): string
    {
        $path = $this->input . '/mapping.xml';
        file_put_contents($path, '<mapper namespace="App\Weather">' . $body . '</mapper>');
        return $path;
    }

    private function report(array $paths, string $id, array $options = []): array
    {
        $output = $this->runCommand(['--in' => $paths, '--statement' => $id, '--json' => true] + $options);
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    private function runCommand(array $options, int $status = 0): string
    {
        $command = new CommandTester(new ExplainCommand());
        $actual = $command->execute($options);
        self::assertSame($status, $actual, $command->getDisplay());
        return $command->getDisplay();
    }
}
