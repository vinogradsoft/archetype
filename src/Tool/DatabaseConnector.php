<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;

/** @internal Resolve a configured PDO client at the tool boundary. */
final class DatabaseConnector
{
    /** @return 'pgsql'|'mysql'|null */
    public static function driverFromOption(?string $db): ?string
    {
        return match ($db) {
            null, '' => null,
            'pg' => 'pgsql',
            'mysql' => 'mysql',
            default => throw new ToolException('Unsupported --db value: ' . $db, ToolException::EXIT_INVALID_INPUT),
        };
    }

    /** @return array{PdoClient, 'pgsql'|'mysql'} */
    public function connect(?string $driver): array
    {
        $registry = new ClientRegistry();
        $selected = DatabaseEnvironment::Schema->register($registry, $driver);
        if ($selected === null) {
            throw new ToolException(match ($driver) {
                'pgsql' => 'Missing Postgres env.',
                'mysql' => 'Missing MySQL env.',
                default => 'Unable to infer DB driver. Provide --db pg|mysql and env.',
            });
        }
        return [self::openDefault($registry), $selected];
    }

    public static function openDefault(ClientRegistry $registry): PdoClient
    {
        try {
            $client = $registry->get('default');
        } catch (\RuntimeException $failure) {
            throw ToolException::database($failure);
        }
        if (!$client instanceof PdoClient) {
            throw new ToolException('Expected a PDO client for the configured database.', ToolException::EXIT_DB);
        }
        return $client;
    }
}
