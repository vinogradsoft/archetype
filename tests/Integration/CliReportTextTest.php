<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cli\ArchetypeApplication;
use Archetype\Codegen\Output\GenerationManifest;
use Archetype\Tool\ExplainTool;
use Archetype\Tool\MappingOptions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** @group security */
final class CliReportTextTest extends TestCase
{
    private const string NAME = "Ветер🌦<info>\r\nОтчёт\t\x1B\x7F\u{85}\u{9B}\u{2028}\u{2029}\u{202E}";
    private const string DISPLAY = 'Ветер🌦<info>\r\nОтчёт\t\x1B\x7F\u0085\u009b\u2028\u2029\u202e';
    private string $root;
    private string $input;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/archetype-cli-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root, 0700));
        $this->input = $this->root . '/' . self::NAME . '.xml';
        file_put_contents($this->input, <<<'XML'
<mapper namespace="App\Weather">
  <select id="read" resultType="array" client="погода&#10;&lt;info&gt;&#x85;">SELECT 'ветер&lt;info&gt;&#x9B;
штиль' FROM stations WHERE id = #{id}</select>
  <select id="search" resultType="array">SELECT 'осень&#x2028;'
FROM stations<if test="id != null"> WHERE id = #{id}</if></select>
  <insert id="add">INSERT INTO stations(id) VALUES(#{id})
    <selectKey resultType="int">SELECT MAX(id) FROM stations /* &lt;comment&gt;
&#x2029; */</selectKey>
  </insert>
</mapper>
XML);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public static function decoration(): iterable
    {
        yield 'plain' => [false];
        yield 'decorated' => [true];
    }

    /** @dataProvider decoration */
    public function testDiagnosticsListsOneLiteralLinePerFile(bool $decorated): void
    {
        $args = ['--in' => [$this->input], '--list' => true, '--strict' => true, '--no-sql' => true];
        $text = $this->output('diagnostics', $args, $decorated);
        self::assertSame($this->root . '/' . self::DISPLAY . ".xml\nParsed: 1 mapper(s)\nSQL validation skipped (--no-sql)\n", $text);
        $json = $this->json('diagnostics', $args, $decorated);
        self::assertSame([$this->input], $json['input']['files']);
        self::assertSame(1, $json['parse']['parsed']);
    }

    public static function sqlBlocks(): iterable
    {
        yield 'static' => ['read', "SELECT 'ветер<info>\\u009b\n  штиль' FROM stations WHERE id = :id"];
        yield 'dynamic' => ['search', "template  SELECT 'осень\\u2028'\n        FROM stations"];
        yield 'selectKey' => ['add', "selectKey [default]\n  SELECT MAX(id) FROM stations /* <comment>\n  \\u2029 */"];
    }

    /** @dataProvider sqlBlocks */
    public function testExplainPreservesSqlLinesAndKeepsOtherValuesOnOneLine(string $statement, string $sql): void
    {
        $args = ['--in' => [$this->input], '--statement' => $statement];
        $original = (new ExplainTool())->execute(new MappingOptions([$this->input]), $statement);
        foreach ([true, false] as $decorated) {
            self::assertSame($original, $this->json('explain', $args, $decorated));
            $text = $this->output('explain', $args, $decorated);
            self::assertStringContainsString(self::DISPLAY . ".xml\nClient  ", $text);
            self::assertStringContainsString($sql, $text);
            if ($statement === 'read') {
                self::assertSame("погода\n<info>\u{85}", $original['client']);
                self::assertStringContainsString('Client  погода\n<info>\u0085    Dialect  auto', $text);
            }
        }
    }

    /** @dataProvider decoration */
    public function testSeedListsTheOriginalFile(bool $decorated): void
    {
        $file = $this->root . '/' . self::NAME . '.sql';
        file_put_contents($file, 'SELECT 1;');
        $seed = $this->output('seed', ['--in' => $file, '--dry-run' => true], $decorated);
        self::assertSame("Found 1 file(s):\n  - " . $this->root . '/' . self::DISPLAY . ".sql\n", $seed);
    }

    /** @dataProvider decoration */
    public function testManagedChangesReferToTheOriginalFiles(bool $decorated): void
    {
        $dir = $this->root . '/php';
        self::assertTrue(mkdir($dir));
        $old = self::NAME . '.php';
        file_put_contents($dir . '/' . $old, '<?php');
        $manifest = GenerationManifest::encode([$old => hash('sha256', '<?php')]);
        file_put_contents($dir . '/.archetype-codegen.json', $manifest);
        $args = ['--in' => [$this->input], '--out' => $dir, '--managed' => true, '--list' => true];
        $preview = $this->output('codegen', $args + ['--dry-run' => true], $decorated);
        self::assertStringContainsString("remove {$dir}/" . self::DISPLAY . ".php\n", $preview);
        self::assertFileExists($dir . '/' . $old);
        self::assertSame($manifest, file_get_contents($dir . '/.archetype-codegen.json'));
        $actual = $this->output('codegen', $args, $decorated);
        self::assertStringContainsString("remove {$dir}/" . self::DISPLAY . ".php\n", $actual);
        self::assertFileDoesNotExist($dir . '/' . $old);
    }

    /** @dataProvider decoration */
    public function testXmlReportPathsAreFormattedOnlyForDisplay(bool $decorated): void
    {
        $out = $this->root . '/' . self::NAME;
        $args = ['--in' => [$this->input], '--out' => $out, '--report-out' => $out . '.json', '--list' => true];
        $text = $this->output('xml:merge', $args, $decorated);
        self::assertSame(3, substr_count($text, self::DISPLAY));
        $report = json_decode(file_get_contents($out . '.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($out, $report['merged']['outDir']);
        self::assertSame($this->input, $report['origins'][0]['sourceFile']);
        self::assertSame($report, $this->json('xml:merge', $args, $decorated));
    }

    /** @dataProvider decoration */
    public function testSchemaDiffKeepsValuesDistinctFromConsoleStyles(bool $decorated): void
    {
        $from = $this->root . '/before.json';
        $to = $this->root . '/after.json';
        $table = self::NAME . '</info>';
        file_put_contents($from, '{"driver":"pgsql","tables":{}}');
        file_put_contents($to, json_encode(['tables' => [$table => ['columns' => ['id' => ['type' => 'int', 'nullable' => false]]]]], JSON_THROW_ON_ERROR));
        $args = ['action' => 'diff', '--from' => $from, '--to' => $to];
        $json = $this->json('schema', $args, $decorated);
        self::assertSame(["+ table {$table}"], $json['changes']);
        self::assertSame('+ table ' . self::DISPLAY . "</info>\n", $this->output('schema', $args, $decorated));
        $drop = ['--from' => $to, '--to' => $from] + $args;
        $text = $this->output('schema', $drop, $decorated);
        self::assertStringStartsWith('- table ' . self::DISPLAY . "</info>\n", $text);
        self::assertStringContainsString('BREAKING:', $text);
        self::assertSame(2, substr_count($text, '<info>'));
        self::assertSame($decorated, str_contains($text, "\x1B["));
    }

    /** @dataProvider decoration */
    public function testSchemaSqlAndPlanKeepOriginalValues(bool $decorated): void
    {
        $from = $this->root . '/before.json';
        $to = $this->root . '/after.json';
        $plan = $this->root . '/' . self::NAME . '.json';
        $literal = "ясно<info>да</info> завтра\u{2028}";
        $data = ['tables' => ['stations' => ['columns' => ['note' => ['type' => 'text', 'nullable' => true, 'default' => "'{$literal}'"]]]]];
        file_put_contents($from, '{"driver":"pgsql","tables":{}}');
        file_put_contents($to, json_encode($data, JSON_THROW_ON_ERROR));
        $args = ['--from' => $from, '--to' => $to];
        $sql = ['action' => 'diff', '--sql' => true] + $args;
        $raw = $this->json('schema', $sql, $decorated)['up']['statements'];
        self::assertStringContainsString($literal, $raw[0]);
        $text = $this->output('schema', $sql, $decorated);
        self::assertStringContainsString("ясно<info>да</info> завтра\\u2028", $text);
        $saved = $this->output('schema', ['action' => 'plan', '--out' => $plan] + $args, $decorated);
        self::assertSame('Migration plan written to ' . $this->root . '/' . self::DISPLAY . ".json\n", $saved);
        self::assertSame($raw, json_decode(file_get_contents($plan), true, flags: JSON_THROW_ON_ERROR)['migration']['up']['statements']);
    }

    private function json(string $command, array $args, bool $decorated): array
    {
        return json_decode($this->output($command, ['--json' => true] + $args, $decorated), true, flags: JSON_THROW_ON_ERROR);
    }

    private function output(string $command, array $args, bool $decorated): string
    {
        $tester = new CommandTester((new ArchetypeApplication())->find($command));
        $code = $tester->execute($args, ['decorated' => $decorated]);
        self::assertSame(0, $code, $tester->getDisplay());
        return $tester->getDisplay();
    }
}
