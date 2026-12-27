<?php
declare(strict_types=1);

namespace Test\Integration\Support;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Test\Support\SqliteAccess;

/** One database and cache per test. Scenarios own their schema and query observers. */
trait SqliteCacheFixture
{
    private PdoClient $db;
    private ClientRegistry $clients;
    private ArrayL2CacheFactory $cache;
    private StatisticsCacheLogger $logger;

    private function setUpCache(?SqliteAccess $access = null): void
    {
        $this->db = new PdoClient($access ?? new SqliteAccess([]));
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $this->logger = new StatisticsCacheLogger();
    }
}
