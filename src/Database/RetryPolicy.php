<?php
declare(strict_types=1);

namespace Archetype\Database;

final class RetryPolicy
{
    private const array DEFAULT_SQLSTATES = [
        '40001', // serialization failure
        '40P01', // deadlock detected (Postgres)
    ];
    private const array DEFAULT_DRIVER_CODES = [
        '1205', // lock wait timeout (MySQL/InnoDB, SQL Server)
        '1213', // deadlock found (MySQL/InnoDB)
    ];

    /** @var string[] */
    private array $sqlStates;
    /** @var string[] */
    private array $driverCodes;

    /**
     * @param string[]|null $sqlStates
     * @param string[]|null $driverCodes
     */
    public function __construct(
        private readonly int $maxRetries = 0,
        private readonly int $baseDelayMs = 0,
        private readonly int $maxDelayMs = 0,
        private readonly float $jitter = 0.0,
        ?array $sqlStates = null,
        ?array $driverCodes = null
    ) {
        $this->sqlStates = $this->normalizeCodes($sqlStates ?? self::DEFAULT_SQLSTATES);
        $this->driverCodes = $this->normalizeCodes($driverCodes ?? self::DEFAULT_DRIVER_CODES);
    }

    public static function forDeadlocks(
        int $maxRetries = 2,
        int $baseDelayMs = 50,
        int $maxDelayMs = 1000,
        float $jitter = 0.2
    ): self {
        return new self($maxRetries, $baseDelayMs, $maxDelayMs, $jitter);
    }

    public function shouldRetry(\Throwable $e, int $attempt): bool
    {
        if ($this->maxRetries <= 0) {
            return false;
        }
        if ($attempt >= $this->maxRetries) {
            return false;
        }
        return $this->isRetriable($e);
    }

    public function delayMs(int $attempt): int
    {
        if ($this->baseDelayMs <= 0) {
            return 0;
        }
        $delay = $this->baseDelayMs * (2 ** $attempt);
        if ($this->maxDelayMs > 0) {
            $delay = min($delay, $this->maxDelayMs);
        }
        if ($this->jitter > 0.0) {
            $delta = $delay * $this->jitter;
            $delay = (int)max(0, $delay + random_int((int)-$delta, (int)$delta));
        }
        return (int)$delay;
    }

    public function isRetriable(\Throwable $e): bool
    {
        foreach ($this->collectCodes($e) as $code) {
            if (in_array($code, $this->sqlStates, true)) {
                return true;
            }
            if (in_array($code, $this->driverCodes, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return string[]
     */
    private function collectCodes(\Throwable $e): array
    {
        $codes = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof AfterCommitException || $current instanceof AfterRollbackException) {
                return [];
            }
            $code = (string)$current->getCode();
            if ($code !== '' && $code !== '0') {
                $codes[] = $code;
            }
            if ($current instanceof \PDOException) {
                $errorInfo = (array)$current->errorInfo;
                $sqlState = $errorInfo[0] ?? null;
                $driverCode = $errorInfo[1] ?? null;
                if ($sqlState !== null) {
                    $codes[] = (string)$sqlState;
                }
                if ($driverCode !== null) {
                    $codes[] = (string)$driverCode;
                }
            }
        }
        return $this->normalizeCodes($codes);
    }

    /**
     * @param string[] $codes
     * @return string[]
     */
    private function normalizeCodes(array $codes): array
    {
        $out = [];
        foreach ($codes as $code) {
            $code = trim((string)$code);
            if ($code === '' || $code === '0') {
                continue;
            }
            $out[$code] = true;
        }
        return array_keys($out);
    }
}
