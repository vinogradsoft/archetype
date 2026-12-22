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

        $parts = $this->hostAndPort();
        foreach (['dbname', 'sslmode', 'sslrootcert', 'sslcert', 'sslkey', 'sslcrl', 'application_name'] as $key) {
            if (isset($this->params[$key])) {
                $parts[] = $this->dsnPart($key);
            }
        }
        return $this->dsnString = 'pgsql:' . implode(';', $parts);
    }
}
