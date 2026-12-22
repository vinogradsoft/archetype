<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;

/** Disposable E2E databases use only ARCHETYPE_TEST_* settings. */
trait SchemaDatabase
{
    public static function databaseDrivers(): iterable
    {
        yield 'PostgreSQL' => ['pg', 'pgsql'];
        yield 'MySQL' => ['mysql', 'mysql'];
    }

    private function client(string $db): PdoClient
    {
        $registry = new ClientRegistry();
        if ($db === 'pg') {
            $params = ServerDatabase::parameters('pgsql');
            $registry->registerPdoPg('default', $params);
        } else {
            $params = ServerDatabase::parameters('mysql');
            $registry->registerPdoMy('default', $params);
        }
        $client = $registry->get('default');
        self::assertInstanceOf(PdoClient::class, $client);
        return $client;
    }
}
