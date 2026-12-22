<?php
declare(strict_types=1);

namespace Archetype\Database;

use PDO;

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
        $opts = $this->settings('db_options');
        if (isset($this->params['emulate_prepares'])) {
            $value = filter_var($this->params['emulate_prepares'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($value === null) {
                throw new \InvalidArgumentException('Invalid emulate_prepares value. Expected a boolean.');
            }
            $opts[PDO::ATTR_EMULATE_PREPARES] = $value;
        }
        return $opts + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
    }

    /** @return array<int, mixed> */
    public function getAttributes(): array
    {
        return $this->settings('db_attributes');
    }

    /** @return array<int, mixed> */
    private function settings(string $name): array
    {
        $entries = $this->params[$name] ?? [];
        if (!is_array($entries)) {
            throw new \InvalidArgumentException("{$name} must be an array of PDO attributes.");
        }
        $settings = [];
        foreach ($entries as $key => $value) {
            if (!is_int($key)) {
                throw new \InvalidArgumentException("{$name} requires integer PDO attribute keys.");
            }
            $settings[$key] = $value;
        }
        return $settings;
    }

    public function getName(): string
    {
        return (string)($this->params['connection_name'] ?? 'default');
    }

    /** @return list<string> */
    protected function hostAndPort(): array
    {
        $parts = [];
        foreach (['host', 'port'] as $key) {
            if ((string)($this->params[$key] ?? '') !== '') {
                $parts[] = $this->dsnPart($key);
            }
        }
        return $parts;
    }

    protected function dsnPart(string $key): string
    {
        return $key . '=' . addcslashes((string)$this->params[$key], ";\\");
    }

    abstract public function getDsn(): string;
}
