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

        $esc = static fn(string $v): string => addcslashes($v, ";\\");

        $parts = ['mysql:'];
        $kv = [];

        if (!empty($this->params['unix_socket'])) {
            $kv[] = 'unix_socket=' . $esc((string)$this->params['unix_socket']);
        } else {
            if (!empty($this->params['host'])) {
                $kv[] = 'host=' . $esc((string)$this->params['host']);
            }
            if (!empty($this->params['port'])) {
                $kv[] = 'port=' . $esc((string)$this->params['port']);
            }
        }

        if (isset($this->params['dbname'])) {
            $kv[] = 'dbname=' . $esc((string)$this->params['dbname']);
        }

        if (!empty($this->params['charset'])) {
            $kv[] = 'charset=' . $esc((string)$this->params['charset']);
        }

        $this->dsnString = implode('', $parts) . implode(';', $kv);
        return $this->dsnString;
    }
}
