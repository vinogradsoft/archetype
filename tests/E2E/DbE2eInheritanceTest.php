<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class DbE2eInheritanceTest extends TestCase
{
    /** @var array<string, string> */
    private static array $registryClassByFixture = [];

    public function testInheritanceWithPostgres(): void
    {
        $params = $this->pgParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_PG_HOST, ARCHETYPE_TEST_PG_DB, ARCHETYPE_TEST_PG_USER to run Postgres e2e test.');
        }

        $registry = new ClientRegistry();
        $logger = $this->sqlLogger();
        if ($logger !== null) {
            $params['logger'] = $logger;
        }
        $registry->registerPdoPg('default', $params);

        $this->runScenario($registry);
    }

    public function testInheritanceWithMySql(): void
    {
        $params = $this->mysqlParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_MYSQL_HOST (or _SOCKET), ARCHETYPE_TEST_MYSQL_DB, ARCHETYPE_TEST_MYSQL_USER to run MySQL e2e test.');
        }

        $registry = new ClientRegistry();
        $logger = $this->sqlLogger();
        if ($logger !== null) {
            $params['logger'] = $logger;
        }
        $registry->registerPdoMy('default', $params);

        $this->runScenario($registry);
    }

    private function runScenario(ClientRegistry $registry): void
    {
        $this->resetTables($registry);

        $jtiMapper = $this->createMapper($registry, 'tests/fixtures/xml/codegen/codegen-jti.xml');
        $jtiMapper->insertAnimal(10, 'dog', 'jti-dog');
        $jtiMapper->insertDog(10, 1);
        $jtiMapper->insertAnimal(11, 'cat', 'jti-cat');
        $jtiMapper->insertCat(11, 7);

        $jtiDog = $jtiMapper->getAnimal(10);
        $jtiCat = $jtiMapper->getAnimal(11);
        $this->assertInstanceOf('Archetype\\Codegen\\Jti\\ExampleJti\\Dog', $jtiDog);
        $this->assertInstanceOf('Archetype\\Codegen\\Jti\\ExampleJti\\Cat', $jtiCat);

        $jtiMapper->deleteDog(10);
        $jtiMapper->deleteAnimal(10);
        $this->assertAnimalMissing(static fn (): mixed => $jtiMapper->getAnimal(10));

        $tpcMapper = $this->createMapper($registry, 'tests/fixtures/xml/codegen/codegen-tpc.xml');
        $tpcMapper->insertEagle(20, 'eagle', 'tpc-eagle', 220);
        $tpcMapper->insertPenguin(21, 'penguin', 'tpc-penguin', 30);

        $eagle = $tpcMapper->getAnimal(20);
        $penguin = $tpcMapper->getAnimal(21);
        $this->assertInstanceOf('Archetype\\Codegen\\Tpc\\ExampleTpc\\Eagle', $eagle);
        $this->assertInstanceOf('Archetype\\Codegen\\Tpc\\ExampleTpc\\Penguin', $penguin);
        $this->assertSame('tpc-eagle', MapperHelper::readKey($eagle, 'name'));
        $this->assertSame('tpc-penguin', MapperHelper::readKey($penguin, 'name'));
    }

    private function resetTables(ClientRegistry $registry): void
    {
        $client = $registry->get('default');

        $client->update('DROP TABLE IF EXISTS penguins');
        $client->update('DROP TABLE IF EXISTS eagles');
        $client->update('DROP TABLE IF EXISTS dogs');
        $client->update('DROP TABLE IF EXISTS cats');
        $client->update('DROP TABLE IF EXISTS animals');

        $client->update(
            'CREATE TABLE animals (' .
            'id INTEGER PRIMARY KEY, ' .
            'type VARCHAR(32) NOT NULL, ' .
            'name VARCHAR(255) NOT NULL, ' .
            'barks INTEGER NULL, ' .
            'lives INTEGER NULL' .
            ')'
        );
        $client->update(
            'CREATE TABLE dogs (' .
            'id INTEGER PRIMARY KEY, ' .
            'barks INTEGER NOT NULL' .
            ')'
        );
        $client->update(
            'CREATE TABLE cats (' .
            'id INTEGER PRIMARY KEY, ' .
            'lives INTEGER NOT NULL' .
            ')'
        );
        $client->update(
            'CREATE TABLE eagles (' .
            'id INTEGER PRIMARY KEY, ' .
            'type VARCHAR(32) NOT NULL, ' .
            'name VARCHAR(255) NOT NULL, ' .
            'wing_span INTEGER NOT NULL' .
            ')'
        );
        $client->update(
            'CREATE TABLE penguins (' .
            'id INTEGER PRIMARY KEY, ' .
            'type VARCHAR(32) NOT NULL, ' .
            'name VARCHAR(255) NOT NULL, ' .
            'swim_speed INTEGER NOT NULL' .
            ')'
        );
    }

    private function createMapper(ClientRegistry $registry, string $fixturePath): object
    {
        $registryClass = $this->ensureGenerated($fixturePath);
        return $registryClass::create($registry);
    }

    private function ensureGenerated(string $fixturePath): string
    {
        if (isset(self::$registryClassByFixture[$fixturePath])) {
            return self::$registryClassByFixture[$fixturePath];
        }

        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath($fixturePath);

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $written = $generator->write($mapping, $this->rootPath('var/generated'));
        foreach ($written as $file) {
            require_once $file;
        }

        $context = new GeneratorContext();
        $baseName = $mapping->mapper->getClassPrefix() ?? $context->baseNameFromNamespace($mapping->mapper->getNamespace());
        $registryClass = $mapping->mapper->getNamespace() . '\\' . $baseName . 'Registry';
        self::$registryClassByFixture[$fixturePath] = $registryClass;
        return $registryClass;
    }

    private function assertAnimalMissing(callable $fetch): void
    {
        try {
            $fetch();
            $this->fail('Expected missing animal to throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No rows returned', $e->getMessage());
        }
    }

    private function pgParams(): ?array
    {
        $host = getenv('ARCHETYPE_TEST_PG_HOST');
        $db = getenv('ARCHETYPE_TEST_PG_DB');
        $user = getenv('ARCHETYPE_TEST_PG_USER');
        if ($host === false || $db === false || $user === false) {
            return null;
        }

        $params = [
            'host' => $host,
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_PG_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        $port = getenv('ARCHETYPE_TEST_PG_PORT');
        if ($port !== false && $port !== '') {
            $params['port'] = (int)$port;
        }

        $sslmode = getenv('ARCHETYPE_TEST_PG_SSLMODE');
        if ($sslmode !== false && $sslmode !== '') {
            $params['sslmode'] = $sslmode;
        }

        return $params;
    }

    private function mysqlParams(): ?array
    {
        $db = getenv('ARCHETYPE_TEST_MYSQL_DB');
        $user = getenv('ARCHETYPE_TEST_MYSQL_USER');
        $host = getenv('ARCHETYPE_TEST_MYSQL_HOST');
        $socket = getenv('ARCHETYPE_TEST_MYSQL_SOCKET');
        if ($db === false || $user === false || ($host === false && $socket === false)) {
            return null;
        }

        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_MYSQL_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        if ($socket !== false && $socket !== '') {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = getenv('ARCHETYPE_TEST_MYSQL_PORT');
            if ($port !== false && $port !== '') {
                $params['port'] = (int)$port;
            }
        }

        $charset = getenv('ARCHETYPE_TEST_MYSQL_CHARSET');
        if ($charset !== false && $charset !== '') {
            $params['charset'] = $charset;
        }

        return $params;
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }

    private function sqlLogger(): ?callable
    {
        $enabled = getenv('ARCHETYPE_TEST_SQL_LOG');
        if ($enabled === false || $enabled === '' || $enabled === '0') {
            return null;
        }
        return static function (
            string $kind,
            string $sql,
            ?array $bind,
            string $conn,
            ?float $durationMs
        ): void {
            $time = $durationMs !== null ? sprintf('%.3fms', $durationMs) : 'n/a';
            fwrite(STDERR, "[{$conn}] {$kind} {$time} {$sql} " . json_encode($bind) . PHP_EOL);
        };
    }
}
