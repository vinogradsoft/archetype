<?php
declare(strict_types=1);

namespace Archetype\Database;

final class PgSqlPdoAccess extends AbstractPdoDatabaseAccess
{

    public function getDsn(): string
    {
        if ($this->dsnString !== null) {
            return $this->dsnString;
        }

        $esc = static fn(string $v): string => addcslashes($v, ";\\");

        $parts = ['pgsql:'];

        $kv = [];
        if (!empty($this->params['host'])) {
            $kv[] = 'host=' . $esc((string)$this->params['host']);
        }
        if (!empty($this->params['port'])) {
            $kv[] = 'port=' . $esc((string)$this->params['port']);
        }
        if (isset($this->params['dbname'])) {
            $kv[] = 'dbname=' . $esc((string)$this->params['dbname']);
        }

        if (isset($this->params['sslmode'])) {
            $kv[] = 'sslmode=' . $esc((string)$this->params['sslmode']);
        }
        if (isset($this->params['sslrootcert'])) {
            $kv[] = 'sslrootcert=' . $esc((string)$this->params['sslrootcert']);
        }
        if (isset($this->params['sslcert'])) {
            $kv[] = 'sslcert=' . $esc((string)$this->params['sslcert']);
        }
        if (isset($this->params['sslkey'])) {
            $kv[] = 'sslkey=' . $esc((string)$this->params['sslkey']);
        }
        if (isset($this->params['sslcrl'])) {
            $kv[] = 'sslcrl=' . $esc((string)$this->params['sslcrl']);
        }

        if (isset($this->params['application_name'])) {
            $kv[] = 'application_name=' . $esc((string)$this->params['application_name']);
        }

        $this->dsnString = implode(';', $parts) . implode(';', $kv);
        return $this->dsnString;
    }

}
