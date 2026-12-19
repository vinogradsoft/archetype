<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Embeddable\ExampleEmbeddable\Money;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class DbE2eEmbeddableTest extends TestCase
{
    private const string TABLE = 'products';

    private static bool $generated = false;
    private static ?string $registryClass = null;

    public function testEmbeddableWithPostgres(): void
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

    public function testEmbeddableWithMySql(): void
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
        $this->resetTable($registry);
        $this->seedRows($registry);

        $mapper = $this->createMapper($registry);
        $product = $mapper->getProduct(1);
        $price = MapperHelper::readKey($product, 'price');
        self::assertInstanceOf(Money::class, $price);
        self::assertSame(1200, MapperHelper::readKey($price, 'amount'));
        self::assertSame('USD', MapperHelper::readKey($price, 'currency'));
        self::assertNull(MapperHelper::readKey($mapper->getProduct(2), 'price'));

        MapperHelper::assignKey($product, 'name', 'phone-updated');
        MapperHelper::assignKey($product, 'price', new Money(1500, 'EUR'));

        $mapper->updateProduct($product, [
            'name' => true,
            'price_amount' => true,
            'price_currency' => true,
        ]);

        $client = $registry->get('default');
        $rows = $client->select('SELECT name, price_amount, price_currency FROM products WHERE id = ?', [1]);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('phone-updated', (string)$row['name']);
        $this->assertSame(1500, (int)$row['price_amount']);
        $this->assertSame('EUR', (string)$row['price_currency']);

        MapperHelper::assignKey($product, 'price', new Money(1700, 'GBP'));
        $mapper->updateProduct($product, ['price_amount' => true]);
        $row = $client->select('SELECT price_amount, price_currency FROM products WHERE id = ?', [1])[0];
        self::assertSame(1700, (int)$row['price_amount']);
        self::assertSame('EUR', $row['price_currency']);

        MapperHelper::assignKey($product, 'price', null);
        $mapper->updateProduct($product, ['price_amount' => true, 'price_currency' => true]);
        $row = $client->select('SELECT price_amount, price_currency FROM products WHERE id = ?', [1])[0];
        self::assertNull($row['price_amount']);
        self::assertNull($row['price_currency']);
    }

    private function resetTable(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::TABLE);
        $client->update(
            'CREATE TABLE ' . self::TABLE . ' (' .
            'id INTEGER PRIMARY KEY, ' .
            'name VARCHAR(255) NOT NULL, ' .
            'price_amount INTEGER NULL, ' .
            'price_currency VARCHAR(8) NULL' .
            ')'
        );
    }

    private function seedRows(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update(
            "INSERT INTO products (id, name, price_amount, price_currency) VALUES " .
            "(1, 'phone', 1200, 'USD'), " .
            "(2, 'book', NULL, NULL)"
        );
    }

    private function createMapper(ClientRegistry $registry): object
    {
        $this->ensureGenerated();

        $registryClass = self::$registryClass;
        if ($registryClass === null) {
            throw new \RuntimeException('Generated registry class was not resolved.');
        }

        return $registryClass::create($registry);
    }

    private function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-embeddable.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $written = $generator->write($mapping, $this->rootPath('var/generated'));
        foreach ($written as $file) {
            require_once $file;
        }

        $context = new GeneratorContext();
        $baseName = $mapping->mapper->getClassPrefix() ?? $context->baseNameFromNamespace($mapping->mapper->getNamespace());
        self::$registryClass = $mapping->mapper->getNamespace() . '\\' . $baseName . 'Registry';
        self::$generated = true;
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
