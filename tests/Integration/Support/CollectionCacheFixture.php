<?php
declare(strict_types=1);

namespace Test\Integration\Support;

use Archetype\Cache\Region;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;

/** Create a fresh session over the regions and client owned by the test. */
final class CollectionCacheFixture
{
    /**
     * @template T of object
     * @param callable(ClientRegistry,SessionContext,L2FailureFactory): T $create
     * @return T
     */
    public static function mapper(callable $create, Client $client, Region $collection, ?Region $entity = null): object
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn(): Client => $client);
        $entities = $entity === null ? [] : [$entity->getName() => $entity];
        $collections = [$collection->getName() => $collection];
        $ttl = array_fill_keys(array_keys($collections + $entities), 0);
        $cache = new L2FailureFactory(new RegionsConfiguration(0, $ttl), $entities, $collections);
        return $create($clients, new SessionContext(), $cache);
    }
}
