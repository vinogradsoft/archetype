<?php
declare(strict_types=1);

namespace Archetype\Tool;

/** @internal Identical SQL and direction share a history key across all attempts. */
final readonly class SchemaMigration
{
    public string $id;
    public string $direction;
    public ?string $actor;
    public string $mode;
    public string $txScope;
    public bool $transactional;

    /** @param list<string> $statements */
    public function __construct(
        public SchemaOptions $options,
        public string $driver,
        public array $statements,
    ) {
        $this->txScope = SchemaApplyPolicy::transactionScope($options);
        $this->transactional = $driver === 'pgsql' && $this->txScope !== 'none';
        $this->direction = $options->rollback ? 'down' : 'up';
        $this->id = sha1($this->direction . "\n" . implode(";\n", $statements));
        $this->actor = self::actor($options->actor);
        $this->mode = $options->preflightOnly ? 'preflight' : ($options->dryRun ? 'dry-run' : 'execute');
    }

    public function supportsTransactionScope(): bool
    {
        return $this->txScope !== 'all' || $this->transactional || $this->statements === [];
    }

    public function isExecutable(): bool
    {
        return $this->mode === 'execute' && $this->statements !== [] && $this->supportsTransactionScope();
    }

    private static function actor(?string $actor): ?string
    {
        foreach ([$actor, getenv('ARCHETYPE_SCHEMA_ACTOR'), getenv('USER'), getenv('USERNAME')] as $value) {
            $name = trim((string)$value);
            if ($name !== '') {
                return $name;
            }
        }
        return null;
    }
}
