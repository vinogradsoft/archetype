<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Embeddable\ExampleEmbeddable\Money;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

final class DbE2eEmbeddableTest extends TestCase
{
    private const string TABLE = 'products';

    private static ?string $registryClass = null;

    public function testEmbeddableWithPostgres(): void
    {
        $this->runScenario(ServerDatabase::registry('pgsql'));
    }

    public function testEmbeddableWithMySql(): void
    {
        $this->runScenario(ServerDatabase::registry('mysql'));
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
        $registryClass = self::$registryClass ??= GeneratedClasses::loadXml(
            ProjectRoot::path('tests/fixtures/xml/codegen/codegen-embeddable.xml')
        );
        return $registryClass::create($registry, new SessionContext());
    }
}
