<?php
declare(strict_types=1);

namespace Archetype\Database;

final class MySqlPdoAccess extends AbstractPdoDatabaseAccess
{
    public function getDsn(): string
    {
        if ($this->dsnString !== null) {
            return $this->dsnString;
        }

        $socket = (string)($this->params['unix_socket'] ?? '');
        $parts = $socket === '' ? $this->hostAndPort() : [$this->dsnPart('unix_socket')];
        if (isset($this->params['dbname'])) {
            $parts[] = $this->dsnPart('dbname');
        }
        if ((string)($this->params['charset'] ?? '') !== '') {
            $parts[] = $this->dsnPart('charset');
        }
        return $this->dsnString = 'mysql:' . implode(';', $parts);
    }
}
