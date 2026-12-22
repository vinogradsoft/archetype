<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

final class DbE2eInheritanceTest extends TestCase
{
    /** @var array<string, string> */
    private static array $registryClassByFixture = [];

    public function testInheritanceWithPostgres(): void
    {
        $this->runScenario(ServerDatabase::registry('pgsql'));
    }

    public function testInheritanceWithMySql(): void
    {
        $this->runScenario(ServerDatabase::registry('mysql'));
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
        $registryClass = self::$registryClassByFixture[$fixturePath] ??= GeneratedClasses::loadXml(ProjectRoot::path($fixturePath));
        return $registryClass::create($registry, new SessionContext());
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
}
