<?php
declare(strict_types=1);

namespace Archetype\Database;

use Archetype\Codegen\Runtime\SqlHelper;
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
    private ?TransactionExecutor $transactionManager = null;
    /** @var null|callable */
    private $logger = null;
    private ?int $loggerParamCount = null;
    private bool $loggerVariadic = false;
    /** @var array<string, PDOStatement> */
    private array $statementCache = [];
    /** @var array<string, int> */
    private array $statementUsage = [];
    private int $statementCounter = 0;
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

        try {
            $this->connection = $factory(
                $databaseAccess->getDsn(),
                $databaseAccess->getUsername(),
                $databaseAccess->getPassword(),
                $databaseAccess->getOptions()
            );
        } catch (PDOException $e) {
            $safeMessage = ExceptionMessageSanitizer::sanitizeAndRedactSecrets($e->getMessage(), 512);
            throw new \RuntimeException(
                "PDO connection failed for '{$this->connectionName}': {$safeMessage}",
                0,
                $e,
            );
        }

        $this->connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->connection->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->connection->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        foreach ($databaseAccess->getAttributes() as $name => $value) {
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
        $start = $this->startTimer();
        try {
            $execQuery = $query;
            $execBindValues = $bindValues;
            if ($execBindValues !== null && $execBindValues !== []) {
                [$execQuery, $execBindValues] = $this->normalizeNamedPlaceholders($execQuery, $execBindValues);
                if ($this->canFastExecute($execBindValues)) {
                    $stmt = $this->prepareOnly($execQuery);
                    $stmt->execute($execBindValues);
                } else {
                    $stmt = $this->prepareAndBind($execQuery, $execBindValues);
                    $stmt->execute();
                }
                $rows = $stmt->fetchAll();
                $stmt->closeCursor();
                return $rows;
            }

            $stmt = $this->connection->query($query);
            if ($stmt === false) {
                throw new \RuntimeException('Query failed to execute');
            }
            $rows = $stmt->fetchAll();
            $stmt->closeCursor();
            return $rows;
        } finally {
            $this->log('select', $query, $bindValues, $start);
        }
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return iterable<int, DbRow>
     */
    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null): iterable
    {
        $start = $this->startTimer();
        try {
            $execQuery = $query;
            $execBindValues = $bindValues;
            if ($execBindValues !== null && $execBindValues !== []) {
                [$execQuery, $execBindValues] = $this->normalizeNamedPlaceholders($execQuery, $execBindValues);
                if ($this->canFastExecute($execBindValues)) {
                    $stmt = $this->prepareOnly($execQuery);
                    $stmt->execute($execBindValues);
                } else {
                    $stmt = $this->prepareAndBind($execQuery, $execBindValues);
                    $stmt->execute();
                }
            } else {
                $stmt = $this->connection->query($execQuery);
                if ($stmt === false) {
                    throw new \RuntimeException('Query failed to execute');
                }
            }
        } catch (\Throwable $e) {
            $this->log('select', $query, $bindValues, $start);
            throw $e;
        }

        return (function () use ($stmt, $query, $bindValues, $start): \Generator {
            try {
                while (($row = $stmt->fetch()) !== false) {
                    if (is_array($row)) {
                        yield $row;
                    }
                }
            } finally {
                $stmt->closeCursor();
                $this->log('select', $query, $bindValues, $start);
            }
        })();
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbInsertResult
     */
    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        $start = $this->startTimer();
        try {
            if ($this->hasReturningClause($query)) {
                $this->assertReturningSupported();
            }
            $stmt = $this->execDml($query, $bindValues);
            $rows = [];
            if ($this->hasReturningClause($query) && $stmt->columnCount() > 0) {
                $rows = $stmt->fetchAll();
            }
            $stmt->closeCursor();
            return [
                'lastInsertId' => $this->safeLastInsertId(),
                'rowCount'     => $stmt->rowCount(),
                'rows'         => $rows,
            ];
        } finally {
            $this->log('insert', $query, $bindValues, $start);
        }
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        $start = $this->startTimer();
        try {
            $stmt = $this->execDml($query, $bindValues);
            $count = $stmt->rowCount();
            $stmt->closeCursor();
            return ['rowCount' => $count];
        } finally {
            $this->log('update', $query, $bindValues, $start);
        }
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return DbAffectResult
     */
    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        $start = $this->startTimer();
        try {
            $stmt = $this->execDml($query, $bindValues);
            $count = $stmt->rowCount();
            $stmt->closeCursor();
            return ['rowCount' => $count];
        } finally {
            $this->log('delete', $query, $bindValues, $start);
        }
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transactionManager
            ??= new PdoTransactionExecutor($this->connectionName, $this->connection);
    }

    public function setLogger(?callable $logger): void
    {
        $this->logger = $logger;
        $this->loggerParamCount = null;
        $this->loggerVariadic = false;
        if ($logger !== null) {
            $ref = $this->resolveLoggerReflection($logger);
            $this->loggerParamCount = $ref->getNumberOfParameters();
            $this->loggerVariadic = $ref->isVariadic();
        }
    }

    public function validateSql(string $query): void
    {
        $stmt = $this->prepareOnly($query);
        $stmt->closeCursor();
    }


    /**
     * @param DbBindValues|null $bindValues
     */
    private function execDml(string $query, ?array $bindValues = null): PDOStatement
    {
        if ($bindValues && $bindValues !== []) {
            [$query, $bindValues] = $this->normalizeNamedPlaceholders($query, $bindValues);
            if ($this->canFastExecute($bindValues)) {
                $stmt = $this->prepareOnly($query);
                $stmt->execute($bindValues);
                return $stmt;
            }
            $stmt = $this->prepareAndBind($query, $bindValues);
            $stmt->execute();
            return $stmt;
        }

        $stmt = $this->prepareOnly($query);
        $stmt->execute();
        return $stmt;
    }

    /**
     * Some PDO drivers do not support duplicate named placeholders with native prepares.
     *
     * @param DbBindValues $bindValues
     * @return array{0:string,1:DbBindValues}
     */
    private function normalizeNamedPlaceholders(string $query, array $bindValues): array
    {
        if (!$this->isAssocArray($bindValues)) {
            return [$query, $bindValues];
        }

        $driver = $this->getDriverName();
        if ($driver !== 'mysql') {
            return [$query, $bindValues];
        }

        $result = SqlHelper::uniquifyNamedPlaceholders($query, $bindValues);
        return [$result['sql'], $result['bind']];
    }

    /**
     * @param DbBindValues $value
     */
    private function isAssocArray(array $value): bool
    {
        return array_keys($value) !== range(0, count($value) - 1);
    }

    private function prepareOnly(string $query): PDOStatement
    {
        if ($this->statementCacheSize > 0) {
            $stmt = $this->statementCache[$query] ?? null;
            if ($stmt instanceof PDOStatement) {
                $this->statementCacheHits++;
                $this->statementUsage[$query] = ++$this->statementCounter;
                return $stmt;
            }
            $this->statementCacheMisses++;
        }

        $stmt = $this->connection->prepare($query);
        if ($stmt === false) {
            throw new \RuntimeException('Failed to prepare statement');
        }

        if ($this->statementCacheSize > 0) {
            $this->statementCache[$query] = $stmt;
            $this->statementUsage[$query] = ++$this->statementCounter;
            if (count($this->statementCache) > $this->statementCacheSize) {
                $this->evictLeastUsedStatement();
            }
        }

        return $stmt;
    }

    /**
     * @param DbBindValues $bindValues
     */
    private function prepareAndBind(string $query, array $bindValues): PDOStatement
    {
        $stmt = $this->prepareOnly($query);

        $isAssoc = static fn(array $a): bool => array_keys($a) !== range(0, count($a) - 1);
        $assoc   = $isAssoc($bindValues);

        $pos = 1; 
        foreach ($bindValues as $key => $raw) {
            [$value, $type] = $this->normalizeParam($raw);

            if ($assoc) {
                if (!is_string($key) || $key === '') {
                    throw new \InvalidArgumentException('Named parameter key must be a non-empty string');
                }
                $param = $key[0] === ':' ? $key : (':' . $key);
                $stmt->bindValue($param, $value, $type);
            } else {
                $stmt->bindValue($pos, $value, $type);
                $pos++;
            }
        }
        return $stmt;
    }

    /**
     * @return array{0:mixed,1:int}
     */
    private function normalizeParam(mixed $raw): array
    {
        if (is_array($raw) && array_key_exists(0, $raw)) {
            $value = $raw[0];
            $decl  = $raw[1] ?? null;

            if (is_int($decl)) {
                return [$value, $decl];
            }
            if (is_string($decl) && isset(self::PARAM_TYPE_MAP[$decl])) {
                return [$value, self::PARAM_TYPE_MAP[$decl]];
            }
            return [$value, $this->inferPdoType($value)];
        }

        return [$raw, $this->inferPdoType($raw)];
    }

    /**
     * @param DbBindValues $bindValues
     */
    private function canFastExecute(array $bindValues): bool
    {
        foreach ($bindValues as $value) {
            if (is_array($value) && array_key_exists(0, $value)) {
                return false;
            }
        }
        return true;
    }

    private function evictLeastUsedStatement(): void
    {
        if ($this->statementCache === []) {
            return;
        }
        $oldestKey = null;
        $oldestValue = null;
        foreach ($this->statementUsage as $key => $value) {
            if ($oldestValue === null || $value < $oldestValue) {
                $oldestValue = $value;
                $oldestKey = $key;
            }
        }
        if ($oldestKey !== null) {
            unset($this->statementCache[$oldestKey], $this->statementUsage[$oldestKey]);
            $this->statementCacheEvictions++;
        }
    }

    private function inferPdoType(mixed $v): int
    {
        return match (true) {
            $v === null     => PDO::PARAM_NULL,
            is_int($v)      => PDO::PARAM_INT,
            is_bool($v)     => PDO::PARAM_BOOL,
            is_resource($v) => PDO::PARAM_LOB,
            default         => PDO::PARAM_STR,
        };
    }

    private function safeLastInsertId(): ?string
    {
        $driver = $this->getDriverName();
        if ($driver === 'pgsql' && $this->connection->inTransaction()) {
            // PgSQL aborts the whole transaction if lastInsertId() fails (LASTVAL without sequence).
            // Use RETURNING/selectKey for generated ids instead of lastInsertId in transactions.
            return null;
        }
        try {
            $id = $this->connection->lastInsertId();
            return $id !== '' ? $id : null;
        } catch (PDOException) {
            return null; 
        }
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
            bulk: true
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

    private function hasReturningClause(string $query): bool
    {
        return preg_match('/\\breturning\\b/i', $query) === 1;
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
        try {
            $value = $this->connection->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable) {
            return null;
        }
        return is_string($value) && $value !== '' ? $value : null;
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

    /**
     * @param DbBindValues|null $bindValues
     */
    private function log(string $kind, string $query, ?array $bindValues, ?int $startNs): void
    {
        if ($this->logger === null) {
            return;
        }
        $durationMs = null;
        if ($startNs !== null) {
            $durationMs = (hrtime(true) - $startNs) / 1_000_000;
        }
        if ($this->loggerVariadic || ($this->loggerParamCount !== null && $this->loggerParamCount >= 5)) {
            ($this->logger)($kind, $query, $bindValues, $this->connectionName, $durationMs);
            return;
        }
        ($this->logger)($kind, $query, $bindValues, $this->connectionName);
    }

    private function startTimer(): ?int
    {
        if ($this->logger === null) {
            return null;
        }
        return hrtime(true);
    }

    private function resolveLoggerReflection(callable $logger): \ReflectionFunctionAbstract
    {
        if ($logger instanceof \Closure) {
            return new \ReflectionFunction($logger);
        }
        if (is_string($logger)) {
            if (str_contains($logger, '::')) {
                return new \ReflectionMethod($logger);
            }
            return new \ReflectionFunction($logger);
        }
        if (is_array($logger)) {
            return new \ReflectionMethod($logger[0], $logger[1]);
        }
        return new \ReflectionMethod($logger, '__invoke');
    }
}
