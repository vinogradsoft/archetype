<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Database\PdoClient;
use Archetype\Database\ReadWriteSplitClient;
use Archetype\Database\TransactionHookExecutor;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class ReadWriteSplitTransactionTest extends TestCase
{
    private int $now = 0;
    private int $ticks = 0;
    private ReadWriteSplitClient $client;
    private TransactionHookExecutor $tx;

    protected function setUp(): void
    {
        $primary = $this->database('primary');
        $this->client = new ReadWriteSplitClient($primary, $this->database('replica'), 1.0, function (): int {
            ++$this->ticks;
            return $this->now;
        });
        $this->tx = $primary->getTransactionManager();
    }

    private function database(string $label): PdoClient
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
        $db->insert('INSERT INTO items VALUES (1, :label)', ['label' => $label]);
        return $db;
    }

    private function labels(): array
    {
        return array_column($this->client->select('SELECT label FROM items ORDER BY id'), 'label');
    }

    public function testWindowStartsAtTheOuterCommitAndIncludesReadsInEarlierHooks(): void
    {
        $this->tx->beginTransaction();
        $this->tx->addAfterCommitCallback(function (): void {
            self::assertSame(['changed', 'new'], $this->labels());
        });
        $this->tx->beginTransaction();
        $this->client->insert("INSERT INTO items VALUES (2, 'new')");
        $this->tx->commit();
        $this->client->update("UPDATE items SET label = 'changed' WHERE id = 1");
        $this->now = 9_000_000_000;
        self::assertSame(['changed', 'new'], $this->labels());
        $this->tx->commit();

        $this->now += 999_999_999;
        self::assertSame(['changed', 'new'], iterator_to_array(
            $this->client->selectStream('SELECT label FROM items ORDER BY id', firstColumn: true),
        ));
        $this->now++;
        self::assertSame(['replica'], $this->labels());
    }

    public function testRollbackDoesNotExtendAnEarlierCommittedWindow(): void
    {
        $this->client->update("UPDATE items SET label = 'saved'");
        $this->now = 700_000_000;
        $this->tx->beginTransaction();
        $this->client->delete('DELETE FROM items');
        $this->tx->rollBack();
        self::assertSame(['saved'], $this->labels());
        $this->now = 1_000_000_000;
        self::assertSame(['replica'], $this->labels());
    }

    public function testFailedStatementDoesNotStartAnAutocommitWindow(): void
    {
        try {
            $this->client->insert("INSERT INTO items VALUES (1, 'conflict')");
            self::fail('Expected a duplicate key');
        } catch (\PDOException $e) {
            self::assertSame('23000', $e->getCode());
        }

        self::assertSame(['replica'], $this->labels());
    }

    public function testRolledBackSavepointDoesNotPinReadOnlyOuterTransaction(): void
    {
        $this->tx->beginTransaction();
        $this->tx->beginTransaction();
        $this->client->delete('DELETE FROM items');
        $this->tx->rollBack();
        $this->tx->commit();
        self::assertSame(['replica'], $this->labels());
    }

    public function testReusedSavepointAndManyWritesStartOnlyOneWindow(): void
    {
        $this->tx->beginTransaction();
        $this->tx->beginTransaction();
        $this->client->delete('DELETE FROM items');
        $this->tx->rollBack();
        $this->tx->beginTransaction();
        for ($i = 0; $i < 10; ++$i) {
            $this->client->update('UPDATE items SET label = :label', ['label' => (string)$i]);
        }
        $this->tx->commit();
        $this->now = 3_000_000_000;
        $this->tx->commit();

        self::assertSame(1, $this->ticks);
        self::assertSame(['9'], $this->labels());
    }
}
