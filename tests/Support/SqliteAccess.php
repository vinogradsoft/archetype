<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Database\AbstractPdoDatabaseAccess;

final class SqliteAccess extends AbstractPdoDatabaseAccess
{
    public function getDsn(): string
    {
        return $this->dsnString ?? 'sqlite::memory:';
    }
}
