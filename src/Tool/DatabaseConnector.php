<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;

/** @internal Connection settings shared by the schema and seed commands. */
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
        $driver ??= $this->inferDriver();
        if ($driver === null) {
            throw new ToolException('Unable to infer DB driver. Provide --db pg|mysql and env.');
        }

        $registry = new ClientRegistry();
        if ($driver === 'pgsql') {
            $registry->registerPdoPg('default', $this->envParams('PG'));
        } elseif ($driver === 'mysql') {
            $registry->registerPdoMy('default', $this->envParams('MYSQL'));
        } else {
            throw new ToolException('Unsupported database driver: ' . $driver, ToolException::EXIT_INVALID_INPUT);
        }

        $client = $registry->get('default');
        if (!$client instanceof PdoClient) {
            throw new ToolException('Schema and seed require a PDO client.', ToolException::EXIT_DB);
        }
        return [$client, $driver];
    }

    private function inferDriver(): ?string
    {
        if ($this->envPresent('PG')) {
            return 'pgsql';
        }
        if ($this->envPresent('MYSQL')) {
            return 'mysql';
        }
        return null;
    }

    private function envPresent(string $kind): bool
    {
        if ($kind === 'PG') {
            return (bool)$this->envValue('PG', 'HOST') && (bool)$this->envValue('PG', 'DB') && (bool)$this->envValue('PG', 'USER');
        }
        if ($kind === 'MYSQL') {
            return ((bool)$this->envValue('MYSQL', 'HOST') || (bool)$this->envValue('MYSQL', 'SOCKET'))
                && (bool)$this->envValue('MYSQL', 'DB')
                && (bool)$this->envValue('MYSQL', 'USER');
        }
        return false;
    }

    private function envValue(string $kind, string $name): ?string
    {
        $schema = getenv("ARCHETYPE_SCHEMA_{$kind}_{$name}");
        if ($schema !== false && $schema !== '') {
            return $schema;
        }
        $test = getenv("ARCHETYPE_TEST_{$kind}_{$name}");
        if ($test !== false && $test !== '') {
            return $test;
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function envParams(string $kind): array
    {
        if ($kind === 'PG') {
            $host = $this->envValue('PG', 'HOST');
            $db = $this->envValue('PG', 'DB');
            $user = $this->envValue('PG', 'USER');
            if (!$host || !$db || !$user) {
                throw new ToolException('Missing Postgres env.');
            }
            $params = [
                'host' => $host,
                'dbname' => $db,
                'username' => $user,
                'password' => (string)($this->envValue('PG', 'PASS') ?? ''),
                'connection_name' => 'default',
            ];
            $port = $this->envValue('PG', 'PORT');
            if ($port) {
                $params['port'] = (int)$port;
            }
            $sslmode = $this->envValue('PG', 'SSLMODE');
            if ($sslmode) {
                $params['sslmode'] = $sslmode;
            }
            return $params;
        }

        $host = $this->envValue('MYSQL', 'HOST');
        $socket = $this->envValue('MYSQL', 'SOCKET');
        $db = $this->envValue('MYSQL', 'DB');
        $user = $this->envValue('MYSQL', 'USER');
        if ((!$host && !$socket) || !$db || !$user) {
            throw new ToolException('Missing MySQL env.');
        }
        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => (string)($this->envValue('MYSQL', 'PASS') ?? ''),
            'connection_name' => 'default',
        ];
        if ($socket) {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = $this->envValue('MYSQL', 'PORT');
            if ($port) {
                $params['port'] = (int)$port;
            }
        }
        $charset = $this->envValue('MYSQL', 'CHARSET');
        if ($charset) {
            $params['charset'] = $charset;
        }
        return $params;
    }
}
