<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\ReadWriteSplitClient;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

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

    public function testStreamProjectionFollowsReadRouting(): void
    {
        $primary = new RwFakeClient();
        $replica = new RwFakeClient();
        $client = new ReadWriteSplitClient($primary, $replica, 0.0);
        self::assertSame([false], iterator_to_array($client->selectStream('SELECT flag', firstColumn: true)));
        self::assertSame(1, $replica->selectStreamCalls);
        $client->getTransactionManager()->beginTransaction();
        self::assertSame([['flag' => false]], iterator_to_array($client->selectStream('SELECT flag')));
        self::assertSame(1, $primary->selectStreamCalls);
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

    public function testStickyWritesRequireCommitHooksBeforeChangingData(): void
    {
        $primary = new RwFakeClient();
        $client = new ReadWriteSplitClient($primary, new RwFakeClient());
        $primary->tx->beginTransaction();
        try {
            $client->delete('DELETE FROM items');
            self::fail('Expected sticky reads to require transaction hooks');
        } catch (\LogicException $e) {
            self::assertStringContainsString('TransactionHookExecutor', $e->getMessage());
        } finally {
            $primary->tx->rollBack();
        }
        self::assertSame(0, $primary->deleteCalls);
    }

    public function testNoCommitHooksNeededWithoutReplicaOrWithStickyReadsDisabled(): void
    {
        $primary = new RwFakeClient();
        $primary->tx->beginTransaction();
        (new ReadWriteSplitClient($primary))->insert('INSERT INTO items VALUES (1)');
        (new ReadWriteSplitClient($primary, new RwFakeClient(), 0.0))->delete('DELETE FROM items');
        $primary->tx->commit();

        self::assertSame(1, $primary->insertCalls);
        self::assertSame(1, $primary->deleteCalls);
    }

    public function testKnownReplicaLimitsApplyEvenWhenPrimaryDoesNotAdvertiseCapabilities(): void
    {
        $replica = new class extends RwFakeClient implements ProviderCapabilitiesProvider {
            public function providerCapabilities(): ProviderCapabilities
            {
                return new ProviderCapabilities(true, false, false, false, false, false, false);
            }
        };
        $caps = (new ReadWriteSplitClient(new RwFakeClient(), $replica))->providerCapabilities();
        self::assertFalse($caps->supports(ProviderCapabilities::FEATURE_STREAM));
        self::assertTrue($caps->supports(ProviderCapabilities::FEATURE_BULK));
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

class RwFakeClient implements Client
{
    public int $selectCalls = 0;
    public int $selectStreamCalls = 0;
    public int $insertCalls = 0;
    public int $updateCalls = 0;
    public int $deleteCalls = 0;
    public RecordingTransactionExecutor $tx;

    public function __construct()
    {
        $this->tx = new RecordingTransactionExecutor();
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        $this->selectCalls++;
        return [];
    }

    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null, bool $firstColumn = false): iterable
    {
        $this->selectStreamCalls++;
        yield $firstColumn ? false : ['flag' => false];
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
