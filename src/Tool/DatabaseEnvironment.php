<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\ClientRegistry;

/** @internal Only schema and seed may override individual test connection settings. */
enum DatabaseEnvironment
{
    case Test;
    case Schema;

    /** @return 'pgsql'|'mysql'|null The first complete configuration, without opening a connection. */
    public function register(ClientRegistry $registry, ?string $driver): ?string
    {
        foreach ($driver === null ? ['pgsql', 'mysql'] : [$driver] as $candidate) {
            $params = $this->parameters($candidate);
            if ($params === null) {
                continue;
            }
            if ($candidate === 'pgsql') {
                $registry->registerPdoPg('default', $params);
                return 'pgsql';
            }
            $registry->registerPdoMy('default', $params);
            return 'mysql';
        }
        return null;
    }

    /** @return array<string, string|int>|null */
    public function parameters(string $driver): ?array
    {
        $prefix = match ($driver) {
            'pgsql' => 'PG_',
            'mysql' => 'MYSQL_',
            default => throw new ToolException('Unsupported database driver: ' . $driver, ToolException::EXIT_INVALID_INPUT),
        };
        $host = $this->value($prefix . 'HOST');
        $socket = $driver === 'mysql' ? $this->value('MYSQL_SOCKET') : null;
        $db = $this->value($prefix . 'DB');
        $user = $this->value($prefix . 'USER');
        if (($host === null && $socket === null) || $db === null || $user === null) {
            return null;
        }
        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => $this->value($prefix . 'PASS') ?? '',
            'connection_name' => 'default',
        ];
        if ($socket !== null) {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = $this->value($prefix . 'PORT');
            if ($port !== null) {
                $params['port'] = (int)$port;
            }
        }
        $option = $driver === 'pgsql' ? 'sslmode' : 'charset';
        $value = $this->value($prefix . strtoupper($option));
        if ($value !== null) {
            $params[$option] = $value;
        }
        return $params;
    }

    private function value(string $key): ?string
    {
        if ($this === self::Schema) {
            $value = getenv("ARCHETYPE_SCHEMA_{$key}");
            if ($value !== false && $value !== '') {
                return $value;
            }
        }
        $value = getenv("ARCHETYPE_TEST_{$key}");
        return $value === false || $value === '' ? null : $value;
    }
}
