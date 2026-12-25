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
    private ?QueryLogCallback $logger;

    public function __construct(
        HttpTransportInterface $http,
        HttpAccess $access,
        ?TransactionExecutor $tx = null,
        ?callable $logger = null,
        private readonly ?HttpSecurityValidator $endpointValidator = null,
        private readonly int $maxResponseBytes = HttpTransportResponse::DEFAULT_MAX_BYTES,
    )
    {
        HttpTransportResponse::requireLimit($maxResponseBytes);
        $this->http = $http;
        $this->access = $access;
        $this->tx = $tx;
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
        $start = $this->logger?->start();
        try {
            $json = $this->postJson(self::DEFAULT_PATHS['select'], ['query' => $query, 'bind' => $bindValues ?? new \stdClass()]);
            return match (true) {
                isset($json['rows']) && is_array($json['rows']) => $json['rows'],
                isset($json['data']) && is_array($json['data']) => $json['data'],
                default => is_array($json) ? $json : [$json],
            };
        } finally {
            $this->logger?->record('select', $query, $bindValues, $this->access->getName(), $start);
        }
    }

    /**
     * @param DbBindValues|null $bindValues
     * @return ($firstColumn is true ? iterable<int, mixed> : iterable<int, DbRow>)
     */
    #[\Override]
    public function selectStream(string $query, ?array $bindValues = null, bool $firstColumn = false): iterable
    {
        foreach ($this->select($query, $bindValues) as $row) {
            yield $firstColumn ? $row[array_key_first($row)] : $row;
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
            $this->logger?->record('insert', $query, $bindValues, $this->access->getName(), $start);
        }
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
            $json = $this->postJson(self::DEFAULT_PATHS[$kind], ['query' => $query, 'bind' => $bindValues ?? new \stdClass()]);
            return ['rowCount' => (int)($json['rowCount'] ?? $json['affected'] ?? 0)];
        } finally {
            $this->logger?->record($kind, $query, $bindValues, $this->access->getName(), $start);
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
            bulk: true,
            lastInsertId: true,
        );
    }

    public function setLogger(?callable $logger): void
    {
        $this->logger = $logger === null ? null : new QueryLogCallback($logger);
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
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $attempts = 0;
        $refresh = false;
        $lastError = null;
        while ($attempts < 3) {
            // Refuse the data request before fetching credentials. Keep these IPs for this POST only.
            $ips = $this->endpointValidator?->requestIps('base_uri', $uri);
            if ($attempts === 0 && !$refresh) {
                if ($tokenProvider !== null) {
                    $headers['Authorization'] = 'Bearer ' . $tokenProvider->getToken();
                }
                $headers = HttpHeaders::normalize($headers);
            }

            try {
                if ($refresh) {
                    $tokenProvider->refresh();
                    $headers['Authorization'] = HttpHeaders::value('Authorization', 'Bearer ' . $tokenProvider->getToken());
                }
                $resp = $this->http->postJson($uri, $headers, $body, 10.0, $ips, $this->maxResponseBytes);
                $resp->assertWithinLimit($this->maxResponseBytes);
                $code = $resp->statusCode;
                if ($code === 401 && !$refresh && $tokenProvider !== null) {
                    $refresh = true;
                    continue;
                }
                if ($code !== 429 && ($code < 500 || $code > 599)) {
                    return $this->decodeJson($resp);
                }
            } catch (\Throwable $e) {
                HttpResponseTooLarge::rethrowIfPresent($e);
                if ($e instanceof InvalidHttpInput) {
                    throw $e;
                }
                if ($e instanceof \JsonException) {
                    $safeMessage = ExceptionMessageSanitizer::requestError($e->getMessage(), $uri);
                    throw new \RuntimeException('Invalid JSON payload/response: ' . $safeMessage, 0, $e);
                }
                $lastError = $e;
            }
            $refresh = false;
            $this->sleepBackoff($attempts);
            $attempts++;
        }
        if ($lastError !== null) {
            $safeMessage = ExceptionMessageSanitizer::requestError($lastError->getMessage(), $uri);
            throw new \RuntimeException('HTTP request failed after retries: ' . $safeMessage, 0, $lastError);
        }
        throw new \RuntimeException('HTTP request failed after retries');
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
}
