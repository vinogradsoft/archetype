<?php
declare(strict_types=1);

namespace Archetype\Tool;

/** @internal Identical SQL and direction share a history key across all attempts. */
final readonly class SchemaMigration
{
    public string $id;
    public ?string $oppositeId;
    /** @var 'up'|'down' */
    public string $direction;
    public ?string $actor;
    public string $mode;
    public string $txScope;
    public bool $transactional;

    /**
     * @param list<string> $statements
     * @param list<string> $oppositeStatements SQL for the other direction of the same diff.
     */
    public function __construct(
        public SchemaOptions $options,
        public string $driver,
        public array $statements,
        array $oppositeStatements = [],
    ) {
        $this->txScope = SchemaApplyPolicy::transactionScope($options);
        $this->transactional = $driver === 'pgsql' && $this->txScope !== 'none';
        $this->direction = $options->direction;
        $this->id = self::historyId($this->direction, $statements);
        $this->oppositeId = $oppositeStatements === []
            ? null
            : self::historyId($options->oppositeDirection, $oppositeStatements);
        $this->actor = self::actor($options->actor);
        $this->mode = $options->preflightOnly ? 'preflight' : ($options->dryRun ? 'dry-run' : 'execute');
    }

    /** @param list<string> $statements */
    private static function historyId(string $direction, array $statements): string
    {
        return sha1($direction . "\n" . implode(";\n", $statements));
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
