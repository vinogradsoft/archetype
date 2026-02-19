<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * @phpstan-import-type DbBindValues from Client
 * @phpstan-import-type DbRows from Client
 * @phpstan-import-type DbRow from Client
 * @phpstan-import-type DbInsertResult from Client
 * @phpstan-import-type DbAffectResult from Client
 */
final class HttpClient implements Client, ProviderCapabilitiesProvider
{
    private readonly HttpTransportInterface $http;
    private readonly HttpAccess $access;
    private ?TransactionExecutor $tx = null;
    /** @var null|callable */
    private $logger = null;
    /** @var null|callable(string):void */
    private $endpointValidator = null;
    private ?int $loggerParamCount = null;
    private bool $loggerVariadic = false;

    public function __construct(
        HttpTransportInterface $http,
        HttpAccess $access,
        ?TransactionExecutor $tx = null,
        ?callable $logger = null,
        ?callable $endpointValidator = null
    )
    {
        $this->http = $http;
        $this->access = $access;
        $this->tx = $tx;
        $this->endpointValidator = $endpointValidator;
        $this->setLogger($logger);
    }

    /** @var array{select:string,insert:string,update:string,delete:string} */
    private const array DEFAULT_PATHS = [
        'select' => '/select',
        'insert' => '/insert',
        'update' => '/update',
        'delete' => '/delete',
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
            $json = $this->postJson(self::DEFAULT_PATHS['select'], ['query' => $query, 'bind' => $bindValues ?? new \stdClass()]);
            return match (true) {
                isset($json['rows']) && is_array($json['rows']) => $json['rows'],
                isset($json['data']) && is_array($json['data']) => $json['data'],
                default => is_array($json) ? $json : [$json],
            };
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
        foreach ($this->select($query, $bindValues) as $row) {
            yield $row;
        }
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
            $json = $this->postJson(self::DEFAULT_PATHS['insert'], ['query' => $query, 'bind' => $bindValues ?? new \stdClass()]);
            $rows = [];
            if (isset($json['rows']) && is_array($json['rows'])) {
                $rows = $json['rows'];
            } elseif (isset($json['data']) && is_array($json['data'])) {
                $rows = $json['data'];
            }
            return [
                'lastInsertId' => isset($json['lastInsertId']) ? (string)$json['lastInsertId'] : null,
                'rowCount' => (int)($json['rowCount'] ?? $json['affected'] ?? 0),
                'rows' => $rows,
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
            $json = $this->postJson(self::DEFAULT_PATHS['update'], ['query' => $query, 'bind' => $bindValues ?? new \stdClass()]);
            return ['rowCount' => (int)($json['rowCount'] ?? $json['affected'] ?? 0)];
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
            $json = $this->postJson(self::DEFAULT_PATHS['delete'], ['query' => $query, 'bind' => $bindValues ?? new \stdClass()]);
            return ['rowCount' => (int)($json['rowCount'] ?? $json['affected'] ?? 0)];
        } finally {
            $this->log('delete', $query, $bindValues, $start);
        }
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->tx ??= new NoopTransactionExecutor('http');
    }

    #[\Override]
    public function providerCapabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            transactions: false,
            locks: false,
            upsert: false,
            returning: false,
            stream: true,
            bulk: true
        );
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

    // --- helpers ---

    /** @param array<string,mixed> $payload */
    private function postJson(string $path, array $payload): mixed
    {
        $uri = $this->access->getBaseUri() . $path;

        $headers = $this->access->getDefaultHeaders() + [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ];

        $tokenProvider = $this->access->getTokenProvider();
        if ($tokenProvider) {
            $headers['Authorization'] = 'Bearer ' . $tokenProvider->getToken();
        }

        $headers = $this->normalizeHeaders($headers);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $attempts = 0;
        $max = 3;
        $lastError = null;
        while ($attempts < $max) {
            try {
                $this->assertEndpointAllowed($uri);
                $resp = $this->http->postJson($uri, $headers, $body, 10.0);

                if ($resp->statusCode === 401 && $tokenProvider) {
                    $tokenProvider->refresh();
                    $headers['Authorization'] = 'Bearer ' . $tokenProvider->getToken();
                    $this->assertEndpointAllowed($uri);
                    $resp = $this->http->postJson($uri, $headers, $body, 10.0);
                }

                $code = $resp->statusCode;
                if ($code === 429 || ($code >= 500 && $code <= 599)) {
                    $this->sleepBackoff($attempts);
                    $attempts++;
                    continue;
                }

                return $this->decodeJson($resp);

            } catch (\JsonException $e) {
                $safeMessage = ExceptionMessageSanitizer::sanitizeAndRedactSecrets($e->getMessage(), 512);
                throw new \RuntimeException('Invalid JSON payload/response: ' . $safeMessage, 0, $e);
            } catch (\Throwable $e) {
                $lastError = $e;
                $this->sleepBackoff($attempts);
                $attempts++;
            }
        }
        if ($lastError !== null) {
            $safeUri = ExceptionMessageSanitizer::redactUriForExceptionMessage($uri);
            $safeMessage = ExceptionMessageSanitizer::sanitizeAndRedactSecrets($lastError->getMessage(), 512);
            $safeMessage = str_replace($uri, $safeUri, $safeMessage);
            throw new \RuntimeException('HTTP request failed after retries: ' . $safeMessage, 0, $lastError);
        }
        throw new \RuntimeException('HTTP request failed after retries');
    }

    /**
     * @param array<string,mixed> $headers
     * @return array<string,string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalizedName = $this->normalizeHeaderName($name);
            $normalizedValue = $this->normalizeHeaderValue($value, $normalizedName);
            $normalized[$normalizedName] = $normalizedValue;
        }
        return $normalized;
    }

    private function normalizeHeaderName(mixed $name): string
    {
        if (!is_string($name)) {
            throw new \RuntimeException('HTTP header name must be string.');
        }
        if ($name !== trim($name)) {
            throw new \RuntimeException('HTTP header name must not contain leading/trailing whitespace.');
        }
        $normalized = $name;
        if ($normalized === '') {
            throw new \RuntimeException('HTTP header name must not be empty.');
        }
        if (preg_match('/^[!#$%&*+.^_`|~0-9A-Za-z-]+$/', $normalized) !== 1) {
            throw new \RuntimeException("HTTP header name '{$normalized}' contains invalid characters.");
        }
        return $normalized;
    }

    private function normalizeHeaderValue(mixed $value, string $name): string
    {
        if (!is_scalar($value) && $value !== null) {
            throw new \RuntimeException("HTTP header '{$name}' value must be scalar.");
        }
        $normalized = (string)$value;
        if (preg_match('/[\r\n\x00]/', $normalized) === 1) {
            throw new \RuntimeException("HTTP header '{$name}' value contains forbidden characters.");
        }
        return $normalized;
    }

    private function sleepBackoff(int $attempt): void
    {
        $delays = [0, 200_000, 600_000];
        $us = $delays[$attempt] ?? 600_000;
        if ($us > 0) {
            usleep($us);
        }
    }

    private function decodeJson(HttpTransportResponse $resp): mixed
    {
        $body = $resp->body;
        if ($body === '') {
            return [];
        }
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertEndpointAllowed(string $uri): void
    {
        if ($this->endpointValidator === null) {
            return;
        }
        ($this->endpointValidator)($uri);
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
        $connection = $this->access->getName();
        if ($this->loggerVariadic || ($this->loggerParamCount !== null && $this->loggerParamCount >= 5)) {
            ($this->logger)($kind, $query, $bindValues, $connection, $durationMs);
            return;
        }
        ($this->logger)($kind, $query, $bindValues, $connection);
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
