<?php
declare(strict_types=1);

namespace Test\Integration;

use PHPUnit\Framework\TestCase;

final class RepositorySignatureTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/archetype-signature-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/in', 0700, true);
    }

    protected function tearDown(): void
    {
        $paths = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($paths as $path) {
            $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($this->dir);
    }

    /** @dataProvider invalidDeclarations */
    public function testInvalidDeclarationStopsTheEntireBuildBeforeWriting(string $mode, string $declaration): void
    {
        file_put_contents($this->dir . '/in/first.xml', <<<'XML'
<mapper namespace="App\First"><select id="countRows" resultType="int">SELECT 1</select></mapper>
XML);
        $mapper = match ($mode) {
            'xml' => '',
            'attributes' => "#[Mapper('App\Stats')]",
            'hybrid' => "#[Mapper('App\Stats', xml: 'stats.xml')]",
        };
        $select = $mode === 'xml' ? '' : "#[Select('SELECT #{id}')]";
        file_put_contents($this->dir . '/in/Queries.php', <<<PHP
<?php
namespace App;
use Archetype\Mapping\{Mapper, Select};
{$mapper}
interface Queries
{
    {$select}
    {$declaration}
}
PHP);
        if ($mode === 'xml') {
            file_put_contents($this->dir . '/in/stats.xml', <<<'XML'
<mapper namespace="App\Stats" interface="App\Queries">
  <select id="read" resultType="int">SELECT #{id}</select>
</mapper>
XML);
        } elseif ($mode === 'hybrid') {
            file_put_contents($this->dir . '/in/stats.xml', '<mapper namespace="App\Stats"/>');
        }
        $output = $this->generate(1);
        self::assertStringContainsString('App\Queries::read(', $output);
        self::assertDirectoryDoesNotExist($this->dir . '/out');
    }

    public static function invalidDeclarations(): iterable
    {
        yield 'xml' => ['xml', 'public static function read(int $id): int;'];
        yield 'attributes' => ['attributes', 'public function &read(int $id): int;'];
        yield 'hybrid' => ['hybrid', 'public function read((\Countable&\Iterator)|int $id): int;'];
    }

    public function testGeneratedRepositoryLoadsAndForwardsArgumentsInAFreshProcess(): void
    {
        file_put_contents($this->dir . '/base.php', <<<'PHP'
<?php
namespace App;
interface BaseQueries extends \Countable
{
    public const int DEFAULT_ID = 7;
    public function read(int|null &$id = self::DEFAULT_ID): ?int;
}
PHP);
        file_put_contents($this->dir . '/in/Queries.php', <<<'PHP'
<?php
namespace App;
use Archetype\Mapping\{Mapper, Select};
require __DIR__ . '/../base.php';

#[Mapper('App\Stats', xml: 'stats.xml')]
interface Queries extends BaseQueries
{
    #[Select('SELECT COUNT(*) FROM readings WHERE id IN
        <foreach collection="ids" item="id" open="(" close=")" separator="," empty="null">#{id}</foreach>')]
    public function countMatches(int ...$ids): int;
}
PHP);
        file_put_contents($this->dir . '/in/stats.xml', <<<'XML'
<mapper namespace="App\Stats">
  <select id="read" resultType="int">SELECT id FROM readings WHERE id = #{id}</select>
  <select id="count" resultType="int">SELECT COUNT(*) FROM readings</select>
</mapper>
XML);
        $this->generate(0);
        $output = $this->php(['-r', <<<'PHP'
require $argv[1];
require $argv[2] . '/in/Queries.php';
foreach (glob($argv[2] . '/out/App/Stats/*.php') as $file) {
    require $file;
}
$client = new Archetype\Database\PdoClient(new Test\Support\SqliteAccess([]));
$client->update('CREATE TABLE readings (id INTEGER PRIMARY KEY)');
$client->insert('INSERT INTO readings VALUES (3), (7), (9)');
$clients = new Archetype\Database\ClientRegistry();
$clients->register('default', static fn() => $client);
$mapper = App\Stats\StatsRegistry::create($clients, new Archetype\Mapper\SessionContext());
$repo = new App\Stats\StatsRepository($mapper);
$id = 9;
$none = null;
echo json_encode([
    $repo->read(), $repo->read($id), $repo->read($none),
    $repo->countMatches(3, 7, 11), $repo->countMatches(),
    count($repo), (string) (new ReflectionMethod($repo, 'count'))->getReturnType(),
], JSON_THROW_ON_ERROR);
PHP, dirname(__DIR__, 2) . '/vendor/autoload.php', $this->dir], 0);
        self::assertSame('[7,9,null,2,0,3,"int"]', $output);
    }

    private function generate(int $exit): string
    {
        return $this->php([
            dirname(__DIR__, 2) . '/bin/archetype', 'codegen',
            '--in', $this->dir . '/in', '--out', $this->dir . '/out',
            '--autoload', $this->dir . '/in/Queries.php', '--autoload-policy', 'any',
        ], $exit);
    }

    /** @param list<string> $args */
    private function php(array $args, int $expected): string
    {
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, ...$args])) . ' 2>&1', $lines, $exit);
        $output = implode("\n", $lines);
        self::assertSame($expected, $exit, $output);
        return $output;
    }
}
