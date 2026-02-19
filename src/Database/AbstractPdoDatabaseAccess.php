<?php
declare(strict_types=1);

namespace Archetype\Database;

abstract class AbstractPdoDatabaseAccess implements DatabaseAccess
{
    /** @var array<string, mixed> */
    protected readonly array $params;

    protected ?string $dsnString;

    /**
     * @param array<string,mixed> $params
     */
    public function __construct(array $params, ?string $dsnString = null)
    {
        $this->params = $params;
        $this->dsnString = $dsnString;
    }

    public function getUsername(): string
    {
        return (string)($this->params['username'] ?? '');
    }

    public function getPassword(): string
    {
        return (string)($this->params['password'] ?? '');
    }

    /** @return array<int, mixed> */
    public function getOptions(): array
    {
        /** @var array<int,mixed> $opts */
        $opts = $this->params['db_options'] ?? [];
        return $opts;
    }

    /** @return array<int|string, mixed> */
    public function getAttributes(): array
    {
        /** @var array<int|string,mixed> $attrs */
        $attrs = $this->params['db_attributes'] ?? [];
        return $attrs;
    }

    public function getName(): string
    {
        return (string)($this->params['connection_name'] ?? 'default');
    }

    abstract public function getDsn(): string;
}
