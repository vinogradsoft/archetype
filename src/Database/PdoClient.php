<?php
declare(strict_types=1);

namespace Archetype\Database;

use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlParameters;
use PDO;
use PDOException;
use PDOStatement;

/**
 * @phpstan-import-type DbBindValues from Client
 * @phpstan-import-type DbRows from Client
 * @phpstan-import-type DbRow from Client
 * @phpstan-import-type DbInsertResult from Client
 * @phpstan-import-type DbAffectResult from Client
 */
final class PdoClient implements Client, StatementCacheStatsProvider, ReturningCapabilityProvider, ProviderCapabilitiesProvider
{
    private readonly PDO $connection;
    private readonly string $connectionName;
    private ?string $driverName = null;
    private ?string $serverVersion = null;
    private ?PdoTransactionExecutor $transactionManager = null;
    private ?QueryLogCallback $logger;
    /** @var array<string, PdoStatementEntry> Idle statements, least recently returned first. */
    private array $statementCache = [];
    private int $statementCacheSize;
    private int $statementCacheHits = 0;
    private int $statementCacheMisses = 0;
    private int $statementCacheEvictions = 0;
    private string $returningMode;
    private bool $strictCapabilities;
    private ?bool $returningSupportedCache = null;
    private ?ProviderCapabilities $providerCapabilitiesCache = null;

    /**
     * @param null|callable(string,string,string,array<int,mixed>):\PDO $pdoFactory
     */
    public function __construct(
        AbstractPdoDatabaseAccess $databaseAccess,
        ?callable $logger = null,
        int $statementCacheSize = 128,
        string $returningMode = 'auto',
        bool $strictCapabilities = true,
        ?callable $pdoFactory = null,
    )
    {
        $this->connectionName = $databaseAccess->getName();
        $this->setLogger($logger);
        $this->statementCacheSize = max(0, $statementCacheSize);
        $this->returningMode = $this->normalizeReturningMode($returningMode);
        $this->strictCapabilities = $strictCapabilities;

        $factory = $pdoFactory !== null
            ? \Closure::fromCallable($pdoFactory)
            : static fn(string $dsn, string $user, string $pass, array $opts): PDO => new PDO($dsn, $user, $pass, $opts);

        $options = $databaseAccess->getOptions();
        $attributes = $databaseAccess->getAttributes();
        foreach ([$options, $attributes] as $settings) {
            if (array_key_exists(PDO::ATTR_ERRMODE, $settings) && $settings[PDO::ATTR_ERRMODE] !== PDO::ERRMODE_EXCEPTION) {
                throw new \InvalidArgumentException('PdoClient requires PDO::ERRMODE_EXCEPTION.');
            }
            if (array_key_exists(PDO::ATTR_DEFAULT_FETCH_MODE, $settings) && $settings[PDO::ATTR_DEFAULT_FETCH_MODE] !== PDO::FETCH_ASSOC) {
                throw new \InvalidArgumentException('PdoClient requires PDO::FETCH_ASSOC.');
            }
        }
        try {
            $this->connection = $factory(
                $databaseAccess->getDsn(),
                $databaseAccess->getUsername(),
                $databaseAccess->getPassword(),
                $options
            );
        } catch (PDOException $e) {
            $safeMessage = ExceptionMessageSanitizer::sanitizeAndRedactSecrets($e->getMessage(), 512);
            throw new \RuntimeException(
                "PDO connection failed for '{$this->connectionName}': {$safeMessage}",
                0,
                $e,
            );
        }

        if (!$this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION)
            || !$this->connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC)) {
            throw new \RuntimeException('PDO connection must support ERRMODE_EXCEPTION and FETCH_ASSOC.');
        }
        if ($pdoFactory !== null) {
            // A factory may supply an existing connection instead of constructing one with these options.
            $this->connection->setAttribute(PDO::ATTR_EMULATE_PREPARES, $options[PDO::ATTR_EMULATE_PREPARES] ?? false);
        }

        foreach ($attributes as $name => $value) {
            if (!$this->connection->setAttribute($name, $value)) {
                throw new \RuntimeException('Failed to set PDO attribute: ' . $name);
            }
        }
    }

    /** @var array<string,int> */
    private const array PARAM_TYPE_MAP = [
        'null'   => PDO::PARAM_NULL,
        'int'    => PDO::PARAM_INT,
        'string' => PDO::PARAM_STR,
        'stream' => PDO::PARAM_LOB,
        'bool'   => PDO::PARAM_BOOL,
    ];

    /**
     * @param DbBindValues|null $bindValues
     * @return DbRows
     */
    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        $start = $this->logger?->start();
        try {
            $entry = $this->executeStatement($query, $bindValues, select: true);
            try {
                $rows = $entry->statement->fetchAll();
            } finally {
                $this->releaseStatement($entry);
            }
        } finally {
            $this->logger?->record(
                'select', $query, $bindValues, $this->connectionName, $start,
                isset($rows) ? $this->getTransactionManager() : null,
            );
        }
        return $rows;
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return ($firstColumn is true ? iterable<int, mixed> : iterable<int, DbRow>)
     */
    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null, bool $firstColumn = false): iterable
    {
        $stream = $this->streamRows($query, $bindValues, $firstColumn);
        // Start execution now so finally also runs if the caller discards the stream.
        // A generator exhausted by valid() cannot be traversed again.
        return $stream->valid() ? $stream : new \EmptyIterator();
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return ($firstColumn is true ? \Generator<int, mixed> : \Generator<int, DbRow>)
     */
    private function streamRows(string $query, ?array $bindValues, bool $firstColumn): \Generator
    {
        $start = $this->logger?->start();
        $consumed = false;
        try {
            $entry = $this->executeStatement($query, $bindValues, select: true);
            try {
                $stmt = $entry->statement;
                if ($firstColumn && !$stmt->setFetchMode(PDO::FETCH_COLUMN, 0)) {
                    throw new \RuntimeException('Failed to select the first PDO column');
                }
                // Iteration distinguishes a boolean false from the end of the result.
                yield from $stmt;
            } finally {
                $this->releaseStatement($entry, $firstColumn);
            }
            $consumed = true;
        } finally {
            $this->logger?->record(
                'select', $query, $bindValues, $this->connectionName, $start,
                $consumed ? $this->getTransactionManager() : null,
            );
        }
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbInsertResult
     */
    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        $start = $this->logger?->start();
        try {
            $returning = SqlClauses::hasTopLevelReturning($query, SqlDialect::fromName($this->getDriverName() ?? '')?->lexerMode() ?? 'standard');
            if ($returning) {
                $this->assertReturningSupported();
            }
            $entry = $this->executeStatement($query, $bindValues);
            $stmt = $entry->statement;
            try {
                $hasRows = $returning && $stmt->columnCount() > 0;
                $rows = $hasRows ? $stmt->fetchAll() : [];
                // SQLite reports rowCount() = 0 even for successful INSERT … RETURNING.
                $count = $hasRows ? count($rows) : $stmt->rowCount();
            } finally {
                $this->releaseStatement($entry);
            }
            $result = [
                'lastInsertId' => $count === 0 ? null : $this->safeLastInsertId($query),
                'rowCount'     => $count,
                'rows'         => $rows,
            ];
        } finally {
            $this->logger?->record(
                'insert', $query, $bindValues, $this->connectionName, $start,
                isset($result) ? $this->getTransactionManager() : null,
            );
        }
        return $result;
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        return $this->affect('update', $query, $bindValues);
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        return $this->affect('delete', $query, $bindValues);
    }

    /**
     * @param 'update'|'delete' $kind
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    private function affect(string $kind, string $query, ?array $bindValues): array
    {
        $start = $this->logger?->start();
        try {
            $entry = $this->executeStatement($query, $bindValues);
            $count = $entry->statement->rowCount();
            $this->releaseStatement($entry);
        } finally {
            $this->logger?->record(
                $kind, $query, $bindValues, $this->connectionName, $start,
                isset($count) ? $this->getTransactionManager() : null,
            );
        }
        return ['rowCount' => $count];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transactionManager
            ??= new PdoTransactionExecutor($this->connectionName, $this->connection);
    }

    public function setLogger(?callable $logger): void
    {
        $this->logger = $logger === null ? null : new QueryLogCallback($logger);
    }

    public function validateSql(string $query): void
    {
        $this->releaseStatement($this->prepareStatement($query));
    }

    /** @param DbBindValues|null $bindValues */
    private function executeStatement(string $query, ?array $bindValues, bool $select = false): PdoStatementEntry
    {
        $this->transactionManager?->assertUsable();
        try {
            if ($select && ($bindValues === null || $bindValues === [])) {
                $sql = $this->sqlForPdo($query, $this->getDriverName(), direct: true);
                $stmt = $this->connection->query($sql);
                if ($stmt === false) {
                    throw new \RuntimeException('Query failed to execute');
                }
                return new PdoStatementEntry($stmt);
            }
            return $this->executePrepared($query, $bindValues);
        } catch (PDOException $error) {
            $this->transactionManager?->recordStatementFailure($this->getDriverName(), $error);
            throw $error;
        }
    }

    // PDO_PGSQL scans for placeholders in query() as well as prepare().
    // Keep the original SQL for logging and statement cache keys.
    private function sqlForPdo(string $sql, ?string $driver, bool $direct = false): string
    {
        if ($driver !== 'pgsql' || (!str_contains($sql, ':') && !str_contains($sql, '?'))) {
            return $sql;
        }
        // With emulation, query() sends doubled operator question marks verbatim.
        $unescape = $direct && str_contains($sql, '??')
            && (bool)$this->connection->getAttribute(PDO::ATTR_EMULATE_PREPARES);
        $sql = SqlFragments::specializePostgresSql($sql, $unescape);
        return SqlParameters::forPostgresPrepare($sql);
    }

    /** @param DbBindValues|null $bindValues */
    private function executePrepared(string $query, ?array $bindValues): PdoStatementEntry
    {
        $bindValues ??= [];
        $entry = $this->prepareStatement($query, $bindValues);
        $stmt = $entry->statement;
        if ($entry->bindings !== []) {
            $bindValues = $this->expandRepeatedBindings($entry->bindings, $bindValues);
        }

        // execute(array) would bind false as an empty string and a stream as its resource ID.
        $this->bindValues($entry, $bindValues);
        if (!$stmt->execute()) {
            throw $this->statementError($stmt);
        }
        return $entry;
    }

    /**
     * @param array<string, list<string>> $bindings
     * @param DbBindValues $values
     * @return DbBindValues
     */
    private function expandRepeatedBindings(array $bindings, array $values): array
    {
        if (array_is_list($values)) {
            if (count($values) !== count($bindings) + array_sum(array_map(count(...), $bindings))) {
                throw new \InvalidArgumentException('Expected a value for each placeholder');
            }
            return $values;
        }

        if (count($values) !== count($bindings)) {
            throw new \InvalidArgumentException('Expected one value per named parameter');
        }
        foreach ($bindings as $name => $aliases) {
            $key = array_key_exists($name, $values) ? $name : ':' . $name;
            if (!array_key_exists($key, $values)) {
                throw new \InvalidArgumentException("Missing parameter :{$name}");
            }
            foreach ($aliases as $alias) {
                $values[$alias] = $values[$key];
            }
        }
        return $values;
    }

    /** @param DbBindValues|null $values Null means preparation without execution. */
    private function prepareStatement(string $query, ?array $values = null): PdoStatementEntry
    {
        $cache = $this->statementCacheSize > 0;
        $cacheKey = $query;
        $keys = null;
        if ($cache && $values !== null) {
            $keys = count($values) === 1 ? array_key_first($values) : array_keys($values);
            if ($values !== [] && $this->getDriverName() === 'mysql') {
                $cacheKey = $this->mysqlStatementKey($query, $values);
            }
        }
        $entry = $cache ? ($this->statementCache[$cacheKey] ?? null) : null;
        // An unchanged layout was checked before preparing this statement.
        if ($entry === null || $entry->keys !== $keys) {
            if ($values !== null && !array_is_list($values)) {
                self::assertNamedKeys($values);
            }
            $entry = $entry?->forChangedLayout($keys, $values);
        }
        if ($cache) {
            unset($this->statementCache[$cacheKey]);
            if ($entry !== null) {
                $this->statementCacheHits++;
                return $entry;
            }
            $this->statementCacheMisses++;
        }

        $bindings = [];
        $driver = $this->getDriverName();
        if ($driver === 'mysql' && substr_count($query, ':') > 1) {
            // Native MySQL prepares need a distinct name for each occurrence.
            ['sql' => $sql, 'bindings' => $bindings] = SqlParameters::planNamedPlaceholders($query);
        } else {
            $sql = $this->sqlForPdo($query, $driver);
        }
        $stmt = $this->connection->prepare($sql);
        if ($stmt === false) {
            throw new \RuntimeException('Failed to prepare statement');
        }

        return new PdoStatementEntry($stmt, $cache ? $cacheKey : null, $bindings, $keys);
    }

    /** @param DbBindValues $values */
    private static function assertNamedKeys(array $values): void
    {
        foreach ($values as $key => $_) {
            $name = SqlParameters::bindingName($key)
                ?? throw new \InvalidArgumentException('Named parameter key must have the form name or :name');
            if ($key !== $name && array_key_exists($name, $values)) {
                throw new \InvalidArgumentException("Duplicate named parameter :{$name}");
            }
        }
    }

    /**
     * MySQL can keep a numeric parameter type on the server and coerce a later text key to 0.
     * String and null bindings can share a plan. Separate the other types by parameter.
     * @param DbBindValues $values
     */
    private function mysqlStatementKey(string $query, array $values): string
    {
        $types = [];
        foreach ($values as $key => $raw) {
            $type = $this->bindingType($raw);
            if ($type !== PDO::PARAM_STR && $type !== PDO::PARAM_NULL) {
                if (count($values) === 1) {
                    return "\0" . $type . "\0" . $query;
                }
                $types[$key] = $type;
            }
        }
        if ($types === []) {
            return $query;
        }
        ksort($types);
        return "\0" . serialize($types) . $query;
    }

    private function releaseStatement(PdoStatementEntry $entry, bool $resetFetchMode = false): void
    {
        if (!$entry->statement->closeCursor()) {
            throw new \RuntimeException('Failed to close PDO cursor');
        }
        $key = $entry->cacheKey;
        if ($key === null || isset($this->statementCache[$key])) {
            return;
        }
        if ($resetFetchMode && !$entry->statement->setFetchMode(PDO::FETCH_DEFAULT)) {
            throw new \RuntimeException('Failed to restore the PDO fetch mode');
        }
        if ($entry->lobSlots !== []) {
            // PDO retains bound bytes after closeCursor(). Discard the plan if it
            // cannot be cleared, without turning a completed write into a failure.
            try {
                foreach ($entry->lobSlots as $slot) {
                    if (!$entry->statement->bindValue($slot, null, PDO::PARAM_NULL)) {
                        return;
                    }
                }
            } catch (\Throwable) {
                return;
            }
            $entry->lobSlots = [];
        }
        $this->statementCache[$key] = $entry;
        if (count($this->statementCache) > $this->statementCacheSize) {
            unset($this->statementCache[array_key_first($this->statementCache)]);
            $this->statementCacheEvictions++;
        }
    }

    /**
     * @param DbBindValues $bindValues
     */
    private function bindValues(PdoStatementEntry $entry, array $bindValues): void
    {
        $stmt = $entry->statement;
        $streams = [];
        foreach ($bindValues as $key => $raw) {
            $type = $this->bindingType($raw);
            $value = is_array($raw) ? $raw[0] : $raw;
            $slot = is_int($key) ? $key + 1 : $key;
            if ($type === PDO::PARAM_LOB && is_resource($value)) {
                // A repeated placeholder may be read more than once by the driver.
                // Bind the same bytes at every occurrence, even for a non-seekable stream.
                $id = get_resource_id($value);
                $value = $streams[$id] ??= stream_get_contents($value);
                if ($value === false) {
                    throw new \RuntimeException('Failed to read a binary PDO parameter.');
                }
            }
            if ($type === PDO::PARAM_LOB) {
                $entry->lobSlots[] = $slot;
            }
            if (!$stmt->bindValue($slot, $value, $type)) {
                throw $this->statementError($stmt);
            }
        }
    }

    private function statementError(PDOStatement $stmt): PDOException
    {
        // A caller that supplied an existing connection may have changed its error mode.
        $info = $stmt->errorInfo();
        $error = new PDOException("PDO statement failed with SQLSTATE {$info[0]}.");
        $error->errorInfo = $info;
        return $error;
    }

    private function bindingType(mixed $v): int
    {
        if (is_int($v)) {
            return PDO::PARAM_INT;
        }
        if (is_string($v) || is_float($v)) {
            return PDO::PARAM_STR;
        }
        if ($v === null) {
            return PDO::PARAM_NULL;
        }
        if (is_bool($v)) {
            return PDO::PARAM_BOOL;
        }

        if (is_array($v)) {
            if (count($v) !== 2 || !array_is_list($v)) {
                throw new \InvalidArgumentException('Expected a PDO binding pair [value, type].');
            }
            [$v, $type] = $v;
            if (is_string($type)) {
                $type = self::PARAM_TYPE_MAP[$type] ?? null;
            }
            if (!is_int($type) || (!in_array($type, self::PARAM_TYPE_MAP, true)
                && $type !== (PDO::PARAM_STR | PDO::PARAM_STR_NATL)
                && $type !== (PDO::PARAM_STR | PDO::PARAM_STR_CHAR))) {
                throw new \InvalidArgumentException('Unknown PDO parameter type.');
            }
        } else {
            $type = is_resource($v) ? PDO::PARAM_LOB : PDO::PARAM_STR;
        }

        if (is_resource($v)) {
            if ($type !== PDO::PARAM_LOB || get_resource_type($v) !== 'stream') {
                throw new \InvalidArgumentException('PDO stream parameters require PDO::PARAM_LOB.');
            }
        } elseif ($v !== null && !is_scalar($v) && !$v instanceof \Stringable) {
            throw new \InvalidArgumentException('Invalid PDO parameter value.');
        }
        return $type;
    }

    private function safeLastInsertId(string $sql): ?string
    {
        // PostgreSQL LASTVAL() is session-wide. SQLite keeps the previous rowid on a conflict update.
        if (!$this->supportsLastInsertId() || ($this->getDriverName() === 'sqlite' && SqlClauses::hasConflictUpdate($sql, 'sqlite'))) {
            return null;
        }
        try {
            $id = $this->connection->lastInsertId();
            return $id !== false && $id !== '' ? $id : null;
        } catch (PDOException) {
            return null;
        }
    }

    private function supportsLastInsertId(): bool
    {
        return in_array($this->getDriverName(), ['mysql', 'sqlite'], true);
    }

    private function getDriverName(): ?string
    {
        if ($this->driverName !== null) {
            return $this->driverName;
        }
        try {
            $name = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable) {
            $name = null;
        }
        $this->driverName = is_string($name) ? strtolower($name) : null;
        return $this->driverName;
    }

    public function driverName(): ?string
    {
        return $this->getDriverName();
    }

    #[\Override]
    public function statementCacheStats(): array
    {
        $hits = $this->statementCacheHits;
        $misses = $this->statementCacheMisses;
        $total = $hits + $misses;

        return [
            'enabled' => $this->statementCacheSize > 0,
            'capacity' => $this->statementCacheSize,
            'size' => count($this->statementCache),
            'hits' => $hits,
            'misses' => $misses,
            'evictions' => $this->statementCacheEvictions,
            'hitRatio' => $total > 0 ? $hits / $total : 0.0,
        ];
    }

    #[\Override]
    public function providerCapabilities(): ProviderCapabilities
    {
        if ($this->providerCapabilitiesCache !== null) {
            return $this->providerCapabilitiesCache;
        }

        $driver = $this->getDriverName();
        $locks = in_array($driver, ['pgsql', 'mysql'], true);
        $upsert = in_array($driver, ['pgsql', 'mysql', 'sqlite'], true);

        $returning = match ($this->returningMode) {
            'off' => false,
            'on' => true,
            default => $this->supportsReturning(),
        };

        return $this->providerCapabilitiesCache = new ProviderCapabilities(
            transactions: true,
            locks: $locks,
            upsert: $upsert,
            returning: $returning,
            stream: true,
            bulk: true,
            lastInsertId: $this->supportsLastInsertId(),
            dialect: $driver === 'mysql' && stripos($this->serverVersion() ?? '', 'mariadb') !== false
                ? SqlDialect::MariaDb : SqlDialect::fromName($driver ?? ''),
        );
    }

    /**
     * @return array{
     *   status:string,
     *   mode:string,
     *   strict:bool,
     *   driver:?string,
     *   detail?:string
     * }
     */
    #[\Override]
    public function returningCapability(): array
    {
        $driver = $this->getDriverName();

        if ($this->returningMode === 'off') {
            return [
                'status' => 'unsupported',
                'mode' => $this->returningMode,
                'strict' => $this->strictCapabilities,
                'driver' => $driver,
                'detail' => 'disabled by returning_mode=off',
            ];
        }
        if ($this->returningMode === 'on') {
            return [
                'status' => 'supported',
                'mode' => $this->returningMode,
                'strict' => $this->strictCapabilities,
                'driver' => $driver,
                'detail' => 'forced by returning_mode=on',
            ];
        }

        try {
            $supported = $this->supportsReturning();
        } catch (\Throwable $e) {
            return [
                'status' => 'unknown',
                'mode' => $this->returningMode,
                'strict' => $this->strictCapabilities,
                'driver' => $driver,
                'detail' => $e->getMessage(),
            ];
        }

        return [
            'status' => $supported ? 'supported' : 'unsupported',
            'mode' => $this->returningMode,
            'strict' => $this->strictCapabilities,
            'driver' => $driver,
        ];
    }

    private function assertReturningSupported(): void
    {
        if ($this->returningMode === 'off') {
            throw new \RuntimeException(
                "RETURNING is disabled for client '{$this->connectionName}' (returning_mode=off)."
            );
        }
        if ($this->returningMode === 'on') {
            return;
        }

        if ($this->supportsReturning()) {
            return;
        }

        $driver = $this->getDriverName() ?? 'unknown';
        throw new \RuntimeException(
            "RETURNING is not supported by '{$driver}' for client '{$this->connectionName}'. " .
            "Use selectKey/lastInsertId or set returning_mode=off."
        );
    }

    private function supportsReturning(): bool
    {
        if ($this->returningSupportedCache !== null) {
            return $this->returningSupportedCache;
        }

        $driver = $this->getDriverName();
        if ($driver === null) {
            if ($this->strictCapabilities) {
                throw new \RuntimeException(
                    "Unable to detect PDO driver for client '{$this->connectionName}' while checking RETURNING capability."
                );
            }
            return $this->returningSupportedCache = false;
        }

        if ($driver === 'pgsql') {
            return $this->returningSupportedCache = true;
        }

        if ($driver === 'mysql') {
            $serverVersion = $this->serverVersion();
            $supports = $this->isMariaDbReturningSupported($serverVersion);
            if ($supports === null) {
                if ($this->strictCapabilities) {
                    throw new \RuntimeException(
                        "Unable to detect MariaDB RETURNING support for client '{$this->connectionName}'. " .
                        "Set returning_mode=on/off explicitly."
                    );
                }
                return $this->returningSupportedCache = false;
            }
            return $this->returningSupportedCache = $supports;
        }

        if ($driver === 'sqlite') {
            $serverVersion = $this->serverVersion();
            $version = $this->extractVersionTriple($serverVersion);
            if ($version === null) {
                if ($this->strictCapabilities) {
                    throw new \RuntimeException(
                        "Unable to detect SQLite version for RETURNING capability on client '{$this->connectionName}'."
                    );
                }
                return $this->returningSupportedCache = false;
            }
            return $this->returningSupportedCache = $this->isAtLeast($version, 3, 35, 0);
        }

        if ($this->strictCapabilities) {
            throw new \RuntimeException(
                "Unsupported PDO driver '{$driver}' for RETURNING capability detection on client '{$this->connectionName}'."
            );
        }

        return $this->returningSupportedCache = false;
    }

    private function normalizeReturningMode(string $mode): string
    {
        $value = strtolower(trim($mode));
        return match ($value) {
            'off', 'auto', 'on' => $value,
            default => throw new \RuntimeException(
                "Invalid returning mode '{$mode}'. Allowed values: off, auto, on."
            ),
        };
    }

    private function serverVersion(): ?string
    {
        if ($this->serverVersion !== null) {
            return $this->serverVersion;
        }
        try {
            $value = $this->connection->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable) {
            return null;
        }
        return $this->serverVersion = is_string($value) && $value !== '' ? $value : null;
    }

    private function isMariaDbReturningSupported(?string $serverVersion): ?bool
    {
        if ($serverVersion === null || $serverVersion === '') {
            return null;
        }
        if (stripos($serverVersion, 'mariadb') === false) {
            return false;
        }

        $version = null;
        if (preg_match('/(\d+)\.(\d+)\.(\d+)-mariadb/i', $serverVersion, $m) === 1) {
            $version = [(int)$m[1], (int)$m[2], (int)$m[3]];
        }
        if ($version === null) {
            $version = $this->extractVersionTriple($serverVersion);
        }
        if ($version === null) {
            return null;
        }

        return $this->isAtLeast($version, 10, 5, 0);
    }

    /**
     * @return array{int,int,int}|null
     */
    private function extractVersionTriple(string $value): ?array
    {
        if (preg_match('/(\d+)\.(\d+)(?:\.(\d+))?/', $value, $m) !== 1) {
            return null;
        }
        return [(int)$m[1], (int)$m[2], isset($m[3]) ? (int)$m[3] : 0];
    }

    /**
     * @param array{int,int,int} $actual
     */
    private function isAtLeast(array $actual, int $major, int $minor, int $patch): bool
    {
        $target = [$major, $minor, $patch];
        return ($actual <=> $target) >= 0;
    }
}
