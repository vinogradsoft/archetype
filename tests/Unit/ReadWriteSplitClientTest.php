<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\ReadWriteSplitClient;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;

final class ReadWriteSplitClientTest extends TestCase
{
    public function testSelectUsesReplicaBeforeAnyWrite(): void
    {
        $primary = new RwFakeClient();
        $replica = new RwFakeClient();
        $clock = 0;
        $client = new ReadWriteSplitClient($primary, $replica, 1.0, function () use (&$clock): int {
            return $clock;
        });

        $client->select('select 1');

        $this->assertSame(0, $primary->selectCalls);
        $this->assertSame(1, $replica->selectCalls);
    }

    public function testWriteEnablesStickyReadsOnPrimary(): void
    {
        $primary = new RwFakeClient();
        $replica = new RwFakeClient();
        $clock = 0;
        $client = new ReadWriteSplitClient($primary, $replica, 1.0, function () use (&$clock): int {
            return $clock;
        });

        $client->update('update users set name = :name', ['name' => 'n']);
        $client->select('select 1');

        $this->assertSame(1, $primary->updateCalls);
        $this->assertSame(1, $primary->selectCalls);
        $this->assertSame(0, $replica->selectCalls);
    }

    public function testStickyExpiresBackToReplica(): void
    {
        $primary = new RwFakeClient();
        $replica = new RwFakeClient();
        $clock = 0;
        $client = new ReadWriteSplitClient($primary, $replica, 1.0, function () use (&$clock): int {
            return $clock;
        });

        $client->insert('insert into users(id) values(:id)', ['id' => 1]);

        $clock = 500_000_000; // 0.5 sec: sticky still active
        $client->select('select 1');
        $this->assertSame(1, $primary->selectCalls);

        $clock = 1_100_000_000; // 1.1 sec: sticky expired
        $client->select('select 1');
        $this->assertSame(1, $replica->selectCalls);
    }

    public function testTransactionForcesPrimaryForReads(): void
    {
        $primary = new RwFakeClient();
        $replica = new RwFakeClient();
        $client = new ReadWriteSplitClient($primary, $replica, 0.0);

        $client->select('select before tx');
        $this->assertSame(1, $replica->selectCalls);

        $tx = $client->getTransactionManager();
        $this->assertTrue($tx->beginTransaction());
        $client->select('select in tx');
        $this->assertTrue($tx->commit());

        $this->assertSame(1, $primary->selectCalls);

        $client->select('select after tx');
        $this->assertSame(2, $replica->selectCalls);
    }

    public function testRegistryRegisterReadWriteBuildsRoutingClient(): void
    {
        $registry = new ClientRegistry();
        $primary = new RwFakeClient();
        $replica = new RwFakeClient();

        $registry->register('default.primary', static fn (): Client => $primary);
        $registry->register('default.replica', static fn (): Client => $replica);
        $registry->registerReadWrite('default', 'default.primary', 'default.replica', 60.0);

        $client = $registry->get('default');
        $client->select('select 1');
        $client->delete('delete from users where id = :id', ['id' => 1]);
        $client->select('select 2');

        $this->assertSame(1, $replica->selectCalls);
        $this->assertSame(1, $primary->deleteCalls);
        $this->assertSame(1, $primary->selectCalls);
    }
}

final class RwFakeClient implements Client
{
    public int $selectCalls = 0;
    public int $selectStreamCalls = 0;
    public int $insertCalls = 0;
    public int $updateCalls = 0;
    public int $deleteCalls = 0;
    public RwFakeTransactionExecutor $tx;

    public function __construct()
    {
        $this->tx = new RwFakeTransactionExecutor();
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        $this->selectCalls++;
        return [];
    }

    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null): iterable
    {
        $this->selectStreamCalls++;
        yield from [];
    }

    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        $this->insertCalls++;
        return ['lastInsertId' => null, 'rowCount' => 1, 'rows' => []];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        $this->updateCalls++;
        return ['rowCount' => 1];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        $this->deleteCalls++;
        return ['rowCount' => 1];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->tx;
    }
}

final class RwFakeTransactionExecutor implements TransactionExecutor
{
    private int $level = 0;

    #[\Override]
    public function beginTransaction(): bool
    {
        $this->level++;
        return true;
    }

    #[\Override]
    public function commit(): bool
    {
        if ($this->level > 0) {
            $this->level--;
        }
        return true;
    }

    #[\Override]
    public function rollBack(): bool
    {
        if ($this->level > 0) {
            $this->level--;
        }
        return true;
    }

    #[\Override]
    public function getName(): string
    {
        return 'rw';
    }

    #[\Override]
    public function getLevel(): int
    {
        return $this->level;
    }
}
